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
    public function __construct(private CertificationRequirementEvaluator $certificationRequirementEvaluator) {}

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

            if ($scheme->competency_level !== null && ($scheme->competency_level < 1 || $scheme->competency_level > 4)) {
                throw new RuntimeException('A certificate must have a competency level between 1 and 4.');
            }
            if (($scheme->validity_value === null) !== ($scheme->validity_unit === null)
                || ($scheme->validity_value !== null && ($scheme->validity_value < 1 || ! in_array($scheme->validity_unit, ['days', 'months', 'years'], true)))) {
                throw new RuntimeException('Certification validity requires a positive value and a unit of days, months, or years.');
            }

            $at = now()->toImmutable();
            $validityValue = $scheme->validity_value ?? $scheme->validity_days;
            $validityUnit = $scheme->validity_unit ?? ($validityValue === null ? null : 'days');
            $expiresAt = match ($validityUnit) {
                'days' => $at->addDays($validityValue),
                'months' => $at->addMonthsNoOverflow($validityValue),
                'years' => $at->addYearsNoOverflow($validityValue),
                default => null,
            };
            $requirements = $this->certificationRequirementEvaluator->evaluate($scheme, $staffId, $at);
            foreach ($requirements as $requirement) {
                if ($requirement['required'] && ! $requirement['satisfied']) {
                    throw new RuntimeException('A mandatory certification requirement is not satisfied: '.$requirement['name']);
                }
            }

            $certification = StaffCertification::query()->create([
                'certification_scheme_id' => $scheme->getKey(),
                'staff_id' => $staffId,
                'job_role_id' => $jobRoleId,
                'scope_type' => $scopeType,
                'scope_uuid' => $scopeUuid,
                'status' => CertificationStatus::Certified,
                'issued_at' => $at,
                'effective_at' => $at,
                'expires_at' => $expiresAt,
                'competency_level' => $scheme->competency_level,
                'validity_value' => $validityValue,
                'validity_unit' => $validityUnit,
                'authorization_policy_snapshot' => [
                    'independent_work_minimum_level' => $scheme->metadata['independent_work_minimum_level'] ?? null,
                    'work_authorization_required' => $scheme->work_authorization_required,
                ],
                'certified_by' => $certifiedBy,
                'requirements_snapshot' => $requirements,
            ]);
            $certification->events()->create([
                'event_type' => 'issued',
                'actor_id' => $certifiedBy,
                'occurred_at' => $at,
            ]);

            return $certification;
        });
    }
}
