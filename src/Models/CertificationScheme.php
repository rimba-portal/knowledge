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
use Rimba\Base\Contracts\AfterJsonSeed;
use Rimba\Knowledge\Enums\LearningStatus;
use Rimba\Organization\Models\OrgTeam;
use Rimba\Organization\Models\OrgUnit;
use Rimba\Position\Models\JobRole;

#[Table(name: 'kn_certification_schemes')]
#[Fillable(['code', 'name', 'description', 'org_unit_id', 'org_team_id', 'scope_type', 'scope_uuid', 'status', 'validity_days', 'validity_value', 'validity_unit', 'personnel_category', 'competency_level', 'work_authorization_required', 'recertification_lead_days', 'metadata'])]
class CertificationScheme extends Model implements AfterJsonSeed
{
    use HasUuids;

    public static function seedMappings(): array
    {
        return ['job_role_codes' => fn ($value): array => []];
    }

    public function afterJsonSeed(array $payload): void
    {
        if (! array_key_exists('job_role_codes', $payload)) {
            return;
        }
        if (! is_array($payload['job_role_codes']) || ! array_is_list($payload['job_role_codes'])) {
            throw new \RuntimeException('job_role_codes must be a list of role codes.');
        }
        $ids = [];
        foreach ($payload['job_role_codes'] as $code) {
            if (! is_string($code) || $code === '') {
                throw new \RuntimeException('Every job role code must be a nonempty string.');
            }
            $ids[] = JobRole::query()->where('code', $code)->sole()->getKey();
        }
        $this->jobRoles()->syncWithoutDetaching($ids);
    }

    protected function casts(): array
    {
        return [
            'status' => LearningStatus::class,
            'validity_days' => 'integer',
            'validity_value' => 'integer',
            'competency_level' => 'integer',
            'work_authorization_required' => 'boolean',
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
        return $this->belongsToMany(JobRole::class, 'kn_certification_scheme_job_roles', 'certification_scheme_id', 'job_role_id');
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
