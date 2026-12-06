<x-layouts.student :user="$user" :title="$post->title" header-type="none" ui="product">
    @push('styles')
        @vite(['resources/css/community.css'])
    @endpush

    @push('scripts')
        @vite(['resources/js/blog/reader.js'])
    @endpush

    <div class="app-shell app-shell--no-list" x-data="{}">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'blog')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="community-shell community-shell--reading">
                <nav aria-label="Breadcrumb">
                    <a href="{{ route('blog.index') }}" class="community-back-link">
                        <x-ui.icon name="arrow-left" class="w-4 h-4" />
                        All articles
                    </a>
                </nav>

                @if (! $post->isPublished())
                    <div class="community-notice-bar" role="status">
                        <div>
                            <strong>Draft preview.</strong> This article is hidden from students until published.
                        </div>
                        @can('update', $post)
                            <form method="POST" action="{{ route('blog.publish', $post) }}">
                                @csrf
                                @method('PATCH')
                                <x-ui.button type="submit" variant="primary" size="sm">Publish now</x-ui.button>
                            </form>
                        @endcan
                    </div>
                @endif

                <article class="community-paper" data-blog-reader @if ($post->body_format !== 'html') data-blog-legacy @endif>
                    <header class="community-article-head">
                        <div class="community-article-head__top">
                            <div class="community-pills">
                                <span class="community-tag" data-topic="{{ $post->category }}">{{ $post->category }}</span>
                                @if (! $post->isPublished())
                                    <span class="community-tag community-tag--draft">Draft</span>
                                @endif
                            </div>

                            @if ($user->can('update', $post) || $user->can('delete', $post))
                                <div class="community-article-actions">
                                    @can('update', $post)
                                        <x-ui.button :href="route('blog.edit', $post)" variant="secondary" size="sm">
                                            <x-slot:icon><x-ui.icon name="pencil" class="w-4 h-4" /></x-slot:icon>
                                            Edit article
                                        </x-ui.button>
                                    @endcan
                                    @can('delete', $post)
                                        <x-ui.button type="button" variant="secondary" size="sm" class="community-btn-danger-outline"
                                            @click="$dispatch('open-modal', 'modal-delete-post')">
                                            <x-slot:icon><x-ui.icon name="trash" class="w-4 h-4" /></x-slot:icon>
                                            Delete
                                        </x-ui.button>
                                    @endcan
                                </div>
                            @endif
                        </div>

                        <h1 class="community-title">{{ $post->title }}</h1>

                        @if ($post->excerpt)
                            <p class="community-article-excerpt">{{ $post->excerpt }}</p>
                        @endif

                        <div class="community-byline">
                            <span class="community-avatar community-avatar--instructor" aria-hidden="true">{{ $post->authorInitials() }}</span>
                            <span class="community-author-name">{{ $post->authorName() }}</span>
                            <span class="community-tag community-tag--instructor">Instructor</span>
                            <span class="community-dot" aria-hidden="true">&middot;</span>
                            <span>{{ $post->published_at ? $post->published_at->format('M j, Y') : 'Not yet published' }}</span>
                            <span class="community-dot" aria-hidden="true">&middot;</span>
                            <span class="community-meta-num">{{ $post->readingTimeMinutes() }} min read</span>
                        </div>
                    </header>

                    @if ($post->thumbnail)
                        <img class="blog-cover" src="{{ $post->thumbnail->url() }}" alt="{{ $post->thumbnail_alt }}"
                            width="{{ $post->thumbnail->width }}" height="{{ $post->thumbnail->height }}" data-blog-zoom>
                    @endif
                    <div class="community-prose blog-prose" @if ($post->body_format !== 'html') data-math-container @endif>
                        {!! $post->renderedBody() !!}
                    </div>
                </article>

                <div class="community-bridge">
                    <div>
                        <strong class="text-slate-900">Have a question about this topic?</strong>
                        <p class="m-0 text-sm text-slate-600">Ask instructors and fellow students in the SAT community forum.</p>
                    </div>
                    <x-ui.button :href="route('forum.index')" variant="secondary" size="sm">Discuss in forum</x-ui.button>
                </div>

                @if ($relatedPosts->isNotEmpty())
                    <section class="community-related" aria-labelledby="related-guides-heading">
                        <h2 id="related-guides-heading" class="community-section-heading">More from the blog</h2>
                        <div class="blog-grid">
                            @foreach ($relatedPosts as $related)
                                <a href="{{ route('blog.show', $related) }}" class="blog-card">
                                    @if ($related->thumbnail)
                                        <img class="blog-card-thumbnail" src="{{ $related->thumbnail->url() }}" alt="{{ $related->thumbnail_alt }}"
                                            width="{{ $related->thumbnail->width }}" height="{{ $related->thumbnail->height }}" loading="lazy">
                                    @endif
                                    <div class="blog-card__badges">
                                        <span class="community-tag" data-topic="{{ $related->category }}">{{ $related->category }}</span>
                                        <span class="community-meta-num text-sm font-medium text-slate-600">{{ $related->readingTimeMinutes() }} min read</span>
                                    </div>
                                    <h3 class="blog-card__title">{{ $related->title }}</h3>
                                    <p class="blog-card__excerpt">{{ $related->summaryExcerpt(120) }}</p>
                                    <div class="blog-card__foot community-byline">
                                        <span class="community-author-name">{{ $related->authorName() }}</span>
                                        <span class="community-dot" aria-hidden="true">&middot;</span>
                                        <span>{{ optional($related->published_at)->format('M j, Y') }}</span>
                                    </div>
                                </a>
                            @endforeach
                        </div>
                    </section>
                @endif
            </div>
        </main>

        @can('delete', $post)
            <x-ui.modal id="modal-delete-post" title="Delete article?" maxWidth="sm">
                <p class="m-0 text-base text-slate-700">
                    Delete <strong>{{ $post->title }}</strong>? This removes the article permanently and cannot be undone.
                </p>
                <x-slot:footer>
                    <form method="POST" action="{{ route('blog.destroy', $post) }}">
                        @csrf
                        @method('DELETE')
                        <x-ui.button type="submit" variant="danger" size="sm">Delete article</x-ui.button>
                    </form>
                    <x-ui.button type="button" variant="secondary" size="sm"
                        @click="$dispatch('close-modal', 'modal-delete-post')">Cancel</x-ui.button>
                </x-slot:footer>
            </x-ui.modal>
        @endcan
    </div>
</x-layouts.student>
