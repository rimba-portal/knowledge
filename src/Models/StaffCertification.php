<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\People\Models\Staff;
use Rimba\Position\Models\JobRole;
use RuntimeException;

#[Table(name: 'kn_staff_certifications')]
#[Fillable(['certification_scheme_id', 'staff_id', 'job_role_id', 'scope_type', 'scope_uuid', 'status', 'issued_at', 'effective_at', 'expires_at', 'certified_by', 'requirements_snapshot', 'metadata'])]
class StaffCertification extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        static::updating(function (StaffCertification $certification): void {
            if ($certification->getRawOriginal('issued_at') !== null && $certification->isDirty([
                'certification_scheme_id', 'staff_id', 'job_role_id', 'scope_type', 'scope_uuid',
                'issued_at', 'effective_at', 'expires_at', 'certified_by', 'requirements_snapshot',
            ])) {
                throw new RuntimeException('Issued certification details and evidence snapshot cannot be changed.');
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

    public function isCurrent(?CarbonInterface $at = null): bool
    {
        $at ??= now();

        return $this->status === CertificationStatus::Certified
            && $this->effective_at !== null
            && $this->effective_at->lessThanOrEqualTo($at)
            && ($this->expires_at === null || $this->expires_at->greaterThan($at));
    }
}
