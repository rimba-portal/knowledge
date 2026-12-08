<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Illuminate\Support\Facades\DB;
use Rimba\Knowledge\Models\CompetencyEvidence;
use Rimba\Knowledge\Services\CompetencyEvidenceValidator;

final class VerifyCompetencyEvidence
{
    public function __construct(private readonly CompetencyEvidenceValidator $validator) {}

    public function handle(CompetencyEvidence $evidence, int $verifierId): CompetencyEvidence
    {
        return DB::transaction(function () use ($evidence, $verifierId): CompetencyEvidence {
            $evidence = CompetencyEvidence::query()->lockForUpdate()->findOrFail($evidence->getKey());
            $evidence->verify($this->validator, $verifierId);

            return $evidence->refresh();
        });
    }
}
