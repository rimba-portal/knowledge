<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        // A permanent audit snapshot preserves historic statuses and pointers.
        Schema::create('kn_document_revision_reconciliation_audit', function (Blueprint $table): void {
            $table->uuid('revision_id')->primary();
            $table->uuid('document_id');
            $table->uuid('previous_current_revision_id')->nullable();
            $table->string('previous_status');
            $table->timestamp('reconciled_at');
        });
        // Prevent ambiguous historical rows from being changed without an audit snapshot.
        $invalid = DB::table('kn_document_revisions as dr')
            ->leftJoin('kn_documents as d', 'dr.document_id', '=', 'd.id')
            ->whereNull('d.id')->exists();
        if ($invalid) {
            throw new RuntimeException('Orphan document revisions require manual repair before reconciliation.');
        }
        // Reconcile historical data without deleting any revisions or approval metadata.
        DB::table('kn_documents')->orderBy('id')->chunk(100, function ($documents): void {
            foreach ($documents as $document) {
                DB::transaction(function () use ($document): void {
                    $candidates = DB::table('kn_document_revisions')
                        ->where('document_id', $document->id)
                        ->whereIn('status', ['approved', 'effective'])
                        ->orderByDesc('approved_at')->orderByDesc('updated_at')->orderByDesc('id')->get();
                    if ($candidates->isEmpty()) {
                        // Do not invent an approval for documents with no approved revision.
                        DB::table('kn_documents')->where('id', $document->id)->update(['current_revision_id' => null]);

                        return;
                    }
                    $current = $candidates->firstWhere('id', $document->current_revision_id) ?? $candidates->first();
                    $older = $candidates->filter(fn ($candidate): bool => $candidate->id !== $current->id)
                        ->pluck('id')->all();
                    if ($older !== []) {
                        DB::table('kn_document_revision_reconciliation_audit')->insert(
                            $candidates->filter(fn ($candidate): bool => $candidate->id !== $current->id)
                                ->map(fn ($candidate): array => [
                                    'revision_id' => $candidate->id,
                                    'document_id' => $document->id,
                                    'previous_current_revision_id' => $document->current_revision_id,
                                    'previous_status' => $candidate->status,
                                    'reconciled_at' => now(),
                                ])->all()
                        );
                        DB::table('kn_document_revisions')->whereIn('id', $older)->update([
                            'status' => 'superseded', 'updated_at' => now(),
                        ]);
                    }
                    DB::table('kn_documents')->where('id', $document->id)->update([
                        'current_revision_id' => $current->id,
                        'status' => in_array($document->status, ['retired', 'archived'], true) ? $document->status : 'active',
                        'updated_at' => now(),
                    ]);
                });
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Revision reconciliation is audit-preserving and irreversible. Restore a verified database backup to reverse the lifecycle changes.');
    }
};
