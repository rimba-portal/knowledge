<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kn_staff_certifications', function (Blueprint $table): void {
            $table->json('authorization_policy_snapshot')->nullable();
        });

        Schema::create('kn_work_authorizations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->foreignUuid('staff_certification_id')->constrained('kn_staff_certifications')->restrictOnDelete();
            $table->string('scope_type');
            $table->uuid('scope_uuid');
            $table->string('status')->index();
            $table->timestamp('effective_at');
            $table->timestamp('expires_at')->nullable()->index();
            $table->foreignId('authorized_by')->constrained('staff')->restrictOnDelete();
            $table->text('reason');
            $table->json('authorization_snapshot');
            $table->timestamps();
            $table->index(['staff_id', 'scope_type', 'scope_uuid'], 'kn_auth_staff_scope_idx');
        });

        Schema::create('kn_certification_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('staff_certification_id')->constrained('kn_staff_certifications')->restrictOnDelete();
            $table->string('event_type');
            $table->foreignId('actor_id')->nullable()->constrained('staff')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->string('reason_code')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['staff_certification_id', 'occurred_at'], 'kn_cert_event_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kn_certification_events');
        Schema::dropIfExists('kn_work_authorizations');
        Schema::table('kn_staff_certifications', fn (Blueprint $table) => $table->dropColumn('authorization_policy_snapshot'));
    }
};
