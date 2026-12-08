<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Illuminate\Support\Facades\DB;
use Rimba\Knowledge\Models\CompetencyEvidence;

final class VoidCompetencyEvidence
{
    public function handle(CompetencyEvidence $evidence, int $actorId, string $reason): CompetencyEvidence
    {
        return DB::transaction(function () use ($evidence, $actorId, $reason): CompetencyEvidence {
            $evidence = CompetencyEvidence::query()->lockForUpdate()->findOrFail($evidence->getKey());
            $evidence->void($actorId, $reason);

            return $evidence->refresh();
        });
    }
}
