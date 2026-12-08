<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Tests\Unit;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;
use Rimba\Knowledge\Actions\VerifyCompetencyEvidence;
use Rimba\Knowledge\Actions\VoidCompetencyEvidence;
use Rimba\Knowledge\Models\CompetencyEvidence;
use Rimba\Knowledge\Models\CompetencyEvidenceDefinition;
use Rimba\Knowledge\Services\CompetencyEvidenceValidator;
use RuntimeException;

final class CompetencyEvidenceTest extends TestCase
{
    private Manager $db;

    private mixed $previousResolver;

    private mixed $previousDispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $container = new Container;
        $this->db = new Manager($container);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);

        $container->instance('db', $this->db->getDatabaseManager());
        $container->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();
        $this->db->setEventDispatcher(new Dispatcher($container));
        Model::clearBootedModels();
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        CarbonImmutable::setTestNow('2026-03-01 12:00:00');

        foreach (['staff', 'org_units', 'org_teams', 'job_roles'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
        }
        Schema::create('kn_course_assignments', fn (Blueprint $table) => $table->uuid('id')->primary());
        Schema::create('kn_qualification_tests', fn (Blueprint $table) => $table->uuid('id')->primary());
        foreach (['000405_create_knowledge_certification_tables', '000407_add_competency_catalogue_fields', '000408_create_competency_evidence_tables'] as $name) {
            $migration = require __DIR__.'/../../database/migrations/0002_01_01_'.$name.'.php';
            $migration->up();
        }
        $this->db->table('org_units')->insert(['id' => 1]);
        $this->db->table('staff')->insert([['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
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
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        parent::tearDown();
    }

    public function test_verified_evidence_and_its_approvals_are_immutable_and_void_retains_snapshot(): void
    {
        $evidence = $this->evidence('practical_observation', ['required_approval_roles' => ['trainer', 'supervisor']]);
        $this->db->getConnection()->transaction(function () use ($evidence): void {
            $evidence->approvals()->create(['role_key' => 'trainer', 'approver_id' => 2, 'decision' => 'approved', 'decided_at' => now()]);
            $evidence->approvals()->create(['role_key' => 'supervisor', 'approver_id' => 2, 'decision' => 'approved', 'decided_at' => now()]);
        });
        $this->assertVerificationFails($evidence, 'distinct approvers');
        $this->db->getConnection()->transaction(fn () => $evidence->approvals()->where('role_key', 'supervisor')->firstOrFail()->update(['approver_id' => 3]));
        $stale = CompetencyEvidence::query()->findOrFail($evidence->getKey());
        $evidence = $this->verify($evidence);
        self::assertSame('verified', $evidence->status);
        self::assertSame('pass', $evidence->evidence_snapshot['result']);

        try {
            $this->db->getConnection()->transaction(fn () => $evidence->approvals()->firstOrFail()->update(['decision' => 'rejected']));
            self::fail('Verified approvals must be immutable.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('immutable', $runtimeException->getMessage());
        }
        try {
            $this->db->getConnection()->transaction(fn () => $stale->update(['result' => 'fail']));
            self::fail('A stale evidence instance must not modify verified evidence.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('immutable', $runtimeException->getMessage());
        }
        $snapshot = $evidence->evidence_snapshot;
        $evidence = (new VoidCompetencyEvidence)->handle($evidence, 4, 'Correction required');
        self::assertSame('void', $evidence->status);
        self::assertSame($snapshot, $evidence->evidence_snapshot);
    }

    public function test_laq_pass_and_corrective_actions(): void
    {
        foreach ([0 => 'eligible', 1 => 're_ojt', 2 => 'retraining'] as $failures => $action) {
            $evidence = $this->evidence('laq', [
                'minimum_items' => 9, 'required_ok_items' => 9, 'maximum_failed_items_for_pass' => 0,
                'one_failed_item_action' => 're_ojt', 'two_or_more_failed_items_action' => 'retraining',
            ]);
            $this->db->getConnection()->transaction(function () use ($evidence, $failures): void {
                for ($i = 1; $i <= 9; $i++) {
                    $evidence->items()->create([
                        'sequence' => $i, 'item_key' => 'lot-'.$i, 'result' => $i <= $failures ? 'fail' : 'pass',
                        'observed_at' => '2026-02-15', 'observer_id' => 3,
                    ]);
                }
            });
            if ($failures > 0) {
                $this->assertVerificationFails($evidence, $action);
                $this->db->getConnection()->transaction(fn () => $evidence->update(['result' => 'fail']));
            }
            $evidence = $this->verify($evidence);
            self::assertSame($action, $evidence->evidence_snapshot['corrective_action']);
        }
    }

    public function test_ojt_and_briefing_fail_when_configured_controls_are_not_met(): void
    {
        $ojt = $this->evidence('ojt', ['minimum_working_days' => 20, 'minimum_minutes' => 9600, 'buddy_minimum_certified_days' => 365], [
            'working_days' => 19, 'minutes' => 9600,
        ]);
        $this->assertVerificationFails($ojt, 'minimum_working_days');
        $this->db->getConnection()->transaction(fn () => $ojt->update(['data' => ['working_days' => 20, 'minutes' => 9600]]));
        $this->assertVerificationFails($ojt, 'eligible buddy');

        $briefing = $this->evidence('briefing', ['relative_to' => 'ojt_started_at', 'maximum_days_after_start' => 7], [
            'ojt_started_at' => '2026-02-01 00:00:00',
        ]);
        $this->assertVerificationFails($briefing, 'outside the configured OJT window');
    }

    public function test_ojt_requires_a_current_scoped_buddy_and_explicit_clearances(): void
    {
        $scope = 'd40f1c47-8a33-40a5-a274-4b9d1c2a2585';
        $this->db->table('kn_certification_schemes')->insert([
            'id' => 'scheme', 'code' => 'S', 'name' => 'Scheme', 'org_unit_id' => 1,
        ]);
        $this->db->table('kn_staff_certifications')->insert([
            'id' => 'buddy', 'certification_scheme_id' => 'scheme', 'staff_id' => 2,
            'status' => 'certified', 'scope_type' => 'process', 'scope_uuid' => $scope,
            'issued_at' => '2025-01-01', 'effective_at' => '2025-01-01',
            'expires_at' => '2027-01-01', 'competency_level' => 2,
        ]);
        $data = ['working_days' => 20, 'minutes' => 9600, 'buddy_certification_id' => 'buddy'];
        $ojt = $this->evidence('ojt', [
            'minimum_working_days' => 20, 'minimum_minutes' => 9600, 'buddy_minimum_certified_days' => 365,
            'buddy_requires_supervisor_recommendation' => true, 'buddy_requires_zero_quality_issues' => true,
        ], $data);
        $this->db->getConnection()->transaction(fn () => $ojt->update(['scope_type' => 'process', 'scope_uuid' => $scope]));
        $this->assertVerificationFails($ojt, 'supervisor recommendation');
        $data['buddy_supervisor_recommendation'] = true;
        $this->db->getConnection()->transaction(fn () => $ojt->update(['data' => $data]));
        $this->assertVerificationFails($ojt, 'quality clearance');
        $data['buddy_quality_clearance'] = true;
        $this->db->getConnection()->transaction(fn () => $ojt->update(['data' => $data]));
        self::assertSame('verified', $this->verify($ojt)->status);
    }

    private function evidence(string $type, array $configuration, array $data = []): CompetencyEvidence
    {
        $definition = CompetencyEvidenceDefinition::query()->create([
            'code' => uniqid($type, true), 'name' => $type, 'evidence_type' => $type,
            'org_unit_id' => 1, 'status' => 'active', 'configuration' => $configuration,
        ]);

        return CompetencyEvidence::query()->create([
            'competency_evidence_definition_id' => $definition->getKey(), 'staff_id' => 1,
            'status' => 'submitted', 'result' => 'pass', 'started_at' => '2026-02-01',
            'completed_at' => '2026-02-28', 'data' => $data,
        ]);
    }

    private function verify(CompetencyEvidence $evidence): CompetencyEvidence
    {
        return (new VerifyCompetencyEvidence(new CompetencyEvidenceValidator))->handle($evidence, 4);
    }

    private function assertVerificationFails(CompetencyEvidence $evidence, string $message): void
    {
        try {
            $this->verify($evidence);
            self::fail('Evidence should not verify.');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString($message, $runtimeException->getMessage());
        }
    }
}
