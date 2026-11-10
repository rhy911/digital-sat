<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_test_merge_aliases')) {
            Schema::create('user_test_merge_aliases', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('source_user_test_id')->unique();
                $table->char('source_ulid', 26)->unique();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('destination_user_test_id')->constrained('user_tests')->cascadeOnDelete();
                $table->unsignedBigInteger('terminal_module_id')->index();
                $table->json('receipts');
                $table->foreignId('exam_session_id')->nullable()->constrained('exam_sessions')->nullOnDelete();
                $table->timestamp('guest_trial_expires_at')->nullable();
                $table->timestamp('guest_trial_absolute_expires_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_test_merge_aliases');
    }
};
