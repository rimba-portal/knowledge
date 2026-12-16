<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Illuminate\Support\Facades\DB;
use Rimba\Knowledge\Enums\RevisionStatus;
use Rimba\Knowledge\Events\DocumentRevisionBecameEffective;
use Rimba\Knowledge\Models\Document;
use Rimba\Knowledge\Models\DocumentRevision;
use RuntimeException;

final class PublishDocumentRevision
{
    public function handle(DocumentRevision $revision, ?int $publisherId = null): DocumentRevision
    {
        $published = DB::transaction(function () use ($revision, $publisherId): DocumentRevision {
            $document = Document::query()->whereKey($revision->document_id)->lockForUpdate()->firstOrFail();
            $current = DocumentRevision::query()->whereKey($revision->getKey())->lockForUpdate()->firstOrFail();
            if ($current->status !== RevisionStatus::Approved || (string) $document->current_revision_id !== (string) $current->getKey()) {
                throw new RuntimeException('Only the current approved revision can become effective.');
            }
            $current->forceFill([
                'status' => RevisionStatus::Effective,
                'issued_at' => $current->issued_at ?? now(),
                'effective_at' => $current->effective_at ?? now(),
                'published_by' => $publisherId,
            ])->save();

            return $current->refresh();
        });
        DocumentRevisionBecameEffective::dispatch($published);

        return $published;
    }
}
