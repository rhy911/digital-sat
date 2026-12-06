<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Some older local imports used MyISAM. Article/media transactions and
        // foreign keys require InnoDB; never rebuild or clear the article data.
        $connection = DB::connection();
        $tableName = $connection->getTablePrefix().'blog_posts';
        $metadata = DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$connection->getDatabaseName(), $tableName]);
        if ($metadata && strcasecmp($metadata->engine, 'InnoDB') !== 0) {
            DB::statement('ALTER TABLE '.$connection->getQueryGrammar()->wrapTable('blog_posts').' ENGINE=InnoDB');
        }
        // MySQL DDL is not transactional. Preserve completed steps when retrying
        // after a foreign-key or storage error.
        Schema::table('blog_posts', function (Blueprint $table): void {
            $table->longText('body')->change();
            if (! Schema::hasColumn('blog_posts', 'body_format')) {
                $table->string('body_format', 10)->default('markdown');
            }
            if (! Schema::hasColumn('blog_posts', 'body_text')) {
                $table->longText('body_text')->nullable();
            }
            if (! Schema::hasColumn('blog_posts', 'thumbnail_alt')) {
                $table->string('thumbnail_alt', 500)->nullable();
            }
        });

        if (! Schema::hasTable('blog_media')) {
            Schema::create('blog_media', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('blog_post_id')->nullable();
                $table->foreignId('user_id')->nullable();
                $table->uuid('upload_batch');
                $table->string('path');
                $table->string('mime_type', 40);
                $table->unsignedInteger('size');
                $table->unsignedInteger('width');
                $table->unsignedInteger('height');
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
                $table->index(['blog_post_id', 'expires_at']);
            });
        }

        $foreignKeys = array_column(Schema::getForeignKeys('blog_media'), 'columns');
        Schema::table('blog_media', function (Blueprint $table) use ($foreignKeys): void {
            if (! in_array(['blog_post_id'], $foreignKeys, true)) {
                $table->foreign('blog_post_id')->references('id')->on('blog_posts')->nullOnDelete();
            }
            if (! in_array(['user_id'], $foreignKeys, true)) {
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            }
        });

        $postForeignKeys = array_column(Schema::getForeignKeys('blog_posts'), 'columns');
        Schema::table('blog_posts', function (Blueprint $table): void {
            if (! Schema::hasColumn('blog_posts', 'thumbnail_media_id')) {
                $table->foreignId('thumbnail_media_id')->nullable();
            }
        });
        Schema::table('blog_posts', function (Blueprint $table) use ($postForeignKeys): void {
            if (! in_array(['thumbnail_media_id'], $postForeignKeys, true)) {
                $table->foreign('thumbnail_media_id')->references('id')->on('blog_media')->nullOnDelete();
            }
            if (! in_array(['teacher_id'], $postForeignKeys, true)) {
                $table->foreign('teacher_id')->references('id')->on('users')->cascadeOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('blog_posts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('thumbnail_media_id');
        });
        Schema::dropIfExists('blog_media');
        Schema::table('blog_posts', function (Blueprint $table): void {
            $table->dropColumn(['body_format', 'body_text', 'thumbnail_alt']);
        });
    }
};
