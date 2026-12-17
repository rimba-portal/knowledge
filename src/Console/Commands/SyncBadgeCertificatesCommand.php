<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Rimba\AssessmentMaker\Models\StaffBadge;
use Rimba\Knowledge\Actions\IssueStaffCertification;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Enums\LearningStatus;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Models\StaffCertification;
use Rimba\Knowledge\Services\CertificationRequirementEvaluator;

#[Description('Reconcile certificate bundles against current assessment badges.')]
#[Signature('knowledge:sync-badge-certificates')]
final class SyncBadgeCertificatesCommand extends Command
{
    public function handle(IssueStaffCertification $issuer, CertificationRequirementEvaluator $evaluator): int
    {
        $schemes = CertificationScheme::query()->where('status', LearningStatus::Active->value)->get();
        foreach ($schemes as $scheme) {
            // A role-bearing certificate can be refreshed in its existing context only.
            $staffIds = StaffBadge::query()->distinct()->pluck('staff_id');
            foreach ($staffIds as $staffId) {
                $at = now()->toImmutable();
                try {
                    $requirements = $evaluator->evaluate($scheme, (int) $staffId, $at);
                } catch (\RuntimeException $e) {
                    $this->components->warn($scheme->code.': '.$e->getMessage());

                    continue;
                }
                $validUntil = $evaluator->earliestExpiry($requirements, $at);
                $existing = StaffCertification::query()->where('certification_scheme_id', $scheme->getKey())
                    ->where('staff_id', $staffId)->get();
                if ($validUntil === null) {
                    foreach ($existing as $certificate) {
                        if ($certificate->status === CertificationStatus::Certified) {
                            DB::transaction(function () use ($certificate, $at, $requirements): void {
                                $certificate->invalidateForMissingBadges($requirements, $at);
                                foreach ($certificate->workAuthorizations()->where('status', 'active')->get() as $authorization) {
                                    $authorization->suspend();
                                }
                            });
                        }
                    }

                    continue;
                }
                foreach ($existing as $certificate) {
                    $issuer->handle($scheme, (int) $staffId, $certificate->job_role_id,
                        $certificate->scope_type, $certificate->scope_uuid);
                }
                if ($existing->isEmpty() && ! $scheme->jobRoles()->exists()) {
                    $issuer->handle($scheme, (int) $staffId,
                        scopeType: $scheme->scope_type, scopeUuid: $scheme->scope_uuid);
                }
            }
        }

        return self::SUCCESS;
    }
}
