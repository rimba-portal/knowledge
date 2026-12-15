<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Rimba\AssessmentMaker\Models\StaffBadge;
use Rimba\Knowledge\Enums\CertificationRequirementType;
use Rimba\Knowledge\Models\CertificationScheme;
use RuntimeException;

final class CertificationRequirementEvaluator
{
    /** @return list<array<string, mixed>> */
    public function evaluate(CertificationScheme $scheme, int $staffId, CarbonInterface $at): array
    {
        $requirements = $scheme->requirements()->orderBy('sequence')->orderBy('id')->get();
        if ($requirements->isEmpty()) {
            throw new RuntimeException('A certificate must contain at least one assessment badge.');
        }
        $seen = [];

        return $requirements->map(function ($requirement) use ($staffId, $at, &$seen): array {
            if ($requirement->type !== CertificationRequirementType::AssessmentBadge->value
                || ! $requirement->is_required
                || ! is_string($requirement->assessment_code) || trim($requirement->assessment_code) === ''
                || $requirement->target_uuid !== null) {
                throw new RuntimeException('Every certificate requirement must be a mandatory assessment_badge with assessment_code.');
            }
            $code = $requirement->assessment_code;
            if (isset($seen[$code])) {
                throw new RuntimeException('Duplicate badge in certificate: '.$code);
            }
            $seen[$code] = true;
            $badge = StaffBadge::query()
                ->where('staff_id', $staffId)->where('assessment_code', $code)->first();
            $satisfied = $badge !== null && $badge->issued_at !== null
                && $badge->issued_at->lessThanOrEqualTo($at)
                && $badge->expires_at !== null && $badge->expires_at->greaterThan($at);

            return [
                'requirement_id' => (string) $requirement->getKey(),
                'name' => $requirement->name,
                'type' => CertificationRequirementType::AssessmentBadge->value,
                'assessment_code' => $code,
                'required' => true,
                'satisfied' => $satisfied,
                'evidence' => $badge === null ? null : [
                    'type' => 'assessment_badge', 'id' => (string) $badge->getKey(),
                    'issued_at' => $badge->issued_at?->toAtomString(),
                    'expires_at' => $badge->expires_at?->toAtomString(),
                ],
            ];
        })->all();
    }

    /** @param list<array<string,mixed>> $requirements */
    public function earliestExpiry(array $requirements, CarbonInterface $at): ?CarbonInterface
    {
        foreach ($requirements as $requirement) {
            if (! $requirement['satisfied']) {
                return null;
            }
        }
        $dates = array_map(fn ($item) => CarbonImmutable::parse($item['evidence']['expires_at']), $requirements);
        usort($dates, fn ($a, $b) => $a->getTimestamp() <=> $b->getTimestamp());

        return $dates[0];
    }
}
