<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

#[Table(name: 'kn_competency_tasks')]
#[Fillable(['staff_certification_id', 'staff_id', 'scope_type', 'scope_uuid', 'trigger', 'action', 'status', 'created_by', 'metadata'])]
class CompetencyTask extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new RuntimeException('Competency tasks cannot be modified without a controlled workflow.'));
        static::deleting(fn (): never => throw new RuntimeException('Competency tasks cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function certification(): BelongsTo
    {
        return $this->belongsTo(StaffCertification::class, 'staff_certification_id');
    }
}
