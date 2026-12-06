<?php

namespace Tests\Feature;

use App\Models\BlogMedia;
use App\Models\BlogPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_blog_index_and_show_render_product_ui_main_landmark_and_active_rail_for_all_roles(): void
    {
        $teacher = User::factory()->teacher()->create(['name' => 'Ms. Rivera']);
        $student = User::factory()->student()->create();
        $admin = User::factory()->admin()->create();

        $post = BlogPost::create([
            'teacher_id' => $teacher->id,
            'title' => 'Quadratic Discriminant Shortcut',
            'category' => 'Math',
            'excerpt' => 'Spot one-solution quadratics fast.',
            'body' => "# Main Idea\n\nCheck \$b^2 - 4ac = 0\$ before expanding.",
            'published_at' => now()->subHour(),
        ]);

        foreach ([$student, $teacher, $admin] as $viewer) {
            $index = $this->actingAs($viewer)->get(route('blog.index'))->assertOk();
            $index->assertSee('product-ui')
                ->assertSee('<main class="shell-content">', false)
                ->assertSee('aria-current="page"', false)
                ->assertSee(route('blog.index'), false)
                ->assertSee(route('forum.index'), false)
                ->assertSee('Quadratic Discriminant Shortcut');

            $show = $this->actingAs($viewer)->get(route('blog.show', $post))->assertOk();
            $show->assertSee('product-ui')
                ->assertSee('<main class="shell-content">', false)
                ->assertSee('Quadratic Discriminant Shortcut')
                ->assertSee('Ms. Rivera')
                ->assertSee('<h2>Main Idea</h2>', false)
                ->assertSee('data-math-state="pending"', false);
        }
    }

    public function test_approved_teacher_can_create_draft_publish_edit_and_delete_own_post(): void
    {
        $teacher = User::factory()->teacher()->create();
        $otherTeacher = User::factory()->teacher()->create();
        $student = User::factory()->student()->create();

        $this->actingAs($student)->get(route('blog.create'))->assertForbidden();
        $this->actingAs($student)->post(route('blog.store'), [
            'title' => 'Unauthorized',
            'category' => 'Math',
            'body' => 'Nope',
            'status' => 'published',
        ])->assertForbidden();

        $pendingTeacher = User::factory()->teacher(approved: false)->create();
        $this->actingAs($pendingTeacher)->get(route('blog.create'))->assertForbidden();

        $this->actingAs($teacher)->get(route('blog.create'))->assertOk()->assertSee('Write an article');

        $store = $this->actingAs($teacher)->post(route('blog.store'), [
            'title' => 'Draft Strategy Guide',
            'category' => 'Test Strategy',
            'excerpt' => 'Draft summary',
            'body' => 'Keep your pacing steady.',
            'body_format' => 'html',
            'upload_token' => BlogMedia::uploadToken($teacher),
            'status' => 'draft',
        ]);

        $post = BlogPost::where('title', 'Draft Strategy Guide')->firstOrFail();
        $this->assertNull($post->published_at);
        $store->assertRedirect(route('blog.show', $post));

        // Draft is hidden from students and other teachers, and excluded from /home
        $this->actingAs($student)->get(route('blog.index'))->assertOk()->assertDontSee('Draft Strategy Guide');
        $this->actingAs($student)->get(route('blog.show', $post))->assertForbidden();
        $this->actingAs($otherTeacher)->get(route('blog.show', $post))->assertForbidden();
        $this->actingAs($student)->get(route('home'))->assertOk()->assertDontSee('Draft Strategy Guide');

        // Author sees draft on Drafts filter and can edit/publish
        $this->actingAs($teacher)
            ->get(route('blog.index', ['filter' => 'drafts']))
            ->assertOk()
            ->assertSee('Draft Strategy Guide');

        $this->actingAs($otherTeacher)->get(route('blog.edit', $post))->assertForbidden();

        $this->actingAs($teacher)->put(route('blog.update', $post), [
            'title' => 'Published Strategy Guide',
            'category' => 'Reading & Writing',
            'excerpt' => 'Updated summary',
            'body' => 'Updated pacing advice.',
            'body_format' => 'html',
            'upload_token' => BlogMedia::uploadToken($teacher, $post),
            'status' => 'published',
        ])->assertRedirect(route('blog.show', $post));

        $post->refresh();
        $this->assertNotNull($post->published_at);
        $this->assertSame('Reading & Writing', $post->category);

        $this->actingAs($student)->get(route('blog.show', $post))->assertOk()->assertSee('Published Strategy Guide');
        $this->actingAs($student)->get(route('home'))->assertOk()->assertSee('Published Strategy Guide');

        $this->actingAs($otherTeacher)->delete(route('blog.destroy', $post))->assertForbidden();
        $this->actingAs($teacher)->delete(route('blog.destroy', $post))->assertRedirect(route('blog.index'));
        $this->assertDatabaseMissing('blog_posts', ['id' => $post->id]);

        // Quick-publish endpoint transitions a draft directly to published
        $quickDraft = BlogPost::create([
            'teacher_id' => $teacher->id,
            'title' => 'Quick Publish Draft',
            'category' => 'Math',
            'body' => 'Ready to go live.',
            'published_at' => null,
        ]);
        $this->actingAs($otherTeacher)->patch(route('blog.publish', $quickDraft))->assertForbidden();
        $this->actingAs($teacher)->patch(route('blog.publish', $quickDraft))->assertRedirect(route('blog.show', $quickDraft));
        $this->assertNotNull($quickDraft->fresh()->published_at);
    }

    public function test_admin_can_manage_any_teachers_post_and_filter_search_work(): void
    {
        $teacher = User::factory()->teacher()->create();
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();

        $mathPost = BlogPost::create([
            'teacher_id' => $teacher->id,
            'title' => 'Desmos Regression Trick',
            'category' => 'Math',
            'body' => 'Use y1 ~ mx1 + b for linear models.',
            'published_at' => now()->subDays(2),
        ]);

        BlogPost::create([
            'teacher_id' => $teacher->id,
            'title' => 'Clause Transitions Guide',
            'category' => 'Reading & Writing',
            'body' => 'Check contrast vs cause.',
            'published_at' => now()->subDay(),
        ]);

        $this->actingAs($student)
            ->get(route('blog.index', ['category' => 'Math']))
            ->assertOk()
            ->assertSee('Desmos Regression Trick')
            ->assertDontSee('Clause Transitions Guide');

        $this->actingAs($student)
            ->get(route('blog.index', ['q' => 'Regression']))
            ->assertOk()
            ->assertSee('Desmos Regression Trick')
            ->assertDontSee('Clause Transitions Guide');

        $this->actingAs($admin)->put(route('blog.update', $mathPost), [
            'title' => 'Desmos Regression Pro Guide',
            'category' => 'Math',
            'excerpt' => 'Edited by admin',
            'body' => 'Updated body',
            'body_format' => 'html',
            'upload_token' => BlogMedia::uploadToken($admin, $mathPost),
            'status' => 'published',
        ])->assertRedirect(route('blog.show', $mathPost));

        $this->assertSame('Desmos Regression Pro Guide', $mathPost->fresh()->title);
    }

    public function test_soft_deleted_author_falls_back_gracefully_and_markdown_strips_unsafe_html(): void
    {
        $teacher = User::factory()->teacher()->create(['name' => 'Deleted Author']);
        $student = User::factory()->student()->create();

        $post = BlogPost::create([
            'teacher_id' => $teacher->id,
            'title' => 'Sanitized Guide',
            'category' => 'Study Habits',
            'body' => "<script>alert('xss')</script><div class=\"fixed inset-0\">spoof</div>\n\nSafe text [bad](javascript:alert(1)) [proto](//evil.test/track) [math](https://example.com/\$a\$)",
            'published_at' => now()->subMinute(),
        ]);

        $teacher->delete();

        $response = $this->actingAs($student)->get(route('blog.show', $post))->assertOk();
        $response->assertSee('DFET Instructor')
            ->assertDontSee("alert('xss')", false)
            ->assertDontSee('fixed inset-0', false)
            ->assertDontSee('javascript:alert', false)
            ->assertDontSee('//evil.test', false)
            ->assertSee('href="https://example.com/%24a%24"', false)
            ->assertDontSee('latex-pending', false)
            ->assertSee('rel="nofollow noopener noreferrer"', false)
            ->assertSee('Safe text');

        $this->actingAs($student)->get(route('home'))->assertOk()->assertSee('DFET Instructor');
    }
}
