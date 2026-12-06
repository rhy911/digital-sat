<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blog_posts', function (Blueprint $table) {
            $table->string('category', 60)->default('Test Strategy')->after('title');
            $table->index(['published_at', 'category'], 'idx_blog_posts_published_category');
        });

        Schema::table('forum_threads', function (Blueprint $table) {
            $table->foreignId('accepted_reply_id')
                ->nullable()
                ->after('category')
                ->constrained('forum_replies')
                ->nullOnDelete();
            $table->boolean('is_pinned')->default(false)->after('accepted_reply_id');
            $table->boolean('is_locked')->default(false)->after('is_pinned');
            $table->timestamp('last_activity_at')->nullable()->after('is_locked');
            $table->index(['is_pinned', 'last_activity_at'], 'idx_forum_threads_pinned_activity');
        });

        DB::statement(
            'UPDATE forum_threads SET last_activity_at = COALESCE((SELECT MAX(r.created_at) FROM forum_replies r WHERE r.thread_id = forum_threads.id), forum_threads.created_at)'
        );
    }

    public function down(): void
    {
        Schema::table('forum_threads', function (Blueprint $table) {
            $table->dropForeign(['accepted_reply_id']);
            $table->dropIndex('idx_forum_threads_pinned_activity');
            $table->dropColumn(['accepted_reply_id', 'is_pinned', 'is_locked', 'last_activity_at']);
        });

        Schema::table('blog_posts', function (Blueprint $table) {
            $table->dropIndex('idx_blog_posts_published_category');
            $table->dropColumn('category');
        });
    }
};
