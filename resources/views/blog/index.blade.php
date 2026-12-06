<x-layouts.student :user="$user" title="Blog" header-type="none" ui="product">
    @push('styles')
        @vite(['resources/css/community.css'])
    @endpush

    @php
        $hasFilters = $activeCategory !== '' || $search !== '' || $filter !== '';
    @endphp

    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'blog')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="community-shell">
                <header class="community-header">
                    <div class="community-header__lead">
                        <h1 class="community-title">Blog</h1>
                        <p class="community-subtitle">Study guides, score-report tips, and test strategies published by instructors.</p>
                    </div>
                    <div class="community-header__actions">
                        @if ($canAuthor)
                            <x-ui.button :href="route('blog.create')" variant="primary">
                                <x-slot:icon><x-ui.icon name="plus-lg" class="w-4 h-4" /></x-slot:icon>
                                Write article
                            </x-ui.button>
                        @endif
                        <x-ui.button :href="route('forum.index')" variant="secondary" size="sm">Open forum</x-ui.button>
                    </div>
                </header>

                <div class="community-toolbar">
                    <nav class="community-pills" aria-label="Blog topics">
                        <a href="{{ route('blog.index', array_filter(['q' => $search !== '' ? $search : null])) }}"
                            class="community-pill"
                            @if ($activeCategory === '' && $filter === '') aria-current="page" @endif>
                            All articles
                        </a>

                        @foreach ($categories as $category)
                            <a href="{{ route('blog.index', array_filter(['category' => $category, 'q' => $search !== '' ? $search : null])) }}"
                                class="community-pill"
                                @if ($activeCategory === $category && $filter === '') aria-current="page" @endif>
                                {{ $category }}
                            </a>
                        @endforeach

                        @if ($canAuthor)
                            <a href="{{ route('blog.index', array_filter(['filter' => 'drafts', 'q' => $search !== '' ? $search : null])) }}"
                                class="community-pill"
                                @if ($filter === 'drafts') aria-current="page" @endif>
                                Drafts
                                <span class="community-pill__count">{{ $draftsCount }}</span>
                            </a>
                        @endif
                    </nav>

                    <form method="GET" action="{{ route('blog.index') }}" class="community-search-form" role="search" aria-label="Search blog articles">
                        @if ($activeCategory !== '')
                            <input type="hidden" name="category" value="{{ $activeCategory }}">
                        @endif
                        @if ($filter !== '')
                            <input type="hidden" name="filter" value="{{ $filter }}">
                        @endif
                        <div class="community-search-input-wrap">
                            <label for="blog-search" class="sr-only">Search articles</label>
                            <x-ui.icon name="search" class="community-search-icon w-4 h-4" />
                            <input id="blog-search" type="search" name="q" value="{{ $search }}"
                                placeholder="Search guides..." class="community-input community-search-input">
                        </div>
                        <x-ui.button type="submit" variant="secondary" size="sm">Search</x-ui.button>
                        @if ($hasFilters)
                            <a href="{{ route('blog.index') }}" class="community-back-link">Clear filters</a>
                        @endif
                    </form>
                </div>

                @if ($featuredPost && $posts->currentPage() === 1)
                    <section aria-labelledby="featured-guide-heading">
                        <h2 id="featured-guide-heading" class="sr-only">Latest guide</h2>
                        <a href="{{ route('blog.show', $featuredPost) }}" class="blog-featured-card">
                            <div class="blog-featured-card__main">
                                @if ($featuredPost->thumbnail)
                                    <img class="blog-card-thumbnail" src="{{ $featuredPost->thumbnail->url() }}" alt="{{ $featuredPost->thumbnail_alt }}"
                                        width="{{ $featuredPost->thumbnail->width }}" height="{{ $featuredPost->thumbnail->height }}">
                                @endif
                                <div class="blog-card__badges">
                                    <span class="community-tag" data-topic="{{ $featuredPost->category }}">{{ $featuredPost->category }}</span>
                                    <span class="community-meta-num text-sm font-semibold text-slate-600">{{ $featuredPost->readingTimeMinutes() }} min read</span>
                                </div>
                                <h3 class="blog-featured-card__title">{{ $featuredPost->title }}</h3>
                                <p class="blog-featured-card__excerpt">{{ $featuredPost->summaryExcerpt(200) }}</p>
                            </div>
                            <div class="blog-featured-card__aside">
                                <div class="community-byline">
                                    <span class="community-avatar community-avatar--instructor" aria-hidden="true">{{ $featuredPost->authorInitials() }}</span>
                                    <div>
                                        <div class="community-author-name">{{ $featuredPost->authorName() }}</div>
                                        <div>{{ optional($featuredPost->published_at)->format('M j, Y') }}</div>
                                    </div>
                                </div>
                                <span class="blog-read-cta">
                                    Read guide
                                    <x-ui.icon name="arrow-right" class="w-4 h-4" />
                                </span>
                            </div>
                        </a>
                    </section>
                @endif

                @if ($posts->isNotEmpty())
                    <section aria-labelledby="archive-heading">
                        <h2 id="archive-heading" class="community-section-heading mb-4">
                            @if ($filter === 'drafts')
                                Your drafts
                            @elseif ($activeCategory !== '')
                                {{ $activeCategory }}
                            @elseif ($search !== '')
                                Matching articles
                            @else
                                More guides
                            @endif
                        </h2>

                        <div class="blog-grid">
                            @foreach ($posts as $post)
                                <a href="{{ route('blog.show', $post) }}" class="blog-card">
                                    @if ($post->thumbnail)
                                        <img class="blog-card-thumbnail" src="{{ $post->thumbnail->url() }}" alt="{{ $post->thumbnail_alt }}"
                                            width="{{ $post->thumbnail->width }}" height="{{ $post->thumbnail->height }}" loading="lazy">
                                    @endif
                                    <div class="blog-card__badges">
                                        <span class="community-tag" data-topic="{{ $post->category }}">{{ $post->category }}</span>
                                        @if (! $post->isPublished())
                                            <span class="community-tag community-tag--draft">Draft</span>
                                        @else
                                            <span class="community-meta-num text-sm font-medium text-slate-600">{{ $post->readingTimeMinutes() }} min read</span>
                                        @endif
                                    </div>
                                    <h3 class="blog-card__title">{{ $post->title }}</h3>
                                    <p class="blog-card__excerpt">{{ $post->summaryExcerpt(140) }}</p>
                                    <div class="blog-card__foot community-byline">
                                        <span class="community-avatar community-avatar--instructor" aria-hidden="true">{{ $post->authorInitials() }}</span>
                                        <span class="community-author-name">{{ $post->authorName() }}</span>
                                        <span class="community-dot" aria-hidden="true">&middot;</span>
                                        <span>{{ $post->published_at ? $post->published_at->format('M j, Y') : 'Unpublished' }}</span>
                                    </div>
                                </a>
                            @endforeach
                        </div>

                        <div class="mt-6">{{ $posts->links() }}</div>
                    </section>
                @elseif (! $featuredPost)
                    <div class="community-empty">
                        <div class="community-empty__icon" aria-hidden="true">
                            <x-ui.icon name="journal-text" class="w-5 h-5" />
                        </div>
                        @if ($hasFilters)
                            <h2 class="community-empty__title">No matching articles</h2>
                            <p class="community-empty__body">
                                @if ($filter === 'drafts')
                                    You do not have any draft articles matching this view yet.
                                @else
                                    No published articles matched your current filters.
                                @endif
                            </p>
                            <x-ui.button :href="route('blog.index')" variant="secondary" size="sm">Clear filters</x-ui.button>
                        @else
                            <h2 class="community-empty__title">No articles yet</h2>
                            <p class="community-empty__body">Study strategies and SAT section walkthroughs from instructors will appear here.</p>
                            @if ($canAuthor)
                                <x-ui.button :href="route('blog.create')" variant="primary" size="sm">Write first article</x-ui.button>
                            @else
                                <x-ui.button :href="route('forum.index')" variant="secondary" size="sm">Ask a question in the forum</x-ui.button>
                            @endif
                        @endif
                    </div>
                @endif
            </div>
        </main>
    </div>
</x-layouts.student>
