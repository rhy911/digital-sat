<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('question_reports') || Schema::hasColumn('question_reports', 'open_dedupe')) {
            return;
        }

        Schema::table('question_reports', function (Blueprint $table): void {
            $table->unsignedTinyInteger('open_dedupe')
                ->nullable()
                ->virtualAs("CASE WHEN status = 'open' THEN 1 ELSE NULL END")
                ->after('status');
            $table->unique(['user_id', 'question_id', 'open_dedupe'], 'question_reports_one_open_per_user_question');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('question_reports') || ! Schema::hasColumn('question_reports', 'open_dedupe')) {
            return;
        }

        Schema::table('question_reports', function (Blueprint $table): void {
            $table->dropUnique('question_reports_one_open_per_user_question');
            $table->dropColumn('open_dedupe');
        });
    }
};
