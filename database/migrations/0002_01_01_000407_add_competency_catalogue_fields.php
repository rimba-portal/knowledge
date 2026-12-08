<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kn_competency_evidence_definitions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('evidence_type');
            $table->foreignId('org_unit_id')->constrained('org_units')->restrictOnDelete();
            $table->string('scope_type')->nullable();
            $table->uuid('scope_uuid')->nullable();
            $table->string('status')->index();
            $table->json('configuration')->nullable();
            $table->timestamps();
            $table->index(['scope_type', 'scope_uuid']);
        });

        Schema::table('kn_qualification_tests', function (Blueprint $table): void {
            $table->decimal('minimum_score_for_retry', 5, 2)->nullable();
        });

        Schema::table('kn_certification_schemes', function (Blueprint $table): void {
            $table->string('personnel_category')->nullable();
            $table->unsignedTinyInteger('competency_level')->nullable();
            $table->unsignedInteger('validity_value')->nullable();
            $table->string('validity_unit')->nullable();
            $table->boolean('work_authorization_required')->default(false);
        });

        Schema::table('kn_certification_requirements', function (Blueprint $table): void {
            $table->string('code')->nullable();
            $table->unique(['certification_scheme_id', 'code'], 'kn_cert_requirement_code_unique');
        });

        Schema::table('kn_staff_certifications', function (Blueprint $table): void {
            $table->unsignedTinyInteger('competency_level')->nullable();
            $table->unsignedInteger('validity_value')->nullable();
            $table->string('validity_unit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kn_staff_certifications', function (Blueprint $table): void {
            $table->dropColumn(['competency_level', 'validity_value', 'validity_unit']);
        });
        Schema::table('kn_certification_requirements', function (Blueprint $table): void {
            $table->dropUnique('kn_cert_requirement_code_unique');
            $table->dropColumn('code');
        });
        Schema::table('kn_certification_schemes', function (Blueprint $table): void {
            $table->dropColumn(['personnel_category', 'competency_level', 'validity_value', 'validity_unit', 'work_authorization_required']);
        });
        Schema::table('kn_qualification_tests', fn (Blueprint $table) => $table->dropColumn('minimum_score_for_retry'));
        Schema::dropIfExists('kn_competency_evidence_definitions');
    }
};
