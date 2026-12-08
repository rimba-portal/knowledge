<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rimba\Knowledge\Support\SeedReferences;

#[Table(name: 'kn_certification_requirements')]
#[Fillable(['certification_scheme_id', 'code', 'name', 'type', 'target_uuid', 'sequence', 'is_required', 'configuration'])]
class CertificationRequirement extends Model
{
    use HasUuids;

    public static function seedMappings(): array
    {
        return ['target_ref' => [SeedReferences::class, 'target']];
    }

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'is_required' => 'boolean',
            'configuration' => 'array',
        ];
    }

    public function scheme(): BelongsTo
    {
        return $this->belongsTo(CertificationScheme::class, 'certification_scheme_id');
    }
}
