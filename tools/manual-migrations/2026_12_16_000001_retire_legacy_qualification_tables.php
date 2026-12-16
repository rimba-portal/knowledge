<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        // Set only after archived evidence has been migrated and backed up.
        if (! config('bites.knowledge.retire_legacy_qualification_tables', false)) {
            throw new RuntimeException('Legacy retirement requires explicit opt-in after archival and verification.');
        }

        $tables = [
            'kn_qualification_answers', 'kn_qualification_attempts',
            'kn_qualification_test_materials', 'kn_qualification_tests', 'kn_question_banks',
        ];
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Cannot retire populated {$table}. Archive and migrate legacy evidence first.");
            }
        }
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore retired qualification tables from verified backups; automatic rollback is unsafe.');
    }
};
