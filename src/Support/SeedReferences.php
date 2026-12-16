<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Support;

use Rimba\Knowledge\Models\CompetencyEvidenceDefinition;
use Rimba\Knowledge\Models\Course;
use Rimba\Knowledge\Models\Document;
use Rimba\Knowledge\Models\DocumentRevision;
use Rimba\Knowledge\Models\LearningModule;
use RuntimeException;
use Throwable;

final class SeedReferences
{
    public static function document(mixed $value): array
    {
        $code = is_array($value) ? ($value['document_code'] ?? $value['code'] ?? null) : null;
        if (! is_string($code) || trim($code) === '') {
            throw new RuntimeException('document_ref requires a document_code string.');
        }
        try {
            return ['document_id' => Document::query()->where('code', $code)->sole()->getKey()];
        } catch (Throwable $throwable) {
            throw new RuntimeException('document_ref lookup failed or was ambiguous: '.json_encode($value), 0, $throwable);
        }
    }

    public static function documentRevision(mixed $value): array
    {
        // Historic JSON uses a revision reference. Validate that it existed, but
        // attach the module to the stable parent document instead of a revision.
        if (! is_array($value) || ! is_string($value['document_code'] ?? null) || ! is_string($value['revision_code'] ?? null)) {
            throw new RuntimeException('document_revision_ref requires document_code and revision_code strings.');
        }
        try {
            $revision = DocumentRevision::query()
                ->whereHas('document', fn ($query) => $query->where('code', $value['document_code']))
                ->where('revision_code', $value['revision_code'])->sole();
        } catch (Throwable $throwable) {
            throw new RuntimeException('document_revision_ref lookup failed or was ambiguous: '.json_encode($value), 0, $throwable);
        }

        return ['document_id' => $revision->document_id];
    }

    public static function target(mixed $value): array
    {
        $types = [
            'course' => Course::class,
            'learning_module' => LearningModule::class,
            'evidence_definition' => CompetencyEvidenceDefinition::class,
        ];
        if (! is_array($value) || ! is_string($value['kind'] ?? null) || ! isset($types[$value['kind']]) || ! is_string($value['code'] ?? null)) {
            throw new RuntimeException('target_ref requires a supported kind and a code string.');
        }
        try {
            $target = $types[$value['kind']]::query()->where('code', $value['code'])->sole();
        } catch (Throwable $throwable) {
            throw new RuntimeException('target_ref lookup failed or was ambiguous: '.json_encode($value), 0, $throwable);
        }

        return ['target_uuid' => $target->getKey()];
    }
}
