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
use Rimba\AssessmentMaker\Events\StaffBadgeChanged;
use Rimba\AssessmentMaker\Models\StaffBadge;
use Rimba\Knowledge\Actions\IssueStaffCertification;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Listeners\RecheckCertificatesForBadge;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Services\CertificationRequirementEvaluator;
use RuntimeException;

final class BadgeCertificationTest extends TestCase
{
    private Manager $db;

    private mixed $oldResolver;

    private mixed $oldDispatcher;

    private Container $oldContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $container = new Container;
        $this->oldContainer = Container::getInstance();
        Container::setInstance($container);
        $dispatcher = new Dispatcher($container);
        $container->instance('events', $dispatcher);
        $this->db = new Manager($container);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $container->instance('db', $this->db->getDatabaseManager());
        $container->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        $this->oldResolver = Model::getConnectionResolver();
        $this->oldDispatcher = Model::getEventDispatcher();
        $this->db->setEventDispatcher($dispatcher);
        Model::clearBootedModels();
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        CarbonImmutable::setTestNow('2026-01-01 12:00:00');
        foreach (['staff', 'org_units', 'org_teams', 'job_roles'] as $name) {
            Schema::create($name, fn (Blueprint $table) => $table->id());
        }
        Schema::create('kn_qualification_tests', fn (Blueprint $table) => $table->uuid('id')->primary());
        Schema::create('assessment_maker_badges', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->unsignedInteger('validity_months');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('assessment_maker_staff_badges', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('staff_id');
            $table->string('assessment_code');
            $table->unsignedBigInteger('badge_id');
            $table->unsignedBigInteger('assessment_attempt_id')->nullable();
            $table->timestamp('issued_at');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['staff_id', 'badge_id']);
        });
        (require __DIR__.'/../../database/migrations/0002_01_01_000405_create_knowledge_certification_tables.php')->up();
        (require __DIR__.'/../../database/migrations/0002_01_01_000407_add_competency_catalogue_fields.php')->up();
        (require __DIR__.'/../../database/migrations/0002_01_01_000409_create_authorization_and_history_tables.php')->up();
        (require __DIR__.'/../../database/migrations/2026_12_15_000001_add_badge_requirements_to_certifications.php')->up();
        (require __DIR__.'/../../database/migrations/2026_12_17_000002_require_certificate_badges.php')->up();
        $this->db->table('staff')->insert(['id' => 1]);
        $this->db->table('org_units')->insert(['id' => 1]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Model::clearBootedModels();
        $this->oldDispatcher === null ? Model::unsetEventDispatcher() : Model::setEventDispatcher($this->oldDispatcher);
        $this->oldResolver === null ? Model::unsetConnectionResolver() : Model::setConnectionResolver($this->oldResolver);
        Container::setInstance($this->oldContainer);
        parent::tearDown();
    }

    private function badgeId(string $code): int
    {
        $existing = $this->db->table('assessment_maker_badges')->where('code', $code)->value('id');

        return $existing ?? $this->db->table('assessment_maker_badges')->insertGetId([
            'code' => $code, 'name' => $code, 'validity_months' => 12, 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function scheme(): CertificationScheme
    {
        $scheme = CertificationScheme::query()->create([
            'code' => 'FORKLIFT', 'name' => 'Forklift', 'org_unit_id' => 1, 'status' => 'active',
        ]);
        foreach (['SAFETY', 'PRACTICAL'] as $code) {
            $scheme->requirements()->create([
                'name' => $code, 'type' => 'assessment_badge', 'badge_id' => $this->badgeId($code),
                'is_required' => true,
            ]);
        }

        return $scheme;
    }

    private function badge(string $code, string $expiry): StaffBadge
    {
        return StaffBadge::query()->create([
            'staff_id' => 1, 'assessment_code' => $code, 'badge_id' => $this->badgeId($code),
            'issued_at' => '2025-12-01 00:00:00', 'expires_at' => $expiry,
        ]);
    }

    public function test_all_badges_required_and_earliest_expiry_wins(): void
    {
        $scheme = $this->scheme();
        $issuer = new IssueStaffCertification(new CertificationRequirementEvaluator);
        $this->badge('SAFETY', '2026-10-01 12:00:00');
        try {
            $issuer->handle($scheme, 1);
            self::fail('Missing badge must prevent certification.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('All assessment badges', $e->getMessage());
        }
        $this->badge('PRACTICAL', '2026-05-01 12:00:00');
        $certificate = $issuer->handle($scheme, 1);
        self::assertSame('2026-05-01', $certificate->expires_at->toDateString());
        self::assertTrue($certificate->isCurrent());
        $this->badge('UNRELATED', '2026-01-02 00:00:00');
        self::assertTrue($certificate->isCurrent());
    }

    public function test_badge_renewal_recomputes_expiry_without_duplicate_certificates(): void
    {
        $scheme = $this->scheme();
        $this->badge('SAFETY', '2026-10-01 12:00:00');
        $short = $this->badge('PRACTICAL', '2026-05-01 12:00:00');
        $issuer = new IssueStaffCertification(new CertificationRequirementEvaluator);
        $certificate = $issuer->handle($scheme, 1);
        $short->update(['expires_at' => '2027-03-01 12:00:00']);
        $listener = new RecheckCertificatesForBadge($issuer, new CertificationRequirementEvaluator);
        $listener->handle(new StaffBadgeChanged(1, $this->badgeId('PRACTICAL')));
        self::assertSame('2026-10-01', $certificate->refresh()->expires_at->toDateString());
        self::assertSame(1, $this->db->table('kn_staff_certifications')->count());
        self::assertSame(1, $certificate->events()->where('event_type', 'badge_validity_recalculated')->count());
        self::assertTrue($certificate->isCurrent());
    }

    public function test_expired_badge_blocks_certificate_and_renewal_restores_current_status(): void
    {
        $scheme = $this->scheme();
        $this->badge('SAFETY', '2026-10-01 12:00:00');
        $short = $this->badge('PRACTICAL', '2026-05-01 12:00:00');
        $issuer = new IssueStaffCertification(new CertificationRequirementEvaluator);
        $certificate = $issuer->handle($scheme, 1);
        CarbonImmutable::setTestNow('2026-06-01 12:00:00');
        self::assertFalse($certificate->isCurrent());
        $certificate->transition(CertificationStatus::Expired, 1, 'validity_expired');
        $short->update(['expires_at' => '2027-05-01 12:00:00']);
        (new RecheckCertificatesForBadge($issuer, new CertificationRequirementEvaluator))
            ->handle(new StaffBadgeChanged(1, $this->badgeId('PRACTICAL')));
        self::assertSame(CertificationStatus::Certified, $certificate->refresh()->status);
        self::assertTrue($certificate->isCurrent());
        self::assertSame('2026-10-01', $certificate->expires_at->toDateString());
    }

    public function test_admin_suspension_is_not_overridden_by_badge_renewal(): void
    {
        $scheme = $this->scheme();
        $this->badge('SAFETY', '2026-10-01 12:00:00');
        $short = $this->badge('PRACTICAL', '2026-05-01 12:00:00');
        $issuer = new IssueStaffCertification(new CertificationRequirementEvaluator);
        $certificate = $issuer->handle($scheme, 1);
        $certificate->transition(CertificationStatus::Suspended, 1, 'manual_suspension');
        $short->update(['expires_at' => '2027-05-01 12:00:00']);
        (new RecheckCertificatesForBadge($issuer, new CertificationRequirementEvaluator))
            ->handle(new StaffBadgeChanged(1, $this->badgeId('PRACTICAL')));
        self::assertSame(CertificationStatus::Suspended, $certificate->refresh()->status);
        self::assertFalse($certificate->isCurrent());
    }

    public function test_new_required_badge_invalidates_existing_certificate_until_earned(): void
    {
        $scheme = $this->scheme();
        $this->badge('SAFETY', '2026-10-01 12:00:00');
        $this->badge('PRACTICAL', '2026-05-01 12:00:00');
        $issuer = new IssueStaffCertification(new CertificationRequirementEvaluator);
        $certificate = $issuer->handle($scheme, 1);
        $scheme->requirements()->create([
            'name' => 'NEW', 'type' => 'assessment_badge', 'badge_id' => $this->badgeId('NEW'), 'is_required' => true,
        ]);
        self::assertFalse($certificate->isCurrent());
        $this->badge('NEW', '2026-02-01 12:00:00');
        (new RecheckCertificatesForBadge($issuer, new CertificationRequirementEvaluator))
            ->handle(new StaffBadgeChanged(1, $this->badgeId('NEW')));
        self::assertSame('2026-02-01', $certificate->refresh()->expires_at->toDateString());
        self::assertTrue($certificate->isCurrent());
    }
}
