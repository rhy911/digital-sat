<?php

namespace App\Http\Controllers;

use App\Models\BlogMedia;
use App\Models\BlogPost;
use App\Support\QuestionContentRenderer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class BlogController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $canAuthor = Gate::forUser($user)->allows('create', BlogPost::class);

        $rawCategory = (string) $request->query('category', '');
        $activeCategory = in_array($rawCategory, BlogPost::CATEGORIES, true) ? $rawCategory : '';
        $search = trim((string) $request->query('q', ''));
        $filter = $canAuthor && $request->query('filter') === 'drafts' ? 'drafts' : '';

        $draftsCount = $canAuthor
            ? BlogPost::visibleTo($user)->whereNull('published_at')->count()
            : 0;

        $isUnfiltered = $activeCategory === '' && $search === '' && $filter === '';
        $featuredPost = $isUnfiltered
            ? BlogPost::visibleTo($user)->published()->with(['teacher', 'thumbnail'])->latest('published_at')->orderByDesc('id')->first()
            : null;

        $posts = BlogPost::visibleTo($user)
            ->with(['teacher', 'thumbnail'])
            ->when($featuredPost !== null, fn ($q) => $q->whereKeyNot($featuredPost->id))
            ->when($filter === 'drafts', fn ($q) => $q->whereNull('published_at'))
            ->when($activeCategory !== '', fn ($q) => $q->where('category', $activeCategory))
            ->when($search !== '', function ($q) use ($search) {
                $escaped = addcslashes($search, '\\%_');
                $like = "%{$escaped}%";
                $q->where(fn ($sub) => $sub
                    ->where('title', 'like', $like)
                    ->orWhere('excerpt', 'like', $like)
                    ->orWhereRaw('COALESCE(body_text, body) LIKE ?', [$like]));
            })
            ->orderByRaw('published_at IS NULL DESC')
            ->orderByRaw('COALESCE(published_at, updated_at) DESC')
            ->orderByDesc('id')
            ->paginate(9)
            ->withQueryString();

        return view('blog.index', [
            'user' => $user,
            'featuredPost' => $featuredPost,
            'posts' => $posts,
            'categories' => BlogPost::CATEGORIES,
            'activeCategory' => $activeCategory,
            'search' => $search,
            'filter' => $filter,
            'canAuthor' => $canAuthor,
            'draftsCount' => $draftsCount,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', BlogPost::class);

        return view('blog.form', [
            'user' => $request->user(),
            'post' => new BlogPost(['category' => BlogPost::CATEGORIES[0]]),
            'categories' => BlogPost::CATEGORIES,
            'isEdit' => false,
            'uploadToken' => $request->old('upload_token') ?? BlogMedia::uploadToken($request->user()),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        Gate::authorize('create', BlogPost::class);

        $data = $this->validatePost($request);
        $isPublished = $data['status'] === 'published';

        $post = new BlogPost(['teacher_id' => $request->user()->id]);
        $post->saveArticle($data, $request->user());
        if ($request->expectsJson()) {
            return response()->json(['redirect' => route('blog.show', $post)]);
        }

        return redirect()
            ->route('blog.show', $post)
            ->with('success', $isPublished ? 'Article published.' : 'Draft saved.');
    }

    public function show(Request $request, BlogPost $blogPost): View
    {
        Gate::authorize('view', $blogPost);
        $blogPost->load(['teacher', 'thumbnail', 'media']);

        $relatedPosts = BlogPost::published()
            ->with(['teacher', 'thumbnail'])
            ->whereKeyNot($blogPost->id)
            ->orderByRaw('CASE WHEN category = ? THEN 0 ELSE 1 END', [$blogPost->category])
            ->latest('published_at')
            ->orderByDesc('id')
            ->limit(2)
            ->get();

        return view('blog.show', [
            'user' => $request->user(),
            'post' => $blogPost,
            'relatedPosts' => $relatedPosts,
        ]);
    }

    public function edit(Request $request, BlogPost $blogPost): View
    {
        Gate::authorize('update', $blogPost);

        return view('blog.form', [
            'user' => $request->user(),
            'post' => $blogPost,
            'categories' => BlogPost::CATEGORIES,
            'isEdit' => true,
            'uploadToken' => $request->old('upload_token') ?? BlogMedia::uploadToken($request->user(), $blogPost),
        ]);
    }

    public function update(Request $request, BlogPost $blogPost): RedirectResponse|JsonResponse
    {
        Gate::authorize('update', $blogPost);

        $data = $this->validatePost($request);
        $isPublished = $data['status'] === 'published';

        $blogPost->saveArticle($data, $request->user());
        if ($request->expectsJson()) {
            return response()->json(['redirect' => route('blog.show', $blogPost)]);
        }

        return redirect()
            ->route('blog.show', $blogPost)
            ->with('success', $isPublished ? 'Article updated.' : 'Draft saved.');
    }

    public function publish(BlogPost $blogPost): RedirectResponse
    {
        Gate::authorize('update', $blogPost);

        $blogPost->update([
            'published_at' => $blogPost->published_at ?? now(),
        ]);

        return redirect()
            ->route('blog.show', $blogPost)
            ->with('success', 'Article published.');
    }

    public function destroy(BlogPost $blogPost): RedirectResponse
    {
        Gate::authorize('delete', $blogPost);

        $blogPost->deleteArticle();

        return redirect()
            ->route('blog.index')
            ->with('success', 'Article deleted.');
    }

    /**
     * @return array{title: string, category: string, excerpt?: ?string, body: string, status: string, upload_token: string, thumbnail_media_id?: ?string, thumbnail_alt?: ?string}
     */
    private function validatePost(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'category' => ['required', Rule::in(BlogPost::CATEGORIES)],
            'excerpt' => ['nullable', 'string', 'max:320'],
            'body' => ['required', 'string', 'max:250000'],
            'body_format' => ['required', Rule::in(['html'])],
            'upload_token' => ['required', 'string'],
            'thumbnail_media_id' => ['nullable', 'string', 'ulid'],
            'thumbnail_alt' => ['nullable', 'string', 'max:500'],
            'status' => ['required', Rule::in(['published', 'draft'])],
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:250000'],
            'upload_token' => ['required', 'string'],
            'thumbnail_media_id' => ['nullable', 'string', 'ulid'],
        ]);
        $context = BlogMedia::tokenContext($data['upload_token'], $request->user(), matchPost: false);
        $post = isset($context['post']) ? BlogPost::findOrFail($context['post']) : null;
        $ids = QuestionContentRenderer::blogMediaIds($data['body']);
        if (! empty($data['thumbnail_media_id'])) {
            $ids[] = $data['thumbnail_media_id'];
        }
        $rows = BlogMedia::forArticle(array_values(array_unique($ids)), $data['upload_token'], $request->user(), $post);
        $map = $rows->mapWithKeys(fn (BlogMedia $image) => [$image->ulid => [
            'url' => $image->url(), 'width' => (int) $image->width, 'height' => (int) $image->height,
        ]])->all();

        return response()->json([
            'html' => QuestionContentRenderer::blogHtml($data['body'], $map),
            'thumbnail_url' => empty($data['thumbnail_media_id']) ? null : $rows->get($data['thumbnail_media_id'])?->url(),
        ]);
    }
}
