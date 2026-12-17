<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Rimba\Base\Contracts\AfterJsonSeed;
use Rimba\Knowledge\Concerns\InteractsWithKnowledgeApplicabilities;
use Rimba\Knowledge\Enums\DocumentStatus;
use Rimba\Knowledge\Enums\RevisionStatus;
use Rimba\Organization\Models\OrgTeam;
use Rimba\Organization\Models\OrgUnit;

#[Table(name: 'kn_documents')]
#[Fillable([
    'code',
    'name',
    'description',
    'document_type_id',
    'org_unit_id',
    'org_team_id',
    'current_revision_id',
    'status',
    'external_attributes',
])]
class Document extends Model implements AfterJsonSeed
{
    use HasUuids;
    use InteractsWithKnowledgeApplicabilities;
    use SoftDeletes;

    public static function seedMappings(): array
    {
        return ['current_revision_code' => fn ($value): array => []];
    }

    public function afterJsonSeed(array $payload): void
    {
        if (array_key_exists('current_revision_code', $payload)) {
            $revision = $this->revisions()->where('revision_code', $payload['current_revision_code'])->sole();
            if (! in_array($revision->status, [RevisionStatus::Approved, RevisionStatus::Effective], true)) {
                throw new \RuntimeException('A seeded current revision must already be approved.');
            }
            $this->update(['current_revision_id' => $revision->getKey()]);
        }
    }

    protected function casts(): array
    {
        return [
            'status' => DocumentStatus::class,
            'external_attributes' => 'array',
        ];
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(DocumentType::class);
    }

    public function orgUnit(): BelongsTo
    {
        return $this->belongsTo(OrgUnit::class);
    }

    public function orgTeam(): BelongsTo
    {
        return $this->belongsTo(OrgTeam::class);
    }

    public function currentRevision(): BelongsTo
    {
        return $this->belongsTo(DocumentRevision::class, 'current_revision_id')
            ->whereIn('status', [RevisionStatus::Approved->value, RevisionStatus::Effective->value]);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(DocumentRevision::class);
    }
}
