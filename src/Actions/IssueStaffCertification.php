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

final class IssueStaffCertification
{
    public function __construct(private readonly CertificationRequirementEvaluator $certificationRequirementEvaluator) {}

    public function handle(
        CertificationScheme $scheme,
        int $staffId,
        ?int $jobRoleId = null,
        ?string $scopeType = null,
        ?string $scopeUuid = null,
        ?int $certifiedBy = null,
    ): StaffCertification {
        return DB::transaction(function () use ($scheme, $staffId, $jobRoleId, $scopeType, $scopeUuid, $certifiedBy): StaffCertification {
            $scheme = CertificationScheme::query()->lockForUpdate()->findOrFail($scheme->getKey());
            if ($scheme->status !== LearningStatus::Active) {
                throw new RuntimeException('Only an active certification scheme can issue certifications.');
            }

            if (($scopeType === null) !== ($scopeUuid === null) || ($scheme->scope_type === null) !== ($scheme->scope_uuid === null)) {
                throw new RuntimeException('A certification scope must include both its type and UUID.');
            }

            if ($scopeType !== null && (trim($scopeType) === '' || ! Str::isUuid($scopeUuid))) {
                throw new RuntimeException('The certification scope must have a nonempty type and valid UUID.');
            }

            if ($scheme->scope_type !== null && ($scopeType !== $scheme->scope_type || $scopeUuid !== $scheme->scope_uuid)) {
                throw new RuntimeException('The certification scope does not match the scheme scope.');
            }

            if ($scheme->jobRoles()->exists() && ($jobRoleId === null || ! $scheme->jobRoles()->where('job_roles.id', $jobRoleId)->exists())) {
                throw new RuntimeException('The job role is not applicable to this certification scheme.');
            }

            if ($scheme->validity_days !== null && $scheme->validity_days < 1) {
                throw new RuntimeException('Certification validity must be at least one day.');
            }

            $at = now()->toImmutable();
            $requirements = $this->certificationRequirementEvaluator->evaluate($scheme, $staffId, $at);
            foreach ($requirements as $requirement) {
                if ($requirement['required'] && ! $requirement['satisfied']) {
                    throw new RuntimeException('A mandatory certification requirement is not satisfied: '.$requirement['name']);
                }
            }

            return StaffCertification::query()->create([
                'certification_scheme_id' => $scheme->getKey(),
                'staff_id' => $staffId,
                'job_role_id' => $jobRoleId,
                'scope_type' => $scopeType,
                'scope_uuid' => $scopeUuid,
                'status' => CertificationStatus::Certified,
                'issued_at' => $at,
                'effective_at' => $at,
                'expires_at' => $scheme->validity_days === null ? null : $at->addDays($scheme->validity_days),
                'certified_by' => $certifiedBy,
                'requirements_snapshot' => $requirements,
            ]);
        });
    }
}
