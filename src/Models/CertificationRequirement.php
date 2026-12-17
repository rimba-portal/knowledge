<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rimba\AssessmentMaker\Models\Badge;
use Rimba\Knowledge\Support\SeedReferences;

#[Table(name: 'kn_certification_requirements')]
#[Fillable(['certification_scheme_id', 'code', 'name', 'type', 'target_uuid', 'assessment_code', 'badge_id', 'sequence', 'is_required', 'configuration'])]
class CertificationRequirement extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        static::saving(function (self $requirement): void {
            if ($requirement->type === 'assessment_badge' && (
                ! $requirement->is_required || $requirement->badge_id === null || $requirement->target_uuid !== null
            )) {
                throw new \RuntimeException('A certificate requirement must contain one mandatory badge_id.');
            }
        });
    }

    public static function seedMappings(): array
    {
        return ['target_ref' => SeedReferences::target(...)];
    }

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'is_required' => 'boolean', 'configuration' => 'array'];
    }

    public function badge(): BelongsTo
    {
        return $this->belongsTo(Badge::class);
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(CertificationScheme::class, 'certification_scheme_id');
    }
}
