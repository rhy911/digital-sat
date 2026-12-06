<?php

namespace Tests\Feature;

use App\Models\BlogMedia;
use App\Models\BlogPost;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BlogMediaFeatureTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->teacher = User::factory()->teacher()->create();
        $this->actingAs($this->teacher);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function article(?BlogPost $post = null, array $overrides = []): array
    {
        return array_replace([
            'title' => 'HTML strategy', 'category' => 'Math', 'body' => '<p>Keep a steady pace.</p>',
            'body_format' => 'html', 'status' => 'draft', 'upload_token' => BlogMedia::uploadToken($this->teacher, $post),
        ], $overrides);
    }

    private function image(string $token): BlogMedia
    {
        $response = $this->postJson(route('blog.media.store'), ['upload_token' => $token, 'image' => UploadedFile::fake()->image('graph.png', 80, 40)])
            ->assertCreated()->assertJsonStructure(['id', 'url', 'width', 'height']);

        return BlogMedia::where('ulid', $response->json('id'))->firstOrFail();
    }

    private function figure(BlogMedia $media): string
    {
        return '<figure data-blog-image="'.$media->ulid.'"><img src="https://evil.test/a" alt="A graph"><figcaption>Graph caption</figcaption></figure>';
    }

    public function test_private_upload_is_staged_and_only_owner_or_admin_can_read_it(): void
    {
        $media = $this->image(BlogMedia::uploadToken($this->teacher));
        $this->assertNull($media->blog_post_id);
        $this->assertTrue($media->expires_at?->isFuture());
        Storage::disk('local')->assertExists($media->path);
        Storage::disk('public')->assertMissing($media->path);
        $this->get($media->url())->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $this->get($media->url())->headers->get('Cache-Control'));
        $this->actingAs(User::factory()->student()->create())->get($media->url())->assertForbidden();
        $this->actingAs(User::factory()->teacher()->create())->get($media->url())->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get($media->url())->assertOk();
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->get($media->url())->assertRedirect(route('signin'));
    }

    public function test_html_save_attaches_images_and_permission_changes_follow_publication(): void
    {
        $data = $this->article();
        $media = $this->image($data['upload_token']);
        $data['body'] = '<h2>Graphs</h2>'.$this->figure($media).'<p>Read the axes.</p>';
        $data['thumbnail_media_id'] = $media->ulid;
        $data['thumbnail_alt'] = 'Axes on a graph';
        $this->postJson(route('blog.store'), $data)->assertOk()->assertJsonStructure(['redirect']);
        $post = BlogPost::firstOrFail();
        $this->assertSame('html', $post->body_format);
        $this->assertSame('Graphs Graph caption Read the axes.', $post->body_text);
        $this->assertSame($media->id, $post->thumbnail_media_id);
        $this->assertSame($post->id, $media->refresh()->blog_post_id);
        $this->assertNull($media->refresh()->expires_at);
        $this->assertStringNotContainsString('evil.test', $post->body);
        $this->assertStringContainsString($media->url(), $post->body);

        $student = User::factory()->student()->create();
        $this->actingAs($student)->get($media->url())->assertForbidden();
        $this->actingAs($this->teacher)->patch(route('blog.publish', $post))->assertRedirect();
        $this->actingAs($student)->get($media->url())->assertOk();
        $this->get(route('blog.show', $post))->assertOk()->assertSee('blog-cover')->assertSee('Graph caption');
        $this->actingAs($this->teacher)->putJson(route('blog.update', $post), $this->article($post, ['body' => $post->body, 'thumbnail_media_id' => $media->ulid]))->assertOk();
        $this->actingAs($student)->get($media->url())->assertForbidden();
    }

    public function test_upload_rejects_invalid_types_size_token_and_unauthorized_users(): void
    {
        $token = BlogMedia::uploadToken($this->teacher);
        foreach ([UploadedFile::fake()->create('image.svg', 1, 'image/svg+xml'), UploadedFile::fake()->image('image.gif'), UploadedFile::fake()->image('large.png')->size(5121), UploadedFile::fake()->createWithContent('fake.png', '<script>bad</script>')] as $file) {
            $this->postJson(route('blog.media.store'), ['upload_token' => $token, 'image' => $file])->assertUnprocessable()->assertJsonValidationErrors('image');
        }
        $this->postJson(route('blog.media.store'), ['upload_token' => 'invalid', 'image' => UploadedFile::fake()->image('graph.png')])->assertUnprocessable()->assertJsonValidationErrors('upload_token');
        $this->travel(25)->hours();
        $this->postJson(route('blog.media.store'), ['upload_token' => $token, 'image' => UploadedFile::fake()->image('graph.png')])->assertUnprocessable()->assertJsonValidationErrors('upload_token');
        $this->travelBack();
        foreach ([User::factory()->student()->create(), User::factory()->teacher(approved: false)->create()] as $user) {
            $this->actingAs($user)->postJson(route('blog.media.store'), ['upload_token' => BlogMedia::uploadToken($user), 'image' => UploadedFile::fake()->image('graph.png')])->assertForbidden();
        }
        $this->assertDatabaseCount('blog_media', 0);
    }

    public function test_jpeg_and_webp_are_detected_from_real_file_content(): void
    {
        foreach (['jpg', 'webp'] as $extension) {
            $this->imageForExtension($extension);
        }
    }

    private function imageForExtension(string $extension): void
    {
        $image = imagecreatetruecolor(4, 4);
        $this->assertNotFalse($image);
        ob_start();
        $extension === 'webp' ? imagewebp($image) : imagejpeg($image);
        $bytes = ob_get_clean();
        imagedestroy($image);
        $this->assertIsString($bytes);
        $this->postJson(route('blog.media.store'), ['upload_token' => BlogMedia::uploadToken($this->teacher), 'image' => UploadedFile::fake()->createWithContent('graph.'.$extension, $bytes)])->assertCreated();
    }

    public function test_wrong_batch_expired_upload_and_cross_article_images_are_rejected_without_mutation(): void
    {
        $data = $this->article();
        $media = $this->image($data['upload_token']);
        $wrongBatch = $this->article(null, ['body' => $this->figure($media)]);
        $this->postJson(route('blog.store'), $wrongBatch)->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertDatabaseCount('blog_posts', 0);
        $this->postJson(route('blog.store'), array_replace($data, ['body' => $this->figure($media)]))->assertOk();
        $this->postJson(route('blog.store'), $wrongBatch)->assertUnprocessable()->assertJsonValidationErrors('body');
        $post = BlogPost::firstOrFail();
        $this->putJson(route('blog.update', $post), $data)->assertUnprocessable()->assertJsonValidationErrors('upload_token');
        $pending = $this->image($data['upload_token']);
        $pending->update(['expires_at' => now()->subMinute()]);
        $this->postJson(route('blog.store'), array_replace($data, ['body' => $this->figure($pending)]))->assertUnprocessable();
        Storage::disk('local')->assertExists($media->path);
        $this->assertSame($post->id, $media->refresh()->blog_post_id);
    }

    public function test_shared_thumbnail_is_retained_until_no_longer_used_and_prune_rechecks_eligibility(): void
    {
        $data = $this->article();
        $media = $this->image($data['upload_token']);
        $this->postJson(route('blog.store'), array_replace($data, ['body' => $this->figure($media), 'thumbnail_media_id' => $media->ulid]))->assertOk();
        $post = BlogPost::firstOrFail();
        $this->putJson(route('blog.update', $post), $this->article($post, ['thumbnail_media_id' => $media->ulid]))->assertOk();
        $this->artisan('blog-media:prune')->assertSuccessful();
        Storage::disk('local')->assertExists($media->path);
        $this->assertSame($post->id, $media->refresh()->blog_post_id);
        $this->putJson(route('blog.update', $post), $this->article($post))->assertOk();
        $this->get($media->url())->assertNotFound();
        Storage::disk('local')->assertMissing($media->path);
        $this->assertDatabaseMissing('blog_media', ['id' => $media->id]);
    }

    public function test_validation_failure_keeps_existing_and_pending_files_and_article(): void
    {
        $data = $this->article();
        $media = $this->image($data['upload_token']);
        $this->postJson(route('blog.store'), array_replace($data, ['body' => $this->figure($media)]))->assertOk();
        $post = BlogPost::firstOrFail();
        $update = $this->article($post, ['body' => '<p><br></p>']);
        $pending = $this->image($update['upload_token']);
        $this->putJson(route('blog.update', $post), $update)->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->assertStringContainsString($media->ulid, $post->refresh()->body ?? '');
        foreach ([$media, $pending] as $image) {
            Storage::disk('local')->assertExists($image->path);
        }
        $this->artisan('blog-media:prune')->expectsOutput('Deleted: 0; failed: 0.')->assertSuccessful();
    }

    public function test_preview_checks_media_and_sanitizes_without_creating_or_editing_posts(): void
    {
        $data = $this->article();
        $media = $this->image($data['upload_token']);
        $body = '<script>alert(1)</script><h1>Heading</h1>'.$this->figure($media).'<p><a href="javascript:alert(1)">bad</a></p>';
        $preview = $this->postJson(route('blog.preview'), array_replace($data, ['body' => $body, 'thumbnail_media_id' => $media->ulid]))->assertOk();
        $this->assertStringContainsString('<h2>Heading</h2>', $preview->json('html'));
        $this->assertStringNotContainsString('script', $preview->json('html'));
        $this->assertStringNotContainsString('javascript:', $preview->json('html'));
        $this->assertSame($media->url(), $preview->json('thumbnail_url'));
        $this->assertDatabaseCount('blog_posts', 0);
        $this->assertNull($media->refresh()->blog_post_id);
        $this->postJson(route('blog.preview'), $this->article(null, ['body' => $body]))->assertUnprocessable();
    }

    public function test_legacy_editor_conversion_is_read_only_until_a_successful_html_save(): void
    {
        $original = "## First steps\n\n- **Read** the axes\n- Solve \$x^2=4\$\n\n\\[\\frac{1}{2}\\]";
        $post = BlogPost::create(['teacher_id' => $this->teacher->id, 'title' => 'Legacy article', 'category' => 'Math', 'body' => $original]);
        $this->get(route('blog.edit', $post))->assertOk()->assertSee('data-blog-editor');
        $this->assertSame($original, $post->refresh()->body);
        $this->assertSame('markdown', $post->refresh()->body_format);
        $html = $post->editorHtml();
        $this->assertStringContainsString('<strong>Read</strong>', $html);
        $this->assertStringContainsString('data-blog-math="inline"', $html);
        $this->assertStringContainsString('data-blog-math="block"', $html);
        $this->putJson(route('blog.update', $post), $this->article($post, ['body' => $html]))->assertOk();
        $this->assertSame('html', $post->refresh()->body_format);
        $this->assertStringContainsString('\\frac{1}{2}', $post->refresh()->body ?? '');
    }

    public function test_deletion_and_foreign_key_cascade_make_images_unreadable_and_reclaimable(): void
    {
        foreach ([false, true] as $cascade) {
            $data = $this->article();
            $media = $this->image($data['upload_token']);
            $this->postJson(route('blog.store'), array_replace($data, ['body' => $this->figure($media)]))->assertOk();
            $post = BlogPost::latest('id')->firstOrFail();
            if ($cascade) {
                $this->teacher->forceDelete();
                $this->actingAs(User::factory()->admin()->create());
            } else {
                $this->delete(route('blog.destroy', $post))->assertRedirect();
            }
            $this->get($media->url())->assertNotFound();
            $this->artisan('blog-media:prune')->assertSuccessful();
            Storage::disk('local')->assertMissing($media->path);
        }
    }

    public function test_expired_abandoned_upload_is_pruned_but_live_upload_is_retained(): void
    {
        $expired = $this->image(BlogMedia::uploadToken($this->teacher));
        $expired->update(['expires_at' => now()->subMinute()]);
        $live = $this->image(BlogMedia::uploadToken($this->teacher));
        $this->artisan('blog-media:prune --dry-run')->expectsOutput('Eligible: 1; failed: 0.')->assertSuccessful();
        Storage::disk('local')->assertExists($expired->path);
        $this->artisan('blog-media:prune')->expectsOutput('Deleted: 1; failed: 0.')->assertSuccessful();
        Storage::disk('local')->assertMissing($expired->path);
        Storage::disk('local')->assertExists($live->path);
    }

    public function test_failed_upload_does_not_create_media_and_can_be_retried(): void
    {
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->andReturn(false);
        $disk->shouldReceive('delete')->andReturn(true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->postJson(route('blog.media.store'), ['upload_token' => BlogMedia::uploadToken($this->teacher), 'image' => UploadedFile::fake()->image('graph.png')])
            ->assertStatus(503)->assertJsonPath('message', 'The image could not be stored. Please retry.');
        $this->assertDatabaseCount('blog_media', 0);
    }

    public function test_cleanup_failure_retains_record_for_retry(): void
    {
        $media = $this->image(BlogMedia::uploadToken($this->teacher));
        $media->update(['expires_at' => now()->subMinute()]);
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('exists')->andReturn(true);
        $disk->shouldReceive('delete')->andReturn(false, true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->artisan('blog-media:prune')->expectsOutput('Deleted: 0; failed: 1.')->assertFailed();
        $this->assertDatabaseHas('blog_media', ['id' => $media->id]);
        $this->artisan('blog-media:prune')->expectsOutput('Deleted: 1; failed: 0.')->assertSuccessful();
        $this->assertDatabaseMissing('blog_media', ['id' => $media->id]);
    }

    public function test_partial_upload_cleanup_failure_keeps_an_unreadable_reclaimable_record(): void
    {
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->andReturn(false);
        $disk->shouldReceive('delete')->andReturn(false, true);
        $disk->shouldReceive('exists')->andReturn(true);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->postJson(route('blog.media.store'), ['upload_token' => BlogMedia::uploadToken($this->teacher), 'image' => UploadedFile::fake()->image('graph.png')])->assertStatus(503);
        $media = BlogMedia::firstOrFail();
        $this->get($media->url())->assertNotFound();
        $this->artisan('blog-media:prune')->expectsOutput('Deleted: 1; failed: 0.')->assertSuccessful();
        $this->assertDatabaseMissing('blog_media', ['id' => $media->id]);
    }

    public function test_image_upload_rate_limit_does_not_consume_article_save_or_preview_budgets(): void
    {
        $data = $this->article();
        for ($i = 0; $i < 20; $i++) {
            $this->postJson(route('blog.media.store'), ['upload_token' => $data['upload_token']])->assertUnprocessable();
        }
        $this->postJson(route('blog.media.store'), ['upload_token' => $data['upload_token']])->assertStatus(429);
        $this->postJson(route('blog.preview'), $data)->assertOk();
        $this->postJson(route('blog.store'), $data)->assertOk();
    }

    public function test_html_search_and_summary_ignore_markup_and_accept_math_or_video_only_content(): void
    {
        foreach (['<p><span data-blog-math="inline" data-latex="x^2"></span></p>', '<div data-blog-youtube="dQw4w9WgXcQ"></div>'] as $html) {
            $this->postJson(route('blog.store'), $this->article(null, ['body' => $html]))->assertOk();
        }
        $this->postJson(route('blog.store'), $this->article(null, ['title' => 'Searchable guide', 'body' => '<p>Unique<strong>needle</strong> phrase.</p>', 'status' => 'published']))->assertOk();
        $post = BlogPost::where('title', 'Searchable guide')->firstOrFail();
        $this->assertSame('Uniqueneedle phrase.', $post->summaryExcerpt());
        $this->get(route('blog.index', ['q' => 'Uniqueneedle']))->assertOk()->assertSee('Searchable guide');
        $this->get(route('blog.index', ['q' => '<strong>']))->assertOk()->assertDontSee('Searchable guide');
        $this->postJson(route('blog.store'), $this->article(null, ['body' => '<p>'.str_repeat('a', 30001).'</p>']))->assertUnprocessable();
        $this->postJson(route('blog.store'), $this->article(null, ['body' => str_repeat('a', 250001)]))->assertUnprocessable();
    }
}
