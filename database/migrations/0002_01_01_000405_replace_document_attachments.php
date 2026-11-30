<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kn_document_revisions', function (Blueprint $table): void {
            $table->string('source_type')->default('file');
            $table->string('file_path', 2048)->nullable();
            $table->string('url', 2048)->nullable();
        });

        Schema::dropIfExists('kn_document_links');
        Schema::dropIfExists('kn_document_files');
    }

    public function down(): void
    {
        Schema::create('kn_document_files', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('document_revision_id')->constrained('kn_document_revisions')->cascadeOnDelete();
            $table->string('disk')->default('local');
            $table->string('path', 2048);
            $table->string('name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('checksum_sha256', 64)->nullable()->index();
            $table->string('locale', 12)->nullable();
            $table->boolean('is_primary')->default(false)->index();
            $table->timestamps();
        });

        Schema::create('kn_document_links', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('document_id')->constrained('kn_documents')->cascadeOnDelete();
            $table->string('target_type');
            $table->uuid('target_uuid');
            $table->string('relationship')->default('related');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['document_id', 'target_type', 'target_uuid', 'relationship'], 'kn_document_links_unique');
        });

        Schema::table('kn_document_revisions', function (Blueprint $table): void {
            $table->dropColumn(['source_type', 'file_path', 'url']);
        });
    }
};
