<?php

declare(strict_types=1);

namespace Rimba\Knowledge\Actions;

use Illuminate\Support\Facades\DB;
use Rimba\Knowledge\Enums\DocumentStatus;
use Rimba\Knowledge\Enums\RevisionStatus;
use Rimba\Knowledge\Models\Document;
use Rimba\Knowledge\Models\DocumentRevision;
use RuntimeException;

final class ApplyDocumentRevisionDecision
{
    public function approve(DocumentRevision $revision, ?int $staffId = null): DocumentRevision
    {
        return DB::transaction(function () use ($revision, $staffId): DocumentRevision {
            // Lock the document before the revision: decisions on different revisions serialize.
            $document = Document::query()->whereKey($revision->document_id)->lockForUpdate()->firstOrFail();
            $current = DocumentRevision::query()->whereKey($revision->getKey())->lockForUpdate()->firstOrFail();
            $this->ensurePending($current);
            if ((string) $current->document_id !== (string) $document->getKey()) {
                throw new RuntimeException('Revision does not belong to its document.');
            }

            // A prior published ('effective') revision is also superseded immediately.
            DocumentRevision::query()->where('document_id', $document->getKey())
                ->where('id', '!=', $current->getKey())
                ->whereIn('status', [RevisionStatus::Approved->value, RevisionStatus::Effective->value])
                ->update(['status' => RevisionStatus::Superseded->value]);
            $current->forceFill([
                'status' => RevisionStatus::Approved,
                'approved_at' => now(),
                'approved_by' => $staffId,
            ])->save();
            $document->forceFill([
                'current_revision_id' => $current->getKey(),
                'status' => DocumentStatus::Active,
            ])->save();

            return $current->refresh();
        });
    }

    public function reject(DocumentRevision $revision, ?int $staffId = null): DocumentRevision
    {
        return DB::transaction(function () use ($revision, $staffId): DocumentRevision {
            Document::query()->whereKey($revision->document_id)->lockForUpdate()->firstOrFail();
            $current = DocumentRevision::query()->whereKey($revision->getKey())->lockForUpdate()->firstOrFail();
            $this->ensurePending($current);
            $current->forceFill(['status' => RevisionStatus::Rejected, 'approved_at' => null, 'approved_by' => $staffId])->save();

            return $current->refresh();
        });
    }

    private function ensurePending(DocumentRevision $revision): void
    {
        if ($revision->status !== RevisionStatus::PendingApproval) {
            throw new RuntimeException('Only a pending document revision can receive an approval decision.');
        }
    }
}
