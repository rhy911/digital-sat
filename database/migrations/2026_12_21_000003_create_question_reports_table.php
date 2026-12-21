<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('question_reports')) {
            return;
        }

        Schema::create('question_reports', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_test_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('practice_drill_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 32);
            $table->string('note', 300)->nullable();
            $table->string('status', 20)->default('open');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'question_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_reports');
    }
};
