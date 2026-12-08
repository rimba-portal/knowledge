<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Rimba\Organization\Models\OrgUnit;

#[Table(name: 'kn_competency_evidence_definitions')]
#[Fillable(['code', 'name', 'description', 'evidence_type', 'org_unit_id', 'scope_type', 'scope_uuid', 'status', 'configuration'])]
class CompetencyEvidenceDefinition extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return ['configuration' => 'array'];
    }

    public function orgUnit(): BelongsTo
    {
        return $this->belongsTo(OrgUnit::class);
    }
}
