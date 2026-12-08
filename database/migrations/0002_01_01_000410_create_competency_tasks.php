<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kn_competency_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('staff_certification_id')->constrained('kn_staff_certifications')->restrictOnDelete();
            $table->foreignId('staff_id')->constrained('staff')->restrictOnDelete();
            $table->string('scope_type')->nullable();
            $table->uuid('scope_uuid')->nullable();
            $table->string('trigger');
            $table->string('action');
            $table->string('status')->default('open')->index();
            $table->foreignId('created_by')->constrained('staff')->restrictOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['staff_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kn_competency_tasks');
    }
};
