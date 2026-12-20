<?php

namespace Tests\Feature;

use App\Models\ForumReply;
use App\Models\ForumThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ForumFeatureTest extends TestCase
{
    use RefreshDatabase;

    public function test_forum_renders_product_ui_search_sort_category_counts_and_pinned_order(): void
    {
        $student = User::factory()->student()->create();
        $teacher = User::factory()->teacher()->create();

        $olderPinned = ForumThread::create([
            'user_id' => $teacher->id,
            'title' => 'Pinned Study Rules',
            'category' => 'General',
            'body' => 'Post what you tried first.',
            'is_pinned' => true,
            'last_activity_at' => now()->subDays(3),
        ]);

        $unanswered = ForumThread::create([
            'user_id' => $student->id,
            'title' => 'Unanswered Quadratic Doubt',
            'category' => 'Math',
            'body' => 'Need help with $x^2 - 9 = 0$.',
            'last_activity_at' => now()->subDay(),
        ]);

        $solved = ForumThread::create([
            'user_id' => $student->id,
            'title' => 'Solved Transition Question',
            'category' => 'Reading & Writing',
            'body' => 'Contrast vs cause.',
            'last_activity_at' => now()->subHour(),
        ]);
        $reply = $solved->replies()->create([
            'user_id' => $teacher->id,
            'body' => 'Check the relationship between both sentences.',
        ]);
        $solved->update(['accepted_reply_id' => $reply->id]);

        $index = $this->actingAs($student)->get(route('forum.index'))->assertOk();
        $index->assertSee('product-ui')
            ->assertSee('<main class="shell-content">', false)
            ->assertSee('aria-current="page"', false)
            ->assertSeeInOrder(['Pinned Study Rules', 'Solved Transition Question', 'Unanswered Quadratic Doubt'])
            ->assertSee('Instructor replied')
            ->assertSee('Solved');

        $this->actingAs($student)
            ->get(route('forum.index', ['sort' => 'unanswered']))
            ->assertOk()
            ->assertSee('Unanswered Quadratic Doubt')
            ->assertDontSee('Solved Transition Question');

        $this->actingAs($student)
            ->get(route('forum.index', ['sort' => 'solved']))
            ->assertOk()
            ->assertSee('Solved Transition Question')
            ->assertDontSee('Unanswered Quadratic Doubt');

        $this->actingAs($student)
            ->get(route('forum.index', ['category' => 'Math', 'q' => 'Quadratic']))
            ->assertOk()
            ->assertSee('Unanswered Quadratic Doubt')
            ->assertDontSee('Pinned Study Rules');
    }

    public function test_validation_errors_use_named_bags_and_reopen_ask_modal(): void
    {
        $student = User::factory()->student()->create();

        $response = $this->actingAs($student)
            ->from(route('forum.index'))
            ->post(route('forum.store'), [
                'title' => '',
                'category' => 'Math',
                'body' => '',
            ]);

        $response->assertRedirect(route('forum.index'))
            ->assertSessionHasErrors(['title', 'body'], null, 'storeThread');

        $followed = $this->actingAs($student)->get(route('forum.index'))->assertOk();
        $followed->assertSee("open-modal', 'modal-ask-question'", false)
            ->assertSee('aria-invalid="true"', false);
    }

    public function test_author_edit_answered_thread_delete_protection_and_reply_crud(): void
    {
        $author = User::factory()->student()->create();
        $responder = User::factory()->student()->create();
        $teacher = User::factory()->teacher()->create();

        // Empty thread can be deleted by its student author
        $deletable = ForumThread::create([
            'user_id' => $author->id,
            'title' => 'Typo thread to remove',
            'category' => 'General',
            'body' => 'Oops',
        ]);
        $this->actingAs($author)->delete(route('forum.destroy', $deletable))->assertRedirect(route('forum.index'));
        $this->assertDatabaseMissing('forum_threads', ['id' => $deletable->id]);

        // Thread with a reply cannot be edited by non-authors or deleted by student author
        $thread = ForumThread::create([
            'user_id' => $author->id,
            'title' => 'Linear slope confusion',
            'category' => 'Math',
            'body' => 'Original body',
        ]);

        $this->actingAs($responder)->put(route('forum.update', $thread), [
            'title' => 'Hijack',
            'category' => 'Math',
            'body' => 'Hijack',
        ])->assertForbidden();

        $this->actingAs($author)->put(route('forum.update', $thread), [
            'title' => 'Linear slope fixed title',
            'category' => 'Math',
            'body' => 'Updated body with $m = 2$.',
        ])->assertRedirect(route('forum.show', $thread));
        $this->assertSame('Linear slope fixed title', $thread->fresh()->title);

        $this->actingAs($responder)->post(route('forum.replies.store', $thread), [
            'body' => 'Initial answer',
        ])->assertRedirect();

        $reply = ForumReply::where('thread_id', $thread->id)->firstOrFail();

        // Student author is now blocked from deleting the whole answered thread
        $this->actingAs($author)->delete(route('forum.destroy', $thread))->assertForbidden();
        $this->assertDatabaseHas('forum_threads', ['id' => $thread->id]);

        // Responder can edit and delete their own reply
        $this->actingAs($author)->put(route('forum.replies.update', [$thread, $reply]), [
            'body' => 'Cannot edit others reply',
        ])->assertForbidden();

        $this->actingAs($responder)->put(route('forum.replies.update', [$thread, $reply]), [
            'body' => 'Refined answer',
        ])->assertRedirect();
        $this->assertSame('Refined answer', $reply->fresh()->body);

        // Editing within 60 seconds still marks the thread as Edited, without leaking into #reply-body on failed edit
        $this->travel(2)->seconds();
        $this->actingAs($author)->put(route('forum.update', $thread), [
            'title' => 'Linear slope edited immediately',
            'category' => 'Math',
            'body' => 'Edited within seconds.',
        ])->assertRedirect(route('forum.show', $thread));
        $this->assertTrue($thread->fresh()->wasEdited());
        $this->actingAs($author)->get(route('forum.show', $thread))->assertOk()->assertSee('Edited');

        $this->actingAs($author)
            ->from(route('forum.show', $thread))
            ->put(route('forum.update', $thread), [
                'title' => '',
                'category' => 'Math',
                'body' => 'LEAKED_DRAFT_BODY_SENTINEL',
            ])->assertSessionHasErrors('title', null, 'updateThread');

        // Unscoped old('body') must not leak into the reply composer
        $threadPageHtml = $this->actingAs($author)->get(route('forum.show', $thread))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/id="reply-body"[^>]*>.*LEAKED_DRAFT_BODY_SENTINEL/s', $threadPageHtml);

        // Teacher cannot edit another user's text, but can delete any thread/reply
        $this->actingAs($teacher)->put(route('forum.update', $thread), [
            'title' => 'Teacher rewrite',
            'category' => 'Math',
            'body' => 'Nope',
        ])->assertForbidden();

        $this->actingAs($responder)->delete(route('forum.replies.destroy', [$thread, $reply]))->assertRedirect();
        $this->assertDatabaseMissing('forum_replies', ['id' => $reply->id]);

        $this->actingAs($teacher)->delete(route('forum.destroy', $thread))->assertRedirect(route('forum.index'));
        $this->assertDatabaseMissing('forum_threads', ['id' => $thread->id]);
    }

    public function test_moderation_pin_lock_accept_answer_scope_binding_and_notifications(): void
    {
        $author = User::factory()->student()->create(['name' => 'Student Author']);
        $helper = User::factory()->student()->create(['name' => 'Helper Student']);
        $teacher = User::factory()->teacher()->create(['name' => 'Coach Lin']);

        $thread = ForumThread::create([
            'user_id' => $author->id,
            'title' => 'Percent change formula',
            'category' => 'Math',
            'body' => 'Is it new minus old over old?',
        ]);
        $otherThread = ForumThread::create([
            'user_id' => $helper->id,
            'title' => 'Other thread',
            'category' => 'General',
            'body' => 'Unrelated',
        ]);
        $foreignReply = $otherThread->replies()->create([
            'user_id' => $helper->id,
            'body' => 'Belongs elsewhere',
        ]);

        // Cross-thread scoped binding returns 404
        $this->actingAs($author)
            ->post(route('forum.replies.accept', [$thread, $foreignReply]))
            ->assertNotFound();

        // Helper replies -> author receives database notification (not email)
        $this->actingAs($helper)->post(route('forum.replies.store', $thread), [
            'body' => 'Yes, divide by the original value.',
        ])->assertRedirect();

        $reply = $thread->replies()->firstOrFail();
        $this->assertSame(1, $author->notifications()->count());
        $this->assertSame('forum_reply', $author->notifications()->first()->data['type']);

        // Self-reply does not notify
        $this->actingAs($author)->post(route('forum.replies.store', $thread), [
            'body' => 'Got it, thanks!',
        ])->assertRedirect();
        $this->assertSame(1, $author->notifications()->count());

        // Thread author accepts helper's answer without changing thread updated_at
        $originalUpdatedAt = $thread->fresh()->updated_at;
        $this->travel(5)->minutes();

        $this->actingAs($author)
            ->post(route('forum.replies.accept', [$thread, $reply]))
            ->assertRedirect();

        $thread->refresh();
        $this->assertSame($reply->id, $thread->accepted_reply_id);
        $this->assertSame($originalUpdatedAt?->toDateTimeString(), $thread->updated_at?->toDateTimeString());
        $this->assertSame(1, $helper->notifications()->count());
        $this->assertSame('forum_solution', $helper->notifications()->first()->data['type']);

        // Students cannot pin or lock; teacher can
        $this->actingAs($author)->post(route('forum.pin', $thread))->assertForbidden();
        $this->actingAs($author)->post(route('forum.lock', $thread))->assertForbidden();

        $this->actingAs($teacher)->post(route('forum.pin', $thread))->assertRedirect();
        $this->actingAs($teacher)->post(route('forum.lock', $thread))->assertRedirect();

        $thread->refresh();
        $this->assertTrue($thread->is_pinned);
        $this->assertTrue($thread->is_locked);

        // Locked thread blocks student replies/edits, allows teacher reply, and still allows student to delete own reply
        $this->actingAs($helper)->post(route('forum.replies.store', $thread), ['body' => 'Locked?'])->assertForbidden();
        $this->actingAs($author)->put(route('forum.update', $thread), ['title' => 'X', 'category' => 'Math', 'body' => 'Y'])->assertForbidden();
        $this->actingAs($teacher)->post(route('forum.replies.store', $thread), ['body' => 'Closing summary from instructor.'])->assertRedirect();

        $helperLockedReply = $thread->replies()->create([
            'user_id' => $helper->id,
            'body' => 'Reply deleted by student after lock.',
        ]);
        $this->actingAs($helper)->delete(route('forum.replies.destroy', [$thread, $helperLockedReply]))->assertRedirect();
        $this->assertDatabaseMissing('forum_replies', ['id' => $helperLockedReply->id]);
    }

    public function test_paginated_reply_redirect_and_notification_include_page_two_query(): void
    {
        $author = User::factory()->student()->create();
        $helper = User::factory()->student()->create();

        $thread = ForumThread::create([
            'user_id' => $author->id,
            'title' => 'Long study discussion',
            'category' => 'General',
            'body' => 'Question body.',
        ]);

        for ($i = 1; $i <= 20; $i++) {
            $reply = $thread->replies()->create([
                'user_id' => $author->id,
                'body' => "Seed reply {$i}",
            ]);
            $reply->forceFill([
                'created_at' => now()->subMinutes(30 - $i),
                'updated_at' => now()->subMinutes(30 - $i),
            ])->saveQuietly();
        }

        $response = $this->actingAs($helper)->post(route('forum.replies.store', $thread), [
            'body' => 'Page 2 reply',
        ]);

        $reply21 = $thread->replies()->where('body', 'Page 2 reply')->firstOrFail();
        $expectedUrl = route('forum.show', [$thread, 'page' => 2]).'#reply-'.$reply21->ulid;

        $response->assertRedirect($expectedUrl);
        $this->assertSame($expectedUrl, $author->notifications()->firstOrFail()->data['url']);
    }

    public function test_soft_deleted_forum_user_renders_fallback_and_strips_unsafe_html(): void
    {
        $student = User::factory()->student()->create();
        $deletedUser = User::factory()->student()->create(['name' => 'Gone User']);
        $deletedTeacher = User::factory()->teacher()->create(['name' => 'Gone Teacher']);

        $thread = ForumThread::create([
            'user_id' => $deletedUser->id,
            'title' => 'Safe Markdown Thread',
            'category' => 'Reading & Writing',
            'body' => "# Heading\n\n<img src=\"https://evil.test/pixel.png\" alt=\"x\">Check \$\\frac{1}{2}\$.",
        ]);
        $thread->replies()->create([
            'user_id' => $deletedTeacher->id,
            'body' => 'Former teacher reply.',
        ]);

        $deletedUser->delete();
        $deletedTeacher->delete();

        $this->actingAs($student)->get(route('forum.index'))
            ->assertOk()
            ->assertDontSee('Instructor replied');

        $show = $this->actingAs($student)->get(route('forum.show', $thread))->assertOk();
        $show->assertSee('Former member')
            ->assertSee('<h3>Heading</h3>', false)
            ->assertDontSee('evil.test', false)
            ->assertSee('data-math-state="pending"', false);
    }

    public function test_forum_index_prefills_ask_composer_from_query_parameters(): void
    {
        $student = User::factory()->student()->create();

        $this->actingAs($student)->get(route('forum.index', [
            'new' => '1',
            'category' => 'Math',
            'title' => 'Algebra Mock — Q4 (Algebra)',
            'body' => 'What concept is tested here?',
        ]))->assertOk()
            ->assertSee("\$dispatch('open-modal', 'modal-ask-question')", false)
            ->assertSee('Algebra Mock — Q4 (Algebra)')
            ->assertSee('What concept is tested here?');
    }
}
