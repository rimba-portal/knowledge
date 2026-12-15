<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Listeners;

use Illuminate\Support\Facades\DB;
use Rimba\AssessmentMaker\Events\StaffBadgeChanged;
use Rimba\Knowledge\Actions\IssueStaffCertification;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Enums\LearningStatus;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Models\StaffCertification;
use Rimba\Knowledge\Services\CertificationRequirementEvaluator;

final readonly class RecheckCertificatesForBadge
{
    public function __construct(private IssueStaffCertification $issuer, private CertificationRequirementEvaluator $evaluator) {}

    public function handle(StaffBadgeChanged $event): void
    {
        DB::transaction(function () use ($event): void {
            $schemes = CertificationScheme::query()->where('status', LearningStatus::Active->value)
                ->whereHas('requirements', fn ($query) => $query
                    ->where('type', 'assessment_badge')->where('assessment_code', $event->assessmentCode))
                ->orderBy('id')->get();
            foreach ($schemes as $scheme) {
                $at = now()->toImmutable();
                $requirements = $this->evaluator->evaluate($scheme, $event->staffId, $at);
                $validUntil = $this->evaluator->earliestExpiry($requirements, $at);
                $existing = StaffCertification::query()
                    ->where('staff_id', $event->staffId)
                    ->where('certification_scheme_id', $scheme->getKey())->get();
                foreach ($existing as $certificate) {
                    if ($validUntil === null) {
                        if ($certificate->status === CertificationStatus::Certified) {
                            $certificate->refreshBadgeValidity($at, $requirements, $at);
                            foreach ($certificate->workAuthorizations()->where('status', 'active')->get() as $authorization) {
                                $authorization->suspend();
                            }
                        }

                        continue;
                    }
                    $this->issuer->handle($scheme, $event->staffId, $certificate->job_role_id,
                        $certificate->scope_type, $certificate->scope_uuid);
                }
                if ($validUntil !== null && $existing->isEmpty() && ! $scheme->jobRoles()->exists()) {
                    $this->issuer->handle($scheme, $event->staffId,
                        scopeType: $scheme->scope_type, scopeUuid: $scheme->scope_uuid);
                }
            }
        });
    }
}
