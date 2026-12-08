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
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\People\Models\Staff;
use Rimba\Position\Models\JobRole;
use RuntimeException;

#[Table(name: 'kn_staff_certifications')]
#[Fillable(['certification_scheme_id', 'staff_id', 'job_role_id', 'scope_type', 'scope_uuid', 'status', 'issued_at', 'effective_at', 'expires_at', 'certified_by', 'requirements_snapshot', 'competency_level', 'validity_value', 'validity_unit', 'authorization_policy_snapshot', 'metadata'])]
class StaffCertification extends Model
{
    use HasUuids;

    private bool $controlledStatusChange = false;

    protected static function booted(): void
    {
        static::updating(function (StaffCertification $certification): void {
            if ($certification->getRawOriginal('issued_at') !== null && $certification->isDirty([
                'certification_scheme_id', 'staff_id', 'job_role_id', 'scope_type', 'scope_uuid',
                'issued_at', 'effective_at', 'expires_at', 'certified_by', 'requirements_snapshot',
                'competency_level', 'validity_value', 'validity_unit',
                'authorization_policy_snapshot',
            ])) {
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
        return $this->belongsTo(JobRole::class);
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
        if (! in_array($status, [CertificationStatus::Pending, CertificationStatus::Suspended, CertificationStatus::Decertified, CertificationStatus::Expired, CertificationStatus::Withdrawn], true)
            || trim($reasonCode) === '') {
            throw new RuntimeException('A supported blocking status and reason code are required.');
        }

        return DB::transaction(function () use ($status, $actorId, $reasonCode, $notes): self {
            $certification = self::query()->lockForUpdate()->findOrFail($this->getKey());
            if (! in_array($certification->status, [CertificationStatus::Certified, CertificationStatus::Suspended, CertificationStatus::Pending], true)
                || $certification->status === $status || $certification->issued_at === null) {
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

    public function isCurrent(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->status === CertificationStatus::Certified
            && $this->effective_at !== null
            && $this->effective_at->lessThanOrEqualTo($at)
            && ($this->expires_at === null || $this->expires_at->greaterThan($at));
    }
}
