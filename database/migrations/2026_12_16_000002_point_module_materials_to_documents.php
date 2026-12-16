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
        // Preflight first. Every historical module material must map to exactly one document.
        $orphans = DB::table('kn_module_documents as md')
            ->leftJoin('kn_document_revisions as dr', 'md.document_revision_id', '=', 'dr.id')
            ->whereNull('dr.document_id')->exists();
        if ($orphans) {
            throw new RuntimeException('Module materials contain missing/orphaned revisions. Repair them before migrating.');
        }
        $duplicates = DB::table('kn_module_documents as md')
            ->join('kn_document_revisions as dr', 'md.document_revision_id', '=', 'dr.id')
            ->select('md.learning_module_id', 'dr.document_id')
            ->groupBy('md.learning_module_id', 'dr.document_id')->havingRaw('COUNT(*) > 1')->first() !== null;
        if ($duplicates) {
            throw new RuntimeException('Some modules reference multiple revisions of one document. Reconcile these records without deleting their evidence before migrating.');
        }

        // Preserve original revision references in a separate audit table for every existing row.
        Schema::create('kn_module_document_revision_history', function (Blueprint $table): void {
            $table->uuid('module_document_id')->primary();
            $table->uuid('document_revision_id');
            $table->uuid('document_id');
            $table->timestamp('migrated_at');
        });
        DB::table('kn_module_documents as md')
            ->join('kn_document_revisions as dr', 'md.document_revision_id', '=', 'dr.id')
            ->orderBy('md.id')->select('md.id', 'md.document_revision_id', 'dr.document_id')
            ->chunk(100, function ($rows): void {
                DB::table('kn_module_document_revision_history')->insert($rows->map(fn ($row): array => [
                    'module_document_id' => $row->id,
                    'document_revision_id' => $row->document_revision_id,
                    'document_id' => $row->document_id,
                    'migrated_at' => now(),
                ])->all());
            });

        Schema::table('kn_module_documents', function (Blueprint $table): void {
            $table->foreignUuid('document_id')->nullable();
        });
        // Cross-database backfill without an update-join or destructive table recreation.
        DB::table('kn_module_document_revision_history')->orderBy('module_document_id')->chunk(100, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('kn_module_documents')->where('id', $row->module_document_id)
                    ->update(['document_id' => $row->document_id]);
            }
        });
        if (DB::table('kn_module_documents')->whereNull('document_id')->exists()) {
            throw new RuntimeException('Module document backfill incomplete. Original revision column and audit history were retained.');
        }

        // The unique constraint is enforced at the stable document identity.
        Schema::table('kn_module_documents', function (Blueprint $table): void {
            $table->unique(['learning_module_id', 'document_id'], 'kn_module_documents_document_unique');
            $table->foreign('document_id', 'kn_module_documents_document_fk')
                ->references('id')->on('kn_documents')->cascadeOnDelete();
        });
        Schema::table('kn_module_documents', function (Blueprint $table): void {
            $table->dropUnique('kn_module_documents_unique');
            $table->dropForeign(['document_revision_id']);
        });
        Schema::table('kn_module_documents', function (Blueprint $table): void {
            $table->dropColumn('document_revision_id');
        });
        // Keep the new column nullable at the DDL level for safe cross-engine upgrades.
        // The backfill and FK/unique checks above ensure all current records resolve.
        // Application-level validation requires the document_id on every new link.
    }

    public function down(): void
    {
        // Rollback is only safe if all links predate migration. Never silently
        // invent an historical revision ID for a newly created document link.
        $unmapped = DB::table('kn_module_documents as md')
            ->leftJoin('kn_module_document_revision_history as history', 'md.id', '=', 'history.module_document_id')
            ->whereNull('history.module_document_id')->exists();
        if ($unmapped) {
            throw new RuntimeException('New document-level material links exist. Export or migrate them before rollback.');
        }
        $changed = DB::table('kn_module_documents as md')
            ->join('kn_module_document_revision_history as history', 'md.id', '=', 'history.module_document_id')
            ->whereColumn('md.document_id', '!=', 'history.document_id')->exists();
        if ($changed) {
            throw new RuntimeException('Document links have been changed since migration. Restore original mappings before rollback.');
        }
        $missingRevision = DB::table('kn_module_document_revision_history as history')
            ->join('kn_module_documents as md', 'history.module_document_id', '=', 'md.id')
            ->leftJoin('kn_document_revisions as dr', 'history.document_revision_id', '=', 'dr.id')
            ->whereNull('dr.id')->exists();
        if ($missingRevision) {
            throw new RuntimeException('Original revisions are missing. Rollback would lose historical references.');
        }
        Schema::table('kn_module_documents', function (Blueprint $table): void {
            $table->uuid('document_revision_id')->nullable();
        });
        DB::table('kn_module_document_revision_history')->orderBy('module_document_id')->chunk(100, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('kn_module_documents')->where('id', $row->module_document_id)
                    ->update(['document_revision_id' => $row->document_revision_id]);
            }
        });
        Schema::table('kn_module_documents', function (Blueprint $table): void {
            $table->dropForeign('kn_module_documents_document_fk');
            $table->dropUnique('kn_module_documents_document_unique');
        });
        Schema::table('kn_module_documents', function (Blueprint $table): void {
            $table->dropColumn('document_id');
        });
        Schema::table('kn_module_documents', function (Blueprint $table): void {
            $table->unique(['learning_module_id', 'document_revision_id'], 'kn_module_documents_unique');
            $table->foreign('document_revision_id')->references('id')->on('kn_document_revisions')->cascadeOnDelete();
        });
        // Historical IDs have all been restored and verified. Leave DDL nullable
        // to avoid platform-specific alter-column dependencies during rollback.
        // Keep the historical mapping after rollback for audit and recovery.
    }
};
