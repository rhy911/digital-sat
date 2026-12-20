<?php

namespace App\Http\Controllers;

use App\Models\ForumReply;
use App\Models\ForumThread;
use App\Notifications\ForumActivityNotification;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ForumController extends Controller
{
    public const CATEGORIES = ForumThread::CATEGORIES;

    public function index(Request $request): View
    {
        $rawCategory = (string) $request->query('category', '');
        $activeCategory = in_array($rawCategory, self::CATEGORIES, true) ? $rawCategory : '';
        $search = trim((string) $request->query('q', ''));
        $rawSort = (string) $request->query('sort', 'activity');
        $sort = in_array($rawSort, ForumThread::SORTS, true) ? $rawSort : 'activity';

        $categoryCounts = ForumThread::query()
            ->selectRaw('category, COUNT(*) as aggregate')
            ->groupBy('category')
            ->pluck('aggregate', 'category')
            ->map(fn ($count) => (int) $count)
            ->all();
        $totalThreadsCount = array_sum($categoryCounts);

        $query = ForumThread::with('user')
            ->withCount('replies')
            ->withExists('instructorReplies as has_instructor_reply')
            ->when($activeCategory !== '', fn ($q) => $q->where('category', $activeCategory))
            ->when($search !== '', function ($q) use ($search) {
                $escaped = addcslashes($search, '\\%_');
                $like = "%{$escaped}%";
                $q->where(fn ($sub) => $sub
                    ->where('title', 'like', $like)
                    ->orWhere('body', 'like', $like));
            });

        match ($sort) {
            'unanswered' => $query->whereDoesntHave('replies')
                ->orderByDesc('is_pinned')
                ->orderByDesc('created_at')
                ->orderByDesc('id'),
            'solved' => $query->whereNotNull('accepted_reply_id')
                ->orderByDesc('is_pinned')
                ->orderByDesc('last_activity_at')
                ->orderByDesc('id'),
            'newest' => $query->orderByDesc('is_pinned')
                ->orderByDesc('created_at')
                ->orderByDesc('id'),
            default => $query->orderByDesc('is_pinned')
                ->orderByDesc('last_activity_at')
                ->orderByDesc('id'),
        };

        $threads = $query->paginate(12)->withQueryString();

        return view('forum.index', [
            'user' => $request->user(),
            'threads' => $threads,
            'categories' => self::CATEGORIES,
            'activeCategory' => $activeCategory,
            'search' => $search,
            'sort' => $sort,
            'categoryCounts' => $categoryCounts,
            'totalThreadsCount' => $totalThreadsCount,
            'askPrefill' => [
                'open' => $request->boolean('new'),
                'title' => \Illuminate\Support\Str::limit(trim((string) $request->query('title', '')), 150, ''),
                'body' => \Illuminate\Support\Str::limit(trim((string) $request->query('body', '')), 1000, ''),
            ],
        ]);
    }

    public function show(Request $request, ForumThread $forumThread): View
    {
        $forumThread->load(['user', 'acceptedReply.user'])->loadCount('replies');
        $replies = $forumThread->replies()
            ->with('user')
            ->oldest()
            ->orderBy('id')
            ->paginate(ForumThread::REPLIES_PER_PAGE);
        $replies->getCollection()->each->setRelation('thread', $forumThread);

        return view('forum.show', [
            'user' => $request->user(),
            'thread' => $forumThread,
            'replies' => $replies,
            'categories' => self::CATEGORIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('storeThread', [
            'title' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        $thread = ForumThread::create([
            'user_id' => $request->user()->id,
            'title' => $data['title'],
            'category' => $data['category'],
            'body' => $data['body'],
            'last_activity_at' => now(),
        ]);

        return redirect()->route('forum.show', $thread)->with('success', 'Question posted.');
    }

    public function update(Request $request, ForumThread $forumThread): RedirectResponse
    {
        Gate::authorize('update', $forumThread);

        $data = $request->validateWithBag('updateThread', [
            'title' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(self::CATEGORIES)],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        $forumThread->update($data);

        return redirect()->route('forum.show', $forumThread)->with('success', 'Question updated.');
    }

    public function destroy(ForumThread $forumThread): RedirectResponse
    {
        Gate::authorize('delete', $forumThread);

        $forumThread->delete();

        return redirect()->route('forum.index')->with('success', 'Discussion deleted.');
    }

    public function togglePin(ForumThread $forumThread): RedirectResponse
    {
        Gate::authorize('pin', $forumThread);

        $next = ! $forumThread->is_pinned;
        $forumThread->updateMetadataSilently(['is_pinned' => $next]);

        return redirect()
            ->route('forum.show', $forumThread)
            ->with('success', $next ? 'Discussion pinned.' : 'Discussion unpinned.');
    }

    public function toggleLock(ForumThread $forumThread): RedirectResponse
    {
        Gate::authorize('lock', $forumThread);

        $next = ! $forumThread->is_locked;
        $forumThread->updateMetadataSilently(['is_locked' => $next]);

        return redirect()
            ->route('forum.show', $forumThread)
            ->with('success', $next ? 'Discussion locked.' : 'Discussion unlocked.');
    }

    public function storeReply(Request $request, ForumThread $forumThread): RedirectResponse
    {
        Gate::authorize('reply', $forumThread);

        $data = $request->validateWithBag('storeReply', [
            'body' => ['required', 'string', 'max:3000'],
        ]);

        $reply = $forumThread->replies()->create([
            'user_id' => $request->user()->id,
            'body' => $data['body'],
        ]);

        $forumThread->refreshLastActivity();

        $threadAuthor = $forumThread->user;
        if ($threadAuthor && ! $threadAuthor->trashed() && (int) $threadAuthor->id !== (int) $request->user()->id) {
            $threadAuthor->notify(new ForumActivityNotification(
                $forumThread,
                $reply,
                'forum_reply',
                $request->user()->name,
            ));
        }

        return redirect($forumThread->replyUrl($reply))->with('success', 'Reply posted.');
    }

    public function updateReply(Request $request, ForumThread $forumThread, ForumReply $forumReply): RedirectResponse
    {
        $forumReply->setRelation('thread', $forumThread);
        Gate::authorize('update', $forumReply);

        $validator = Validator::make($request->all(), [
            'body' => ['required', 'string', 'max:3000'],
        ]);

        if ($validator->fails()) {
            return redirect($forumThread->replyUrl($forumReply))
                ->withErrors($validator, 'updateReply')
                ->withInput()
                ->with('editing_reply_ulid', $forumReply->ulid);
        }

        $forumReply->update($validator->validated());

        return redirect($forumThread->replyUrl($forumReply))->with('success', 'Reply updated.');
    }

    public function destroyReply(ForumThread $forumThread, ForumReply $forumReply): RedirectResponse
    {
        $forumReply->setRelation('thread', $forumThread);
        Gate::authorize('delete', $forumReply);

        if ((int) $forumThread->accepted_reply_id === (int) $forumReply->id) {
            $forumThread->updateMetadataSilently(['accepted_reply_id' => null]);
        }

        $forumReply->delete();
        $forumThread->refreshLastActivity();

        return redirect()
            ->route('forum.show', $forumThread)
            ->with('success', 'Reply deleted.');
    }

    public function toggleAcceptedReply(Request $request, ForumThread $forumThread, ForumReply $forumReply): RedirectResponse
    {
        Gate::authorize('acceptReply', $forumThread);

        $wasAccepted = (int) $forumThread->accepted_reply_id === (int) $forumReply->id;
        $nextId = $wasAccepted ? null : $forumReply->id;

        $forumThread->updateMetadataSilently(['accepted_reply_id' => $nextId]);

        if (! $wasAccepted) {
            $actor = $request->user();
            $replyAuthor = $forumReply->user;
            if ($replyAuthor && ! $replyAuthor->trashed() && (int) $replyAuthor->id !== (int) $actor->id) {
                $replyAuthor->notify(new ForumActivityNotification(
                    $forumThread,
                    $forumReply,
                    'forum_solution',
                    $actor->name,
                ));
            }

            $threadAuthor = $forumThread->user;
            if (
                $threadAuthor
                && ! $threadAuthor->trashed()
                && (int) $threadAuthor->id !== (int) $actor->id
                && (int) $threadAuthor->id !== (int) $forumReply->user_id
            ) {
                $threadAuthor->notify(new ForumActivityNotification(
                    $forumThread,
                    $forumReply,
                    'forum_solution',
                    $actor->name,
                ));
            }
        }

        return redirect($forumThread->replyUrl($forumReply))
            ->with('success', $wasAccepted ? 'Accepted answer cleared.' : 'Marked as accepted answer.');
    }
}
