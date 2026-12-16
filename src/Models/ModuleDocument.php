<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Rimba\Knowledge\Support\SeedReferences;

#[Table(name: 'kn_module_documents')]
#[Fillable([
    'learning_module_id',
    'document_id',
    'sequence',
    'is_required',
    'completion_rule',
])]
class ModuleDocument extends Model
{
    use HasUuids;

    protected static function booted(): void
    {
        static::saving(function (self $material): void {
            if (! is_string($material->document_id) || $material->document_id === '') {
                throw new \RuntimeException('A module material must reference a document.');
            }
        });
    }

    public static function seedMappings(): array
    {
        return [
            'document_ref' => SeedReferences::document(...),
            // Backwards-compatible seed input, now resolved to the document identity.
            'document_revision_ref' => SeedReferences::documentRevision(...),
        ];
    }

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'is_required' => 'boolean',
        ];
    }

    public function learningModule(): BelongsTo
    {
        return $this->belongsTo(LearningModule::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function originalRevisionReference(): HasOne
    {
        return $this->hasOne(ModuleDocumentRevisionHistory::class, 'module_document_id');
    }

    public function currentRevision(): ?DocumentRevision
    {
        return $this->document?->currentRevision;
    }
}
