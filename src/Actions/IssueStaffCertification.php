<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Enums\LearningStatus;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Models\StaffCertification;
use Rimba\Knowledge\Services\CertificationRequirementEvaluator;
use RuntimeException;

final readonly class IssueStaffCertification
{
    public function __construct(private CertificationRequirementEvaluator $evaluator) {}

    public function handle(
        CertificationScheme $scheme,
        int $staffId,
        ?int $jobRoleId = null,
        ?string $scopeType = null,
        ?string $scopeUuid = null,
        ?int $certifiedBy = null,
    ): StaffCertification {
        return DB::transaction(function () use ($scheme, $staffId, $jobRoleId, $scopeType, $scopeUuid, $certifiedBy): StaffCertification {
            // Serialize concurrent completion of two different badges for the same person.
            $staff = DB::table('staff')->where('id', $staffId)->lockForUpdate()->first();
            if ($staff === null) {
                throw new RuntimeException('Unknown staff member.');
            }
            $scheme = CertificationScheme::query()->findOrFail($scheme->getKey());
            if ($scheme->status !== LearningStatus::Active) {
                throw new RuntimeException('Only an active certification scheme can issue certificates.');
            }
            if (($scopeType === null) !== ($scopeUuid === null)
                || ($scheme->scope_type === null) !== ($scheme->scope_uuid === null)
                || ($scopeType !== null && (trim($scopeType) === '' || ! Str::isUuid($scopeUuid)))
                || ($scheme->scope_type !== null && ($scopeType !== $scheme->scope_type || $scopeUuid !== $scheme->scope_uuid))) {
                throw new RuntimeException('Certificate scope must match the scheme scope.');
            }
            if ($scheme->jobRoles()->exists() && ($jobRoleId === null || ! $scheme->jobRoles()->where('job_roles.id', $jobRoleId)->exists())) {
                throw new RuntimeException('Job role is not applicable to certificate.');
            }
            $at = now()->toImmutable();
            $requirements = $this->evaluator->evaluate($scheme, $staffId, $at);
            $expiresAt = $this->evaluator->earliestExpiry($requirements, $at);
            if ($expiresAt === null) {
                throw new RuntimeException('All assessment badges must be current to earn the certificate.');
            }
            $existing = StaffCertification::query()->where('certification_scheme_id', $scheme->getKey())
                ->where('staff_id', $staffId)->where('job_role_id', $jobRoleId)
                ->where('scope_type', $scopeType)->where('scope_uuid', $scopeUuid)
                ->orderByDesc('created_at')->lockForUpdate()->get();
            if ($existing->isNotEmpty()) {
                $latest = $existing->first();
                if (! in_array($latest->status, [CertificationStatus::Certified, CertificationStatus::Expired], true)) {
                    // Administrative blocks cannot be cleared by a badge renewal.
                    return $latest;
                }
                foreach ($existing as $certificate) {
                    if (in_array($certificate->status, [CertificationStatus::Certified, CertificationStatus::Expired], true)) {
                        $certificate->refreshBadgeValidity($expiresAt, $requirements, $at);
                    }
                }

                return $latest->refresh();
            }
            $certification = StaffCertification::query()->create([
                'certification_scheme_id' => $scheme->getKey(), 'staff_id' => $staffId,
                'job_role_id' => $jobRoleId, 'scope_type' => $scopeType, 'scope_uuid' => $scopeUuid,
                'status' => CertificationStatus::Certified, 'issued_at' => $at, 'effective_at' => $at,
                'expires_at' => $expiresAt, 'competency_level' => $scheme->competency_level,
                'validity_value' => null, 'validity_unit' => null,
                'authorization_policy_snapshot' => [
                    'independent_work_minimum_level' => $scheme->metadata['independent_work_minimum_level'] ?? null,
                    'work_authorization_required' => $scheme->work_authorization_required,
                ],
                'certified_by' => $certifiedBy, 'requirements_snapshot' => $requirements,
            ]);
            $certification->events()->create(['event_type' => 'issued', 'actor_id' => $certifiedBy, 'occurred_at' => $at]);

            return $certification;
        });
    }
}
