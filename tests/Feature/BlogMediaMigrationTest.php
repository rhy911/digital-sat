<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BlogMediaMigrationTest extends TestCase
{
    public function test_partial_legacy_myisam_upgrade_is_resumable_and_preserves_article_content(): void
    {
        $connection = DB::connection();
        $this->assertSame('sat_app_testing', $connection->getDatabaseName());
        $originalPrefix = $connection->getTablePrefix();
        $connection->setTablePrefix('blog_fixture_'.strtolower(Str::random(6)).'_');
        $schema = $connection->getSchemaBuilder();
        try {
            $schema->create('users', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->id();
            });
            $schema->create('blog_posts', function (Blueprint $table): void {
                $table->engine = 'MyISAM';
                $table->id();
                $table->foreignId('teacher_id');
                $table->text('body');
                $table->string('body_format', 10)->default('markdown');
                $table->longText('body_text')->nullable();
                $table->string('thumbnail_alt', 500)->nullable();
            });
            // A MySQL CREATE can succeed before its first foreign key fails.
            $schema->create('blog_media', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->id();
                $table->foreignId('blog_post_id')->nullable();
                $table->foreignId('user_id')->nullable();
            });
            DB::table('users')->insert(['id' => 1]);
            $body = "## Preserve this article\n\nSolve \$x^2=4\$ without rewriting it.";
            DB::table('blog_posts')->insert(['id' => 1, 'teacher_id' => 1, 'body' => $body]);
            $migration = require database_path('migrations/2026_12_05_000001_add_blog_html_and_media.php');
            $migration->up();
            $migration->up();
            $this->assertSame($body, DB::table('blog_posts')->value('body'));
            $this->assertSame('markdown', DB::table('blog_posts')->value('body_format'));
            $metadata = DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$connection->getDatabaseName(), $connection->getTablePrefix().'blog_posts']);
            $this->assertNotNull($metadata);
            $this->assertSame('InnoDB', $metadata->engine);
            $this->assertCount(2, $schema->getForeignKeys('blog_media'));
            $this->assertCount(2, $schema->getForeignKeys('blog_posts'));
            DB::table('users')->delete();
            $this->assertSame(0, DB::table('blog_posts')->count());
        } finally {
            if ($schema->hasTable('blog_posts')) {
                foreach ($schema->getForeignKeys('blog_posts') as $key) {
                    $schema->table('blog_posts', fn (Blueprint $table) => $table->dropForeign($key['name']));
                }
            }
            $schema->dropIfExists('blog_media');
            $schema->dropIfExists('blog_posts');
            $schema->dropIfExists('users');
            $connection->setTablePrefix($originalPrefix);
        }
    }
}
