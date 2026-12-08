<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rimba\Knowledge\Support\LocksCompetencyEvidence;

#[Table(name: 'kn_competency_evidence_approvals')]
#[Fillable(['competency_evidence_id', 'role_key', 'approver_id', 'decision', 'decided_at', 'comments'])]
class CompetencyEvidenceApproval extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        $guard = function (CompetencyEvidenceApproval $approval): void {
            $ids = array_unique(array_filter([$approval->competency_evidence_id, $approval->getRawOriginal('competency_evidence_id')]));
            LocksCompetencyEvidence::assertMutable($approval, array_values($ids));
        };
        static::saving($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['decided_at' => 'immutable_datetime'];
    }

    public function evidence(): BelongsTo
    {
        return $this->belongsTo(CompetencyEvidence::class, 'competency_evidence_id');
    }
}
