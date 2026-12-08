<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

#[Table(name: 'kn_certification_events')]
#[Fillable(['staff_certification_id', 'event_type', 'actor_id', 'occurred_at', 'reason_code', 'notes', 'metadata'])]
class CertificationEvent extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new RuntimeException('Certification events are append-only.'));
        static::deleting(fn (): never => throw new RuntimeException('Certification events are append-only.'));
    }

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime', 'metadata' => 'array'];
    }

    public function certification(): BelongsTo
    {
        return $this->belongsTo(StaffCertification::class, 'staff_certification_id');
    }
}
