<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Illuminate\Support\Facades\DB;
use Rimba\AssessmentMaker\Models\AssessmentAttempt;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Models\CompetencyTask;
use Rimba\Knowledge\Models\StaffCertification;
use RuntimeException;

final class ProcessCompetencyTrigger
{
    /** @return list<CompetencyTask> */
    public function handle(
        StaffCertification $certification,
        string $trigger,
        int $actorId,
        ?int $absenceDays = null,
        ?AssessmentAttempt $failedAttempt = null,
    ): array {
        return DB::transaction(function () use ($certification, $trigger, $actorId, $absenceDays, $failedAttempt): array {
            $certification = StaffCertification::query()->lockForUpdate()->findOrFail($certification->getKey());
            $metadata = [];
            $actions = match ($trigger) {
                'long_absence' => ['refresher', 'reassessment'],
                'critical_misoperation' => ['retraining', 'reassessment'],
                'recertification_overdue' => ['recertification'],
                'failed_recertification' => ['retraining', 'reassessment', 'recertification'],
                default => throw new RuntimeException('Unsupported competency trigger: '.$trigger),
            };
            if ($trigger === 'long_absence') {
                $threshold = $certification->scheme->metadata['long_absence_threshold_days'] ?? null;
                if (! is_int($threshold) || $threshold < 1 || $absenceDays === null || $absenceDays < $threshold) {
                    throw new RuntimeException('Long absence requires a configured threshold and enough consecutive days.');
                }
                $metadata = ['absence_days' => $absenceDays, 'threshold_days' => $threshold];
            } elseif ($trigger === 'recertification_overdue'
                && ($certification->expires_at === null || $certification->expires_at->isFuture())) {
                throw new RuntimeException('Recertification is not yet overdue.');
            } elseif ($trigger === 'failed_recertification') {
                $attempt = $failedAttempt instanceof AssessmentAttempt
                    ? AssessmentAttempt::query()->lockForUpdate()->find($failedAttempt->getKey()) : null;
                $badgeId = $attempt?->assessment()->value('badge_id');
                if ($attempt === null || $attempt->staff_id !== $certification->staff_id
                    || $attempt->result !== false || $badgeId === null || $attempt->created_at === null
                    || $attempt->created_at->lessThan($certification->issued_at)
                    || ! $certification->scheme->requirements()->where('type', 'assessment_badge')
                        ->where('badge_id', $badgeId)->exists()) {
                    throw new RuntimeException('A failed reassessment attempt for this staff member and certificate is required.');
                }
                $metadata = ['assessment_attempt_id' => (string) $attempt->getKey()];
            }
            $certification = $certification->transition(CertificationStatus::Suspended, $actorId, $trigger);
            $tasks = [];
            foreach ($actions as $action) {
                $tasks[] = CompetencyTask::query()->create([
                    'staff_certification_id' => $certification->getKey(),
                    'staff_id' => $certification->staff_id,
                    'scope_type' => $certification->scope_type,
                    'scope_uuid' => $certification->scope_uuid,
                    'trigger' => $trigger,
                    'action' => $action,
                    'status' => 'open',
                    'created_by' => $actorId,
                    'metadata' => $metadata,
                ]);
            }

            return $tasks;
        });
    }
}
