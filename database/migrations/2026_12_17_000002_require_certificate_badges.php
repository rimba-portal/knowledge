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
        if (! Schema::hasTable('assessment_maker_badges')) {
            throw new RuntimeException('Migrate rimba/assessment-maker badge catalogue before Knowledge certificate requirements.');
        }
        $unmapped = DB::table('kn_certification_requirements as r')
            ->leftJoin('assessment_maker_badges as b', 'b.code', '=', 'r.assessment_code')
            ->where('r.type', 'assessment_badge')->whereNull('b.id')->value('r.id');
        if ($unmapped !== null) {
            throw new RuntimeException('Reconcile legacy certificate requirement '.$unmapped.' before migrating.');
        }
        Schema::table('kn_certification_requirements', function (Blueprint $table): void {
            $table->foreignId('badge_id')->nullable()->constrained('assessment_maker_badges')->restrictOnDelete();
        });
        DB::table('kn_certification_requirements')->where('type', 'assessment_badge')->orderBy('id')->chunk(500, function ($requirements): void {
            foreach ($requirements as $requirement) {
                $badgeId = DB::table('assessment_maker_badges')->where('code', $requirement->assessment_code)->value('id');
                if ($badgeId === null) {
                    throw new RuntimeException('Unmapped certificate badge requirement '.$requirement->id.' ('.$requirement->assessment_code.').');
                }
                DB::table('kn_certification_requirements')->where('id', $requirement->id)->update(['badge_id' => $badgeId]);
            }
        });
        // Historical assessment_code is kept intact for audit/reconciliation; new business logic uses badge_id.
    }

    public function down(): void
    {
        throw new RuntimeException('Certificate requirement backfill is evidence-preserving and not automatically reversible.');
    }
};
