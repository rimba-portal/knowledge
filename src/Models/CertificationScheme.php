<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Rimba\Knowledge\Enums\LearningStatus;
use Rimba\Organization\Models\OrgTeam;
use Rimba\Organization\Models\OrgUnit;
use Rimba\Position\Models\JobRole;

#[Table(name: 'kn_certification_schemes')]
#[Fillable(['code', 'name', 'description', 'org_unit_id', 'org_team_id', 'scope_type', 'scope_uuid', 'status', 'validity_days', 'recertification_lead_days', 'metadata'])]
class CertificationScheme extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'status' => LearningStatus::class,
            'validity_days' => 'integer',
            'recertification_lead_days' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function orgUnit(): BelongsTo
    {
        return $this->belongsTo(OrgUnit::class);
    }

    public function orgTeam(): BelongsTo
    {
        return $this->belongsTo(OrgTeam::class);
    }

    public function jobRoles(): BelongsToMany
    {
        return $this->belongsToMany(JobRole::class, 'kn_certification_scheme_job_roles');
    }

    public function requirements(): HasMany
    {
        return $this->hasMany(CertificationRequirement::class)->orderBy('sequence')->orderBy('id');
    }

    public function certifications(): HasMany
    {
        return $this->hasMany(StaffCertification::class);
    }
}
