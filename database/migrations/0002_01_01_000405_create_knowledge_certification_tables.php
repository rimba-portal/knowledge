<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Rimba\Knowledge\Enums\CertificationStatus;
use Rimba\Knowledge\Enums\LearningStatus;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kn_certification_schemes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->foreignId('org_unit_id')->constrained('org_units')->restrictOnDelete();
            $table->foreignId('org_team_id')->nullable()->constrained('org_teams')->nullOnDelete();
            $table->string('scope_type', 100)->nullable();
            $table->uuid('scope_uuid')->nullable();
            $table->string('status')->default(LearningStatus::Draft->value)->index();
            $table->unsignedInteger('validity_days')->nullable();
            $table->unsignedInteger('recertification_lead_days')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['scope_type', 'scope_uuid']);
        });

        Schema::create('kn_certification_scheme_job_roles', function (Blueprint $table): void {
            $table->foreignUuid('certification_scheme_id')->constrained('kn_certification_schemes')->restrictOnDelete();
            $table->foreignId('job_role_id')->constrained('job_roles')->restrictOnDelete();
            $table->primary(['certification_scheme_id', 'job_role_id'], 'kn_cert_scheme_role_primary');
        });

        Schema::create('kn_certification_requirements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('certification_scheme_id')->constrained('kn_certification_schemes')->restrictOnDelete();
            $table->string('name');
            $table->string('type', 100);
            $table->uuid('target_uuid')->nullable();
            $table->unsignedInteger('sequence')->default(0);
            $table->boolean('is_required')->default(true);
            $table->json('configuration')->nullable();
            $table->timestamps();
            $table->index(['certification_scheme_id', 'sequence'], 'kn_cert_requirement_order');
        });

        Schema::create('kn_staff_certifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('certification_scheme_id')->constrained('kn_certification_schemes')->restrictOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->foreignId('job_role_id')->nullable()->constrained('job_roles')->restrictOnDelete();
            $table->string('scope_type', 100)->nullable();
            $table->uuid('scope_uuid')->nullable();
            $table->string('status')->default(CertificationStatus::Pending->value)->index();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->foreignId('certified_by')->nullable()->constrained('staff')->nullOnDelete();
            $table->json('requirements_snapshot')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['staff_id', 'certification_scheme_id'], 'kn_staff_cert_scheme_index');
            $table->index(['scope_type', 'scope_uuid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kn_staff_certifications');
        Schema::dropIfExists('kn_certification_requirements');
        Schema::dropIfExists('kn_certification_scheme_job_roles');
        Schema::dropIfExists('kn_certification_schemes');
    }
};
