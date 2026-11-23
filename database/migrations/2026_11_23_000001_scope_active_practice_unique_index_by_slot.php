<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        if (! Schema::hasColumn('user_tests', 'active_practice_attempt') || Schema::hasColumn('user_tests', 'active_practice_slot')) {
            return;
        }

        DB::statement("
            ALTER TABLE `user_tests`
            ADD COLUMN `active_practice_slot` varchar(50) GENERATED ALWAYS AS (
                CASE
                    WHEN (`status` = 'in_progress' AND `assignment_id` IS NULL)
                    THEN (CASE WHEN `attempt_type` = 'section' THEN COALESCE(`section_type`, 'section') ELSE 'full' END)
                    ELSE NULL
                END
            ) VIRTUAL AFTER `active_practice_attempt`,
            DROP INDEX `uq_user_test_active_practice`,
            ADD UNIQUE INDEX `uq_user_test_active_practice` (`test_id`, `active_practice_attempt`, `active_practice_slot`)
        ");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! Schema::hasColumn('user_tests', 'active_practice_slot')) {
            return;
        }

        DB::statement('
            ALTER TABLE `user_tests`
            DROP INDEX `uq_user_test_active_practice`,
            ADD UNIQUE INDEX `uq_user_test_active_practice` (`test_id`, `active_practice_attempt`),
            DROP COLUMN `active_practice_slot`
        ');
    }
};
