<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Rimba\Knowledge\Services\CompetencyEvidenceValidator;
use RuntimeException;

#[Table(name: 'kn_competency_evidences')]
#[Fillable(['competency_evidence_definition_id', 'staff_id', 'certification_scheme_id', 'course_assignment_id', 'scope_type', 'scope_uuid', 'status', 'result', 'started_at', 'completed_at', 'expires_at', 'data'])]
class CompetencyEvidence extends Model
{
    use HasUuids;

    private bool $controlledTransition = false;

    protected static function booted(): void
    {
        static::creating(function (CompetencyEvidence $evidence): void {
            if (in_array($evidence->status, ['verified', 'void'], true) || $evidence->evidence_snapshot !== null) {
                throw new RuntimeException('Evidence must be verified or voided through its controlled action.');
            }
        });
        static::updating(function (CompetencyEvidence $evidence): void {
            if ($evidence->getConnection()->transactionLevel() === 0) {
                throw new RuntimeException('Evidence changes must be performed in a transaction.');
            }
            $storedStatus = $evidence->newQuery()->whereKey($evidence->getKey())->lockForUpdate()->value('status');
            if (in_array($storedStatus, ['verified', 'void'], true)
                || in_array($evidence->getRawOriginal('status'), ['verified', 'void'], true)
                || in_array($evidence->status, ['verified', 'void'], true)
                || $evidence->isDirty(['evidence_snapshot', 'verified_at', 'verified_by', 'voided_at', 'voided_by', 'void_reason'])) {
                if (! $evidence->controlledTransition) {
                    throw new RuntimeException('Verified evidence is immutable; use the controlled void action.');
                }
            }
        });
        static::deleting(fn (): never => throw new RuntimeException('Evidence history cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'data' => 'array',
            'evidence_snapshot' => 'array',
        ];
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(CompetencyEvidenceDefinition::class, 'competency_evidence_definition_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CompetencyEvidenceItem::class)->orderBy('sequence');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(CompetencyEvidenceApproval::class)->orderBy('role_key');
    }

    public function verify(CompetencyEvidenceValidator $validator, int $verifierId): void
    {
        $this->lockForTransition();
        if ($this->status !== 'submitted') {
            throw new RuntimeException('Only submitted evidence can be verified.');
        }

        $snapshot = $validator->validate($this);
        $this->controlledTransition = true;
        try {
            $this->forceFill([
                'status' => 'verified',
                'verified_by' => $verifierId,
                'verified_at' => now(),
                'evidence_snapshot' => $snapshot,
            ])->save();
        } finally {
            $this->controlledTransition = false;
        }
    }

    public function void(int $actorId, string $reason): void
    {
        $this->lockForTransition();
        if ($this->status !== 'verified' || trim($reason) === '') {
            throw new RuntimeException('Only verified evidence can be voided, with a reason.');
        }

        $this->controlledTransition = true;
        try {
            $this->forceFill(['status' => 'void', 'voided_by' => $actorId, 'voided_at' => now(), 'void_reason' => $reason])->save();
        } finally {
            $this->controlledTransition = false;
        }
    }

    private function lockForTransition(): void
    {
        if ($this->getConnection()->transactionLevel() === 0) {
            throw new RuntimeException('Evidence transitions must be performed in a transaction.');
        }

        $current = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
        $this->setRawAttributes($current->getAttributes(), true);
        $this->unsetRelations();
    }
}
