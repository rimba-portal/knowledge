<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Rimba\AssessmentMaker\Models\StaffBadge;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Enums\LearningStatus;
use Rimba\People\Models\Staff;
use Rimba\Position\Models\JobRole;
use RuntimeException;

#[Table(name: 'kn_staff_certifications')]
#[Fillable(['certification_scheme_id', 'staff_id', 'job_role_id', 'scope_type', 'scope_uuid', 'status', 'issued_at', 'effective_at', 'expires_at', 'certified_by', 'requirements_snapshot', 'competency_level', 'validity_value', 'validity_unit', 'authorization_policy_snapshot', 'metadata'])]
class StaffCertification extends Model
{
    use HasUuids;

    private bool $controlledStatusChange = false;

    private bool $controlledBadgeRefresh = false;

    protected static function booted(): void
    {
        static::updating(function (StaffCertification $certification): void {
            if ($certification->getRawOriginal('issued_at') !== null && (
                $certification->isDirty([
                    'certification_scheme_id',
                    'staff_id',
                    'job_role_id',
                    'scope_type',
                    'scope_uuid',
                    'issued_at',
                    'effective_at',
                    'certified_by',
                    'competency_level',
                    'validity_value',
                    'validity_unit',
                    'authorization_policy_snapshot',
                ]) || ($certification->isDirty(['expires_at', 'requirements_snapshot']) && ! $certification->controlledBadgeRefresh)
            )) {
                throw new RuntimeException('Issued certification details and evidence snapshot cannot be changed.');
            }
            if ($certification->getRawOriginal('issued_at') !== null && $certification->isDirty('status') && ! $certification->controlledStatusChange) {
                throw new RuntimeException('Use a certification lifecycle action to change status.');
            }
        });
        static::deleting(function (StaffCertification $certification): void {
            if ($certification->issued_at !== null) {
                throw new RuntimeException('An issued certification cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => CertificationStatus::class,
            'issued_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'requirements_snapshot' => 'array',
            'competency_level' => 'integer',
            'validity_value' => 'integer',
            'authorization_policy_snapshot' => 'array',
            'metadata' => 'array',
        ];
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(CertificationScheme::class, 'certification_scheme_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function jobRole(): BelongsTo
    {
        return $this->belongsTo(JobRole::class, 'job_role_id', 'id');
    }

    public function certifier(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'certified_by');
    }

    public function workAuthorizations(): HasMany
    {
        return $this->hasMany(WorkAuthorization::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CertificationEvent::class);
    }

    public function transition(CertificationStatus $status, int $actorId, string $reasonCode, ?string $notes = null): self
    {
        if (
            ! in_array($status, [CertificationStatus::Pending, CertificationStatus::Suspended, CertificationStatus::Decertified, CertificationStatus::Expired, CertificationStatus::Withdrawn], true)
            || trim($reasonCode) === ''
        ) {
            throw new RuntimeException('A supported blocking status and reason code are required.');
        }

        return DB::transaction(function () use ($status, $actorId, $reasonCode, $notes): self {
            $certification = self::query()->lockForUpdate()->findOrFail($this->getKey());
            if (
                ! in_array($certification->status, [CertificationStatus::Certified, CertificationStatus::Suspended, CertificationStatus::Pending], true)
                || $certification->status === $status || $certification->issued_at === null
            ) {
                throw new RuntimeException('This certification status transition is not permitted.');
            }
            if ($status === CertificationStatus::Expired && ($certification->expires_at === null || $certification->expires_at->isFuture())) {
                throw new RuntimeException('A certification cannot expire before its expiry time.');
            }
            $previous = $certification->status;
            $certification->controlledStatusChange = true;
            try {
                $certification->forceFill(['status' => $status])->save();
            } finally {
                $certification->controlledStatusChange = false;
            }
            $certification->events()->create([
                'event_type' => $status->value,
                'actor_id' => $actorId,
                'occurred_at' => now(),
                'reason_code' => $reasonCode,
                'notes' => $notes,
                'metadata' => ['previous_status' => $previous->value],
            ]);
            foreach ($certification->workAuthorizations()->where('status', 'active')->orderBy('id')->lockForUpdate()->get() as $authorization) {
                $authorization->suspend();
            }

            return $certification;
        });
    }

    /** Recalculate the live expiry without rewriting immutable issuance details. */
    public function refreshBadgeValidity(CarbonInterface $expiresAt, array $requirements, CarbonInterface $at): void
    {
        if (! in_array($this->status, [CertificationStatus::Certified, CertificationStatus::Expired], true) || $this->issued_at === null) {
            throw new RuntimeException('A blocked certificate cannot be renewed automatically.');
        }
        $previous = $this->expires_at?->toAtomString();
        if ($previous === $expiresAt->toAtomString() && $this->status === CertificationStatus::Certified && $this->requirements_snapshot === $requirements) {
            return;
        }
        $reactivated = $this->status === CertificationStatus::Expired;
        $this->controlledBadgeRefresh = true;
        $this->controlledStatusChange = $reactivated;
        try {
            $this->forceFill([
                'expires_at' => $expiresAt,
                'requirements_snapshot' => $requirements,
                'status' => CertificationStatus::Certified,
            ])->save();
        } finally {
            $this->controlledBadgeRefresh = false;
            $this->controlledStatusChange = false;
        }
        $this->events()->create([
            'event_type' => 'badge_validity_recalculated',
            'occurred_at' => $at,
            'metadata' => ['previous_expires_at' => $previous, 'expires_at' => $expiresAt->toAtomString(), 'restored_from_expired' => $reactivated],
        ]);
    }

    /** Mark a certificate invalid without changing its historical issuance. */
    public function invalidateForMissingBadges(array $requirements, CarbonInterface $at): void
    {
        if ($this->status !== CertificationStatus::Certified || $this->issued_at === null) {
            return;
        }
        $this->controlledStatusChange = true;
        $this->controlledBadgeRefresh = true;
        try {
            $this->forceFill([
                'status' => CertificationStatus::Expired,
                'expires_at' => $at,
                'requirements_snapshot' => $requirements,
            ])->save();
        } finally {
            $this->controlledStatusChange = false;
            $this->controlledBadgeRefresh = false;
        }
        $this->events()->create([
            'event_type' => 'badge_requirements_unsatisfied', 'occurred_at' => $at,
            'metadata' => ['reason' => 'missing_or_expired_required_badge'],
        ]);
    }

    public function isCurrent(?CarbonInterface $at = null): bool
    {
        $at ??= now();
        if (
            $this->status !== CertificationStatus::Certified
            || $this->effective_at === null || $this->effective_at->greaterThan($at)
            || ($this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($at))
        ) {
            return false;
        }
        // Live bundle composition must be used: administrators may add/remove required badges.
        $scheme = $this->scheme()->first();
        if ($scheme === null || $scheme->status !== LearningStatus::Active) {
            return false;
        }
        $requirements = $scheme->requirements()->get();
        if ($requirements->isEmpty()) {
            return false;
        }
        $ids = [];
        $earliest = null;
        foreach ($requirements as $requirement) {
            $id = $requirement->badge_id;
            if (
                $requirement->type !== 'assessment_badge' || ! $requirement->is_required
                || $id === null || $requirement->target_uuid !== null
                || isset($ids[$id])
            ) {
                return false;
            }
            $ids[$id] = true;
            $badge = StaffBadge::query()->where('staff_id', $this->staff_id)
                ->where('badge_id', $id)->first();
            if (
                $badge === null || $badge->issued_at === null || $badge->issued_at->greaterThan($at)
                || $badge->expires_at === null || $badge->expires_at->lessThanOrEqualTo($at)
            ) {
                return false;
            }
            if ($earliest === null || $badge->expires_at->lessThan($earliest)) {
                $earliest = $badge->expires_at;
            }
        }

        return $earliest !== null && $this->expires_at !== null
            && $this->expires_at->getTimestamp() === $earliest->getTimestamp();
    }
}
