<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Actions\ActivateWorkAuthorization;
use Rimba\Knowledge\Actions\IssueStaffCertification;
use Rimba\Knowledge\Actions\ProcessCompetencyTrigger;
use Rimba\Knowledge\Actions\SuspendStaffCertification;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Events\WorkAuthorizationChanged;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Models\CompetencyTask;
use Rimba\Knowledge\Services\CertificationRequirementEvaluator;
use RuntimeException;

final class CertificationTest extends TestCase
{
    private Manager $manager;

    private mixed $previousResolver;

    private mixed $previousDispatcher;

    private Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container;
        $this->previousContainer = Container::getInstance();
        Container::setInstance($container);
        $dispatcher = new Dispatcher($container);
        $dispatcher->setTransactionManagerResolver(fn (): null => null);

        $container->instance('events', $dispatcher);
        $this->manager = new Manager($container);
        $this->manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);

        $container->instance('db', $this->manager->getDatabaseManager());
        $container->instance('db.schema', $this->manager->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();
        $this->manager->setEventDispatcher($dispatcher);
        Model::clearBootedModels();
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
        Schema::create('kn_qualification_tests', fn (Blueprint $table) => $table->uuid('id')->primary());
        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000407_add_competency_catalogue_fields.php';
        $migration->up();
        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000409_create_authorization_and_history_tables.php';
        $migration->up();
        $migration = require __DIR__.'/../../database/migrations/0002_01_01_000410_create_competency_tasks.php';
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
        Model::clearBootedModels();
        if ($this->previousDispatcher === null) {
            Model::unsetEventDispatcher();
        } else {
            Model::setEventDispatcher($this->previousDispatcher);
        }
        if ($this->previousResolver === null) {
            Model::unsetConnectionResolver();
        } else {
            Model::setConnectionResolver($this->previousResolver);
        }
        Container::setInstance($this->previousContainer);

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

    public function test_calendar_validity_and_level_are_snapshotted(): void
    {
        CarbonImmutable::setTestNow('2026-08-31 12:00:00');
        $scheme = $this->scheme(['competency_level' => 2, 'validity_value' => 6, 'validity_unit' => 'months']);
        $certification = (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($scheme, 1);
        self::assertSame('2027-02-28', $certification->expires_at->toDateString());
        self::assertSame(2, $certification->competency_level);
        self::assertSame(6, $certification->validity_value);
        self::assertSame('months', $certification->validity_unit);

        $scheme->update(['validity_value' => 12]);
        $annual = (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($scheme, 1);
        self::assertSame('2027-08-31', $annual->expires_at->toDateString());
        self::assertSame(6, $certification->validity_value);

        $certification->competency_level = 3;
        $this->expectExceptionMessage('snapshot');
        $certification->save();
    }

    public function test_independent_authorization_is_separate_and_suspension_blocks_it(): void
    {
        $scope = 'd40f1c47-8a33-40a5-a274-4b9d1c2a2585';
        $scheme = $this->scheme([
            'scope_type' => 'process', 'scope_uuid' => $scope, 'competency_level' => 2,
            'validity_days' => 30, 'metadata' => ['independent_work_minimum_level' => 2],
        ]);
        $issued = (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($scheme, 1, scopeType: 'process', scopeUuid: $scope);
        $events = [];
        Container::getInstance()->make('events')->listen(WorkAuthorizationChanged::class, function (WorkAuthorizationChanged $event) use (&$events): void {
            $events[] = $event->payload;
        });
        $action = new ActivateWorkAuthorization;
        try {
            $action->handle($issued, 'process', 'd40f1c47-8a33-40a5-a274-4b9d1c2a2586', 2, 'Approval');
            self::fail('Mismatched scope must be rejected.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('matching scope', $runtimeException->getMessage());
        }
        $authorization = $action->handle($issued, 'process', $scope, 2, 'Production approval');
        self::assertTrue($authorization->isActive());
        try {
            $action->handle($issued, 'process', $scope, 2, 'Duplicate');
            self::fail('Duplicate active authorizations must be rejected.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('already has an active', $runtimeException->getMessage());
        }
        $suspended = (new SuspendStaffCertification)->handle($issued, 2, 'critical_misoperation');
        self::assertSame(CertificationStatus::Suspended, $suspended->status);
        self::assertFalse($authorization->refresh()->isActive());
        self::assertSame('suspended', $authorization->status);
        self::assertSame(['active', 'suspended'], array_column($events, 'status'));
        self::assertSame(['issued', 'suspended'], $suspended->events()->orderBy('created_at')->orderBy('event_type')->pluck('event_type')->all());
    }

    public function test_level_one_cannot_authorize_independent_work(): void
    {
        $scope = 'd40f1c47-8a33-40a5-a274-4b9d1c2a2585';
        $scheme = $this->scheme([
            'scope_type' => 'process', 'scope_uuid' => $scope, 'competency_level' => 1,
            'metadata' => ['independent_work_minimum_level' => 2],
        ]);
        $issued = (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($scheme, 1, scopeType: 'process', scopeUuid: $scope);
        $this->expectExceptionMessage('sufficiently qualified');
        (new ActivateWorkAuthorization)->handle($issued, 'process', $scope, 2, 'Approval');
    }

    public function test_long_absence_at_configured_threshold_blocks_work_and_creates_tasks(): void
    {
        $scope = 'd40f1c47-8a33-40a5-a274-4b9d1c2a2585';
        $scheme = $this->scheme([
            'scope_type' => 'process', 'scope_uuid' => $scope, 'competency_level' => 2,
            'metadata' => ['independent_work_minimum_level' => 2, 'long_absence_threshold_days' => 30],
        ]);
        $issued = (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($scheme, 1, scopeType: 'process', scopeUuid: $scope);
        $authorization = (new ActivateWorkAuthorization)->handle($issued, 'process', $scope, 2, 'Production approval');
        $trigger = new ProcessCompetencyTrigger;
        try {
            $trigger->handle($issued, 'long_absence', 2, absenceDays: 29);
            self::fail('An absence below the threshold must not trigger the workflow.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('threshold', $runtimeException->getMessage());
        }
        self::assertTrue($authorization->refresh()->isActive());
        $tasks = $trigger->handle($issued, 'long_absence', 2, absenceDays: 30);
        self::assertSame(['refresher', 'reassessment'], array_map(fn (CompetencyTask $task) => $task->action, $tasks));
        self::assertFalse($authorization->refresh()->isActive());
        self::assertSame('long_absence', $issued->events()->where('event_type', 'suspended')->firstOrFail()->reason_code);
        self::assertSame(30, $tasks[0]->metadata['absence_days']);
    }

    public function test_critical_misoperation_suspends_work_and_records_retraining(): void
    {
        $scope = 'd40f1c47-8a33-40a5-a274-4b9d1c2a2585';
        $scheme = $this->scheme([
            'scope_type' => 'process', 'scope_uuid' => $scope, 'competency_level' => 2,
            'metadata' => ['independent_work_minimum_level' => 2],
        ]);
        $issued = (new IssueStaffCertification(new CertificationRequirementEvaluator))->handle($scheme, 1, scopeType: 'process', scopeUuid: $scope);
        $authorization = (new ActivateWorkAuthorization)->handle($issued, 'process', $scope, 2, 'Approval');
        $tasks = (new ProcessCompetencyTrigger)->handle($issued, 'critical_misoperation', 2);
        self::assertSame(['retraining', 'reassessment'], array_map(fn (CompetencyTask $task) => $task->action, $tasks));
        self::assertFalse($authorization->refresh()->isActive());
        self::assertSame('critical_misoperation', $issued->events()->where('event_type', 'suspended')->firstOrFail()->reason_code);
    }

    private function scheme(array $attributes = []): CertificationScheme
    {
        return CertificationScheme::query()->create(array_merge([
            'code' => 'CERT', 'name' => 'Certification', 'org_unit_id' => 1, 'status' => 'active',
        ], $attributes));
    }
}
