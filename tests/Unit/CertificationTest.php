<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Actions\IssueStaffCertification;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Services\CertificationRequirementEvaluator;
use RuntimeException;

final class CertificationTest extends TestCase
{
    private Manager $manager;

    private mixed $previousResolver;

    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container;
        $this->manager = new Manager($container);
        $this->manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);

        $container->instance('db', $this->manager->getDatabaseManager());
        $container->instance('db.schema', $this->manager->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        $this->previousResolver = Model::getConnectionResolver();
        $this->manager->setAsGlobal();
        $this->manager->bootEloquent();
        CarbonImmutable::setTestNow('2026-01-01 12:00:00');

        foreach (['staff', 'org_units', 'org_teams', 'job_roles'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
        }

        Schema::create('kn_course_assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('course_id');
            $table->unsignedBigInteger('staff_id');
            $table->string('status');
            $table->timestamp('completed_at')->nullable();
        });
        Schema::create('kn_qualification_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('qualification_test_id');
            $table->unsignedBigInteger('staff_id');
            $table->string('status');
            $table->boolean('passed')->nullable();
            $table->decimal('score', 5, 2)->nullable();
            $table->decimal('passing_score_snapshot', 5, 2);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('expires_at')->nullable();
        });
        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000405_create_knowledge_certification_tables.php';
        $migration->up();
        $this->manager->table('staff')->insert([['id' => 1], ['id' => 2]]);
        $this->manager->table('org_units')->insert(['id' => 1]);
        $this->manager->table('job_roles')->insert([['id' => 1], ['id' => 2]]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        if ($this->previousResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->previousResolver);
        }

        parent::tearDown();
    }

    public function test_mandatory_requirements_block_issuance_but_optional_ones_do_not(): void
    {
        $scheme = $this->scheme();
        $model = $scheme->requirements()->create([
            'name' => 'Course', 'type' => 'course_completion', 'target_uuid' => 'course', 'is_required' => true,
        ]);
        $issueStaffCertification = new IssueStaffCertification(new CertificationRequirementEvaluator);

        try {
            $issueStaffCertification->handle($scheme, 1);
            self::fail('An incomplete mandatory requirement must block issuance.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('Course', $runtimeException->getMessage());
        }

        self::assertSame(0, $this->manager->table('kn_staff_certifications')->count());

        $model->update(['is_required' => false]);
        $scheme->requirements()->create(['name' => 'Future evidence', 'type' => 'evidence_count', 'is_required' => false, 'sequence' => 1]);
        $staffCertification = $issueStaffCertification->handle($scheme, 1);
        self::assertSame(CertificationStatus::Certified, $staffCertification->status);
        self::assertFalse($staffCertification->requirements_snapshot[0]['satisfied']);

        $scheme->requirements()->where('type', 'evidence_count')->update(['is_required' => true]);
        $this->expectExceptionMessage('Future evidence');
        $issueStaffCertification->handle($scheme, 1);
    }

    public function test_issuance_snapshots_evidence_and_respects_score_expiry_and_staff(): void
    {
        $scheme = $this->scheme(['validity_days' => 30]);
        $model = $scheme->requirements()->create([
            'name' => 'Course', 'type' => 'course_completion', 'target_uuid' => 'course',
        ]);
        $scheme->requirements()->create([
            'name' => 'Exam', 'type' => 'qualification_test', 'target_uuid' => 'test',
            'configuration' => ['minimum_score' => 95], 'sequence' => 1,
        ]);
        $this->manager->table('kn_course_assignments')->insert([
            'id' => 'assignment', 'course_id' => 'course', 'staff_id' => 1,
            'status' => 'completed', 'completed_at' => '2025-12-01 00:00:00',
        ]);
        $this->manager->table('kn_qualification_attempts')->insert([
            ['id' => 'other', 'qualification_test_id' => 'test', 'staff_id' => 2, 'status' => 'submitted', 'passed' => true, 'score' => 100, 'passing_score_snapshot' => 80, 'submitted_at' => '2025-12-01', 'expires_at' => null],
            ['id' => 'expired', 'qualification_test_id' => 'test', 'staff_id' => 1, 'status' => 'submitted', 'passed' => true, 'score' => 100, 'passing_score_snapshot' => 80, 'submitted_at' => '2025-12-01', 'expires_at' => '2026-01-01 12:00:00'],
            ['id' => 'low', 'qualification_test_id' => 'test', 'staff_id' => 1, 'status' => 'submitted', 'passed' => true, 'score' => 94, 'passing_score_snapshot' => 80, 'submitted_at' => '2025-12-01', 'expires_at' => null],
            ['id' => 'below-pass', 'qualification_test_id' => 'test', 'staff_id' => 1, 'status' => 'submitted', 'passed' => true, 'score' => 95, 'passing_score_snapshot' => 100, 'submitted_at' => '2025-12-01', 'expires_at' => null],
        ]);
        $issueStaffCertification = new IssueStaffCertification(new CertificationRequirementEvaluator);
        try {
            $issueStaffCertification->handle($scheme, 1);
            self::fail('No current attempt meets the configured score.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('Exam', $runtimeException->getMessage());
        }

        $this->manager->table('kn_qualification_attempts')->insert([
            'id' => 'valid', 'qualification_test_id' => 'test', 'staff_id' => 1, 'status' => 'submitted',
            'passed' => true, 'score' => 95, 'passing_score_snapshot' => 80, 'submitted_at' => '2025-12-15', 'expires_at' => '2026-02-01',
        ]);
        $staffCertification = $issueStaffCertification->handle($scheme, 1, certifiedBy: 2);
        $model->update(['name' => 'Changed']);
        self::assertSame('Course', $staffCertification->refresh()->requirements_snapshot[0]['name']);
        self::assertSame('assignment', $staffCertification->requirements_snapshot[0]['evidence']['id']);
        self::assertSame('valid', $staffCertification->requirements_snapshot[1]['evidence']['id']);
        self::assertTrue($staffCertification->isCurrent());
        self::assertFalse($staffCertification->isCurrent($staffCertification->expires_at));
        $staffCertification->status = CertificationStatus::Suspended;
        self::assertFalse($staffCertification->isCurrent());
    }

    public function test_issuance_enforces_scheme_role_and_external_scope(): void
    {
        $scope = 'd40f1c47-8a33-40a5-a274-4b9d1c2a2585';
        $scheme = $this->scheme(['scope_type' => 'process', 'scope_uuid' => $scope]);
        $scheme->jobRoles()->attach(1);
        $issueStaffCertification = new IssueStaffCertification(new CertificationRequirementEvaluator);
        foreach ([[2, 'process', $scope], [1, 'process', '1d2b908a-d5af-49cc-a4f6-f2753457c661'], [1, 'process', null], [1, 'process', 'invalid']] as [$role, $type, $uuid]) {
            try {
                $issueStaffCertification->handle($scheme, 1, $role, $type, $uuid);
                self::fail('The role or scope must match the scheme.');
            } catch (RuntimeException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }

        $staffCertification = $issueStaffCertification->handle($scheme, 1, 1, 'process', $scope);
        self::assertSame($scope, $staffCertification->scope_uuid);
    }

    public function test_inactive_scheme_and_invalid_requirement_configuration_cannot_issue(): void
    {
        $scheme = $this->scheme(['status' => 'draft']);
        $issueStaffCertification = new IssueStaffCertification(new CertificationRequirementEvaluator);
        try {
            $issueStaffCertification->handle($scheme, 1);
            self::fail('A draft scheme cannot issue certifications.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('active', $runtimeException->getMessage());
        }

        $scheme->update(['status' => 'active']);
        $scheme->requirements()->create([
            'name' => 'Exam', 'type' => 'qualification_test', 'target_uuid' => 'test',
            'configuration' => ['minimum_score' => 101],
        ]);
        $this->expectExceptionMessage('between 0 and 100');
        $issueStaffCertification->handle($scheme, 1);
    }

    public function test_certification_prevents_deletion_of_staff_and_scheme(): void
    {
        $scheme = $this->scheme();
        (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($scheme, 1);

        foreach (['staff' => 1, 'kn_certification_schemes' => $scheme->getKey()] as $table => $id) {
            try {
                $this->manager->table($table)->where('id', $id)->delete();
                self::fail('Certification history must prevent deleting '.$table);
            } catch (QueryException $exception) {
                self::assertStringContainsString('FOREIGN KEY', $exception->getMessage());
            }
        }
    }

    public function test_issued_certification_preserves_its_evidence_snapshot_and_history(): void
    {
        $staffCertification = (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($this->scheme(), 1);
        $staffCertification->requirements_snapshot = [['satisfied' => true]];
        try {
            $staffCertification->save();
            self::fail('An issued snapshot cannot be changed.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('snapshot', $runtimeException->getMessage());
        }

        try {
            $staffCertification->delete();
            self::fail('An issued certification cannot be deleted.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('cannot be deleted', $runtimeException->getMessage());
        }
    }

    private function scheme(array $attributes = []): CertificationScheme
    {
        return CertificationScheme::query()->create(array_merge([
            'code' => 'CERT', 'name' => 'Certification', 'org_unit_id' => 1, 'status' => 'active',
        ], $attributes));
    }
}
