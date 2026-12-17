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
            throw new RuntimeException('A certificate must contain at least one badge.');
        }
        $seen = [];

        return $requirements->map(function ($requirement) use ($staffId, $at, &$seen): array {
            if ($requirement->type !== CertificationRequirementType::AssessmentBadge->value
                || ! $requirement->is_required || $requirement->badge_id === null
                || $requirement->target_uuid !== null) {
                throw new RuntimeException('Every certificate requirement must reference a mandatory badge_id.');
            }
            $id = (int) $requirement->badge_id;
            if (isset($seen[$id])) {
                throw new RuntimeException('Duplicate badge in certificate: '.$id);
            }
            $seen[$id] = true;
            $badge = StaffBadge::query()->where('staff_id', $staffId)->where('badge_id', $id)->first();
            $satisfied = $badge !== null && $badge->issued_at !== null && $badge->issued_at->lessThanOrEqualTo($at)
                && $badge->expires_at !== null && $badge->expires_at->greaterThan($at);

            return [
                'requirement_id' => (string) $requirement->getKey(), 'name' => $requirement->name,
                'type' => CertificationRequirementType::AssessmentBadge->value, 'badge_id' => $id,
                'required' => true, 'satisfied' => $satisfied,
                'evidence' => $badge === null ? null : [
                    'type' => 'staff_badge', 'id' => (string) $badge->getKey(),
                    'issued_at' => $badge->issued_at?->toAtomString(),
                    'expires_at' => $badge->expires_at?->toAtomString(),
                ],
            ];
        })->all();
    }

    /** @param list<array<string,mixed>> $requirements */
    public function earliestExpiry(array $requirements, CarbonInterface $at): ?CarbonInterface
    {
        if ($requirements === []) {
            return null;
        }
        foreach ($requirements as $item) {
            if (! $item['satisfied']) {
                return null;
            }
        }
        $dates = array_map(fn ($item) => CarbonImmutable::parse($item['evidence']['expires_at']), $requirements);
        usort($dates, fn ($a, $b) => $a->getTimestamp() <=> $b->getTimestamp());

        return $dates[0];
    }
}
