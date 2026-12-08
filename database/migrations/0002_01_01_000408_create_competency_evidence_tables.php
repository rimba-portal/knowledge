<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kn_competency_evidences', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('competency_evidence_definition_id')->constrained('kn_competency_evidence_definitions', indexName: 'kn_evidence_definition_fk')->restrictOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->foreignUuid('certification_scheme_id')->nullable()->constrained('kn_certification_schemes')->restrictOnDelete();
            $table->foreignUuid('course_assignment_id')->nullable()->constrained('kn_course_assignments')->restrictOnDelete();
            $table->string('scope_type')->nullable();
            $table->uuid('scope_uuid')->nullable();
            $table->string('status')->default('draft')->index();
            $table->string('result')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->foreignId('verified_by')->nullable()->constrained('staff')->restrictOnDelete();
            $table->json('data')->nullable();
            $table->json('evidence_snapshot')->nullable();
            $table->text('void_reason')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('staff')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
            $table->index(['competency_evidence_definition_id', 'staff_id'], 'kn_evidence_definition_staff_idx');
            $table->index(['scope_type', 'scope_uuid']);
        });

        Schema::create('kn_competency_evidence_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('competency_evidence_id')->constrained('kn_competency_evidences')->restrictOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('item_key');
            $table->string('result');
            $table->timestamp('observed_at')->nullable();
            $table->foreignId('observer_id')->nullable()->constrained('staff')->restrictOnDelete();
            $table->json('data')->nullable();
            $table->timestamps();
            $table->unique(['competency_evidence_id', 'sequence'], 'kn_evidence_item_seq_unique');
        });

        Schema::create('kn_competency_evidence_approvals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('competency_evidence_id')->constrained('kn_competency_evidences')->restrictOnDelete();
            $table->string('role_key');
            $table->foreignId('approver_id')->constrained('staff')->restrictOnDelete();
            $table->string('decision');
            $table->timestamp('decided_at');
            $table->text('comments')->nullable();
            $table->timestamps();
            $table->unique(['competency_evidence_id', 'role_key'], 'kn_evidence_approval_role_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kn_competency_evidence_approvals');
        Schema::dropIfExists('kn_competency_evidence_items');
        Schema::dropIfExists('kn_competency_evidences');
    }
};
