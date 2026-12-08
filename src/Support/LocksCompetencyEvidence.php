<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Support;

use Illuminate\Database\Eloquent\Model;
use Rimba\Knowledge\Models\CompetencyEvidence;
use RuntimeException;

final class LocksCompetencyEvidence
{
    /** @param list<string> $ids */
    public static function assertMutable(Model $model, array $ids): void
    {
        if ($model->getConnection()->transactionLevel() === 0) {
            throw new RuntimeException('Evidence changes must be performed in a transaction.');
        }

        $parents = CompetencyEvidence::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id', 'status']);
        if ($parents->count() !== count($ids)) {
            throw new RuntimeException('The evidence record does not exist.');
        }
        if ($parents->contains(fn (CompetencyEvidence $evidence): bool => in_array($evidence->status, ['verified', 'void'], true))) {
            throw new RuntimeException('Items and approvals belonging to verified or void evidence are immutable.');
        }
    }
}
