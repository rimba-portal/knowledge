<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Rimba\Knowledge\Models\CompetencyEvidence;
use Rimba\Knowledge\Models\StaffCertification;
use RuntimeException;

final class CompetencyEvidenceValidator
{
    /** @return array<string, mixed> */
    public function validate(CompetencyEvidence $evidence): array
    {
        $evidence->load(['definition', 'items', 'approvals']);
        $definition = $evidence->definition;
        $configuration = $definition->configuration ?? [];
        $data = $evidence->data ?? [];
        if ($definition->status !== 'active' || ! in_array($definition->evidence_type, [
            'practical_observation', 'ojt', 'laq', 'gage_rr', 'briefing',
            'trainer_supervisor_observation', 'learning_need_analysis', 'misoperation_review',
        ], true)) {
            throw new RuntimeException('The evidence definition must be active and have a supported type.');
        }
        if (($evidence->scope_type === null) !== ($evidence->scope_uuid === null)
            || ($evidence->scope_type !== null && (trim($evidence->scope_type) === '' || ! Str::isUuid($evidence->scope_uuid)))
            || ($definition->scope_type === null) !== ($definition->scope_uuid === null)
            || ($definition->scope_type !== null && ($evidence->scope_type !== $definition->scope_type || $evidence->scope_uuid !== $definition->scope_uuid))) {
            throw new RuntimeException('The evidence scope must match its definition.');
        }
        if (! in_array($evidence->result, ['pass', 'fail', 'not_applicable'], true)
            || $evidence->completed_at === null || $evidence->completed_at->isFuture()
            || ($evidence->started_at !== null && $evidence->started_at->greaterThan($evidence->completed_at))
            || ($evidence->expires_at !== null && $evidence->expires_at->lessThanOrEqualTo($evidence->completed_at))) {
            throw new RuntimeException('Evidence must have a valid result, completion time, and date range.');
        }
        if (array_key_exists('validity_days', $configuration)) {
            $validityDays = $this->nonNegativeInteger($configuration['validity_days'], 'validity_days');
            if ($validityDays === 0 || $evidence->expires_at === null
                || $evidence->expires_at->greaterThan($evidence->completed_at->addDays($validityDays))) {
                throw new RuntimeException('Evidence expiry must not exceed its configured validity.');
            }
        }

        $roles = $configuration['required_approval_roles'] ?? [];
        if (! is_array($roles) || ! array_is_list($roles) || count($roles) !== count(array_unique($roles))) {
            throw new RuntimeException('Required approval roles must be a list of distinct role keys.');
        }
        $approvers = [];
        foreach ($roles as $role) {
            if (! is_string($role) || trim($role) === '') {
                throw new RuntimeException('Approval role keys must be nonempty strings.');
            }
            $approval = $evidence->approvals->firstWhere('role_key', $role);
            if ($approval === null || $approval->decision !== 'approved' || $approval->decided_at === null
                || $approval->decided_at->isFuture() || $approval->decided_at->lessThan($evidence->completed_at)) {
                throw new RuntimeException('The required evidence approval is missing: '.$role);
            }
            $approvers[] = $approval->approver_id;
        }
        if (($configuration['allow_same_approver_for_multiple_roles'] ?? false) !== true && count($approvers) !== count(array_unique($approvers))) {
            throw new RuntimeException('Distinct approval roles require distinct approvers.');
        }

        foreach (['minimum_working_days' => 'working_days', 'minimum_minutes' => 'minutes'] as $configKey => $dataKey) {
            if (array_key_exists($configKey, $configuration)) {
                $minimum = $this->nonNegativeInteger($configuration[$configKey], $configKey);
                $actual = $this->nonNegativeInteger($data[$dataKey] ?? null, $dataKey);
                if ($evidence->result === 'pass' && $actual < $minimum) {
                    throw new RuntimeException("Evidence does not meet {$configKey}.");
                }
            }
        }

        $failedItems = 0;
        foreach ($evidence->items as $item) {
            if (! in_array($item->result, ['pass', 'fail'], true)) {
                throw new RuntimeException('Evidence item results must be pass or fail.');
            }
            if ($definition->evidence_type === 'laq' && ($item->observer_id === null || $item->observed_at === null
                || $item->observed_at->greaterThan($evidence->completed_at)
                || ($evidence->started_at !== null && $item->observed_at->lessThan($evidence->started_at)))) {
                throw new RuntimeException('LAQ lots require an observer and an observation within the evidence period.');
            }
            $failedItems += $item->result === 'fail' ? 1 : 0;
        }
        $minimumItems = $this->nonNegativeInteger($configuration['minimum_items'] ?? 0, 'minimum_items');
        $maximumFailed = $this->nonNegativeInteger($configuration['maximum_failed_items_for_pass'] ?? 0, 'maximum_failed_items_for_pass');
        $requiredOk = $this->nonNegativeInteger($configuration['required_ok_items'] ?? 0, 'required_ok_items');
        $correctiveAction = null;
        if ($definition->evidence_type === 'laq') {
            $oneFailure = $configuration['one_failed_item_action'] ?? null;
            $multipleFailures = $configuration['two_or_more_failed_items_action'] ?? null;
            if ($minimumItems < 1 || $requiredOk < 1 || ! in_array($oneFailure, ['re_ojt', 'retraining'], true) || ! in_array($multipleFailures, ['re_ojt', 'retraining'], true)) {
                throw new RuntimeException('LAQ minimum items, required OK items, and corrective actions must be explicitly configured.');
            }
            $correctiveAction = match (true) {
                $failedItems === 1 => $oneFailure,
                $failedItems >= 2 => $multipleFailures,
                $evidence->items->count() < $minimumItems || $evidence->items->count() < $requiredOk => 'insufficient_evidence',
                default => 'eligible',
            };
        }
        if ($evidence->result === 'pass' && ($evidence->items->count() < $minimumItems
            || $failedItems > $maximumFailed || $evidence->items->count() - $failedItems < $requiredOk)) {
            throw new RuntimeException('Evidence item results do not meet the configured pass criteria. Corrective action: '.($correctiveAction ?? 'review').'.');
        }

        if (isset($configuration['maximum_days_after_start'])) {
            $days = $this->nonNegativeInteger($configuration['maximum_days_after_start'], 'maximum_days_after_start');
            if (($configuration['relative_to'] ?? null) !== 'ojt_started_at' || ! is_string($data['ojt_started_at'] ?? null)) {
                throw new RuntimeException('A briefing deadline requires an OJT start date.');
            }
            $start = CarbonImmutable::parse($data['ojt_started_at']);
            if ($evidence->completed_at->lessThan($start) || $evidence->completed_at->greaterThan($start->addDays($days))) {
                throw new RuntimeException('The briefing was outside the configured OJT window.');
            }
        }

        if ($definition->evidence_type === 'ojt'
            && (($configuration['buddy_requires_supervisor_recommendation'] ?? false) || ($configuration['buddy_requires_zero_quality_issues'] ?? false))
            && ! isset($configuration['buddy_minimum_certified_days'])) {
            throw new RuntimeException('OJT buddy controls require a minimum certification age.');
        }
        if ($definition->evidence_type === 'ojt' && isset($configuration['buddy_minimum_certified_days'])) {
            $days = $this->nonNegativeInteger($configuration['buddy_minimum_certified_days'], 'buddy_minimum_certified_days');
            $buddy = StaffCertification::query()->find($data['buddy_certification_id'] ?? null);
            if ($evidence->started_at === null || $evidence->scope_type === null || $buddy === null || $buddy->staff_id === $evidence->staff_id || $buddy->competency_level === null || $buddy->competency_level < 2
                || ! $buddy->isCurrent($evidence->started_at) || $buddy->issued_at === null
                || $buddy->issued_at->greaterThan($evidence->started_at->subDays($days))
                || $buddy->scope_type !== $evidence->scope_type || $buddy->scope_uuid !== $evidence->scope_uuid) {
                throw new RuntimeException('OJT requires an eligible buddy certification for the same scope.');
            }
            if (($configuration['buddy_requires_supervisor_recommendation'] ?? false) && ($data['buddy_supervisor_recommendation'] ?? null) !== true) {
                throw new RuntimeException('OJT buddy supervisor recommendation is required.');
            }
            if (($configuration['buddy_requires_zero_quality_issues'] ?? false) && ($data['buddy_quality_clearance'] ?? null) !== true) {
                throw new RuntimeException('OJT buddy quality clearance must be verified.');
            }
        }

        return [
            'definition_id' => (string) $definition->getKey(),
            'definition_code' => $definition->code,
            'definition_name' => $definition->name,
            'evidence_type' => $definition->evidence_type,
            'configuration' => $configuration,
            'staff_id' => $evidence->staff_id,
            'scope_type' => $evidence->scope_type,
            'scope_uuid' => $evidence->scope_uuid,
            'result' => $evidence->result,
            'started_at' => $evidence->started_at?->toAtomString(),
            'completed_at' => $evidence->completed_at->toAtomString(),
            'expires_at' => $evidence->expires_at?->toAtomString(),
            'data' => $data,
            'items' => $evidence->items->map(fn ($item): array => $item->only(['id', 'sequence', 'item_key', 'result', 'observed_at', 'observer_id', 'data']))->all(),
            'approvals' => $evidence->approvals->map(fn ($approval): array => $approval->only(['id', 'role_key', 'approver_id', 'decision', 'decided_at', 'comments']))->all(),
            'corrective_action' => $correctiveAction,
        ];
    }

    private function nonNegativeInteger(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 0) {
            throw new RuntimeException("{$field} must be a nonnegative integer.");
        }

        return $value;
    }
}
