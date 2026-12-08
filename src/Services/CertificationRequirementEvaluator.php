<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Services;

use Carbon\CarbonInterface;
use Rimba\Knowledge\Enums\AssignmentStatus;
use Rimba\Knowledge\Enums\AttemptStatus;
use Rimba\Knowledge\Enums\CertificationRequirementType;
use Rimba\Knowledge\Models\CertificationRequirement;
use Rimba\Knowledge\Models\CertificationScheme;
use Rimba\Knowledge\Models\CourseAssignment;
use Rimba\Knowledge\Models\QualificationAttempt;
use RuntimeException;

final class CertificationRequirementEvaluator
{
    /** @return list<array<string, mixed>> */
    public function evaluate(CertificationScheme $scheme, int $staffId, CarbonInterface $at): array
    {
        return $scheme->requirements()->lockForUpdate()->get()
            ->map(fn (CertificationRequirement $requirement): array => $this->evaluateRequirement($requirement, $staffId, $at))
            ->all();
    }

    /** @return array<string, mixed> */
    private function evaluateRequirement(CertificationRequirement $requirement, int $staffId, CarbonInterface $at): array
    {
        $type = CertificationRequirementType::tryFrom($requirement->type);
        $configuration = $requirement->configuration ?? [];
        $evidence = null;

        if ($type === null && $requirement->is_required) {
            throw new RuntimeException('Unknown required certification requirement type for '.$requirement->name.': '.$requirement->type);
        }

        if ($type !== null && ($requirement->target_uuid === null || $requirement->target_uuid === '')) {
            throw new RuntimeException('A certification requirement must identify its target: '.$requirement->name);
        }

        if ($type === CertificationRequirementType::CourseCompletion && $requirement->target_uuid !== null) {
            $assignment = CourseAssignment::query()
                ->where('course_id', $requirement->target_uuid)
                ->where('staff_id', $staffId)
                ->where('status', AssignmentStatus::Completed->value)
                ->whereNotNull('completed_at')
                ->where('completed_at', '<=', $at)
                ->first();

            if ($assignment !== null) {
                $evidence = [
                    'type' => 'course_assignment',
                    'id' => (string) $assignment->getKey(),
                    'completed_at' => $assignment->completed_at->toAtomString(),
                ];
            }
        } elseif ($type === CertificationRequirementType::QualificationTest && $requirement->target_uuid !== null) {
            $minimumScore = $configuration['minimum_score'] ?? null;
            if ($minimumScore !== null && (! is_numeric($minimumScore) || $minimumScore < 0 || $minimumScore > 100)) {
                throw new RuntimeException('The qualification requirement minimum score must be between 0 and 100.');
            }

            $query = QualificationAttempt::query()
                ->where('qualification_test_id', $requirement->target_uuid)
                ->where('staff_id', $staffId)
                ->where('status', AttemptStatus::Submitted->value)
                ->where('passed', true)
                ->whereNotNull('score')
                ->whereColumn('score', '>=', 'passing_score_snapshot')
                ->whereNotNull('submitted_at')
                ->where('submitted_at', '<=', $at)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $at));

            if ($minimumScore !== null) {
                $query->where('score', '>=', $minimumScore);
            }

            $attempt = $query->orderByDesc('submitted_at')->orderBy('id')->first();
            if ($attempt !== null) {
                $evidence = [
                    'type' => 'qualification_attempt',
                    'id' => (string) $attempt->getKey(),
                    'score' => $attempt->score,
                    'submitted_at' => $attempt->submitted_at->toAtomString(),
                    'expires_at' => $attempt->expires_at?->toAtomString(),
                ];
            }
        }

        return [
            'requirement_id' => (string) $requirement->getKey(),
            'name' => $requirement->name,
            'type' => $requirement->type,
            'target_uuid' => $requirement->target_uuid,
            'required' => $requirement->is_required,
            'configuration' => $configuration,
            'satisfied' => $evidence !== null,
            'evidence' => $evidence,
        ];
    }
}
