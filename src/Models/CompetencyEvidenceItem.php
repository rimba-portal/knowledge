<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rimba\Knowledge\Support\LocksCompetencyEvidence;

#[Table(name: 'kn_competency_evidence_items')]
#[Fillable(['competency_evidence_id', 'sequence', 'item_key', 'result', 'observed_at', 'observer_id', 'data'])]
class CompetencyEvidenceItem extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        $guard = function (CompetencyEvidenceItem $item): void {
            $ids = array_unique(array_filter([$item->competency_evidence_id, $item->getRawOriginal('competency_evidence_id')]));
            LocksCompetencyEvidence::assertMutable($item, array_values($ids));
        };
        static::saving($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['observed_at' => 'immutable_datetime', 'data' => 'array'];
    }

    public function evidence(): BelongsTo
    {
        return $this->belongsTo(CompetencyEvidence::class, 'competency_evidence_id');
    }
}
