<x-layouts.student :user="$user" title="Forum" header-type="none" ui="product">
    @push('styles')
        @vite(['resources/css/community.css'])
    @endpush

    @php
        $hasFilters = $activeCategory !== '' || $search !== '' || $sort !== 'activity';
        $sortLabels = [
            'activity' => 'Latest activity',
            'newest' => 'Newest',
            'unanswered' => 'Unanswered',
            'solved' => 'Solved',
        ];
    @endphp

    <div class="app-shell app-shell--no-list" x-data="{}">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'forum')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="community-shell">
                <header class="community-header">
                    <div class="community-header__lead">
                        <h1 class="community-title">Forum</h1>
                        <p class="community-subtitle">Ask SAT questions, walk through missed problems, and get answers from instructors and peers.</p>
                    </div>
                    <div class="community-header__actions">
                        <x-ui.button type="button" variant="primary" @click="$dispatch('open-modal', 'modal-ask-question')">
                            <x-slot:icon><x-ui.icon name="plus-lg" class="w-4 h-4" /></x-slot:icon>
                            Ask a question
                        </x-ui.button>
                        <x-ui.button :href="route('blog.index')" variant="secondary" size="sm">Read blog</x-ui.button>
                    </div>
                </header>

                <div class="community-toolbar">
                    <nav class="community-pills" aria-label="Forum categories">
                        <a href="{{ route('forum.index', array_filter(['q' => $search !== '' ? $search : null, 'sort' => $sort !== 'activity' ? $sort : null])) }}"
                            class="community-pill"
                            @if ($activeCategory === '') aria-current="page" @endif>
                            All
                            <span class="community-pill__count">{{ $totalThreadsCount }}</span>
                        </a>

                        @foreach ($categories as $category)
                            <a href="{{ route('forum.index', array_filter(['category' => $category, 'q' => $search !== '' ? $search : null, 'sort' => $sort !== 'activity' ? $sort : null])) }}"
                                class="community-pill"
                                @if ($activeCategory === $category) aria-current="page" @endif>
                                {{ $category }}
                                <span class="community-pill__count">{{ $categoryCounts[$category] ?? 0 }}</span>
                            </a>
                        @endforeach
                    </nav>

                    <form method="GET" action="{{ route('forum.index') }}" class="community-search-form" role="search" aria-label="Search and sort forum threads">
                        @if ($activeCategory !== '')
                            <input type="hidden" name="category" value="{{ $activeCategory }}">
                        @endif
                        <div class="community-search-input-wrap">
                            <label for="forum-search" class="sr-only">Search discussions</label>
                            <x-ui.icon name="search" class="community-search-icon w-4 h-4" />
                            <input id="forum-search" type="search" name="q" value="{{ $search }}"
                                placeholder="Search questions..." class="community-input community-search-input">
                        </div>

                        <label for="forum-sort" class="sr-only">Sort discussions</label>
                        <select id="forum-sort" name="sort" class="community-select">
                            @foreach ($sortLabels as $sortKey => $sortLabel)
                                <option value="{{ $sortKey }}" @selected($sort === $sortKey)>{{ $sortLabel }}</option>
                            @endforeach
                        </select>

                        <x-ui.button type="submit" variant="secondary" size="sm">Apply</x-ui.button>
                        @if ($hasFilters)
                            <a href="{{ route('forum.index') }}" class="community-back-link">Clear filters</a>
                        @endif
                    </form>
                </div>

                @if ($threads->isNotEmpty())
                    <ul class="forum-list">
                        @foreach ($threads as $thread)
                            @php
                                $isSolved = $thread->accepted_reply_id !== null;
                                $hasInstructorReply = (bool) ($thread->has_instructor_reply ?? false);
                                $previewText = $thread->summaryExcerpt(160);
                            @endphp
                            <li>
                                <a href="{{ route('forum.show', $thread) }}"
                                    @class(['forum-thread-row', 'forum-thread-row--pinned' => $thread->is_pinned])>
                                    <div class="forum-thread-row__main">
                                        <div class="forum-thread-row__badges">
                                            <span class="community-tag" data-topic="{{ $thread->category }}">{{ $thread->category }}</span>
                                            @if ($thread->is_pinned)
                                                <span class="community-tag community-tag--pinned">
                                                    <x-ui.icon name="pin" class="w-3.5 h-3.5" />
                                                    Pinned
                                                </span>
                                            @endif
                                            @if ($isSolved)
                                                <span class="community-tag community-tag--solved">
                                                    <x-ui.icon name="check-circle" class="w-3.5 h-3.5" />
                                                    Solved
                                                </span>
                                            @endif
                                            @if ($hasInstructorReply)
                                                <span class="community-tag community-tag--instructor">Instructor replied</span>
                                            @endif
                                            @if ($thread->is_locked)
                                                <span class="community-tag community-tag--locked">Locked</span>
                                            @endif
                                        </div>

                                        <h2 class="forum-thread-row__title">{{ $thread->title }}</h2>

                                        @if ($previewText !== '')
                                            <p class="forum-thread-row__preview">{{ $previewText }}</p>
                                        @endif

                                        <div class="community-byline">
                                            <span class="community-author-name">{{ $thread->authorName() }}</span>
                                            @if ($thread->isAuthorInstructor())
                                                <span class="community-tag community-tag--instructor">Instructor</span>
                                            @endif
                                            <span class="community-dot" aria-hidden="true">&middot;</span>
                                            <span>Active {{ optional($thread->last_activity_at ?? $thread->created_at)->diffForHumans() }}</span>
                                        </div>
                                    </div>

                                    <div @class(['forum-thread-row__stats', 'forum-thread-row__stats--solved' => $isSolved])>
                                        <span class="forum-thread-row__count">{{ $thread->replies_count }}</span>
                                        <span class="forum-thread-row__count-label">{{ \Illuminate\Support\Str::plural('reply', $thread->replies_count) }}</span>
                                    </div>
                                </a>
                            </li>
                        @endforeach
                    </ul>

                    <div class="mt-2">{{ $threads->links() }}</div>
                @else
                    <div class="community-empty">
                        <div class="community-empty__icon" aria-hidden="true">
                            <x-ui.icon name="chat-left-quote" class="w-5 h-5" />
                        </div>
                        @if ($hasFilters)
                            <h2 class="community-empty__title">No matching discussions</h2>
                            <p class="community-empty__body">No threads matched your current category, search, or sort selection.</p>
                            <div class="flex items-center gap-3 flex-wrap justify-center">
                                <x-ui.button :href="route('forum.index')" variant="secondary" size="sm">Clear filters</x-ui.button>
                                <x-ui.button type="button" variant="primary" size="sm" @click="$dispatch('open-modal', 'modal-ask-question')">Ask a question</x-ui.button>
                            </div>
                        @else
                            <h2 class="community-empty__title">No discussions yet</h2>
                            <p class="community-empty__body">Start the first study thread and get feedback from instructors and classmates.</p>
                            <x-ui.button type="button" variant="primary" size="sm" @click="$dispatch('open-modal', 'modal-ask-question')">Ask the first question</x-ui.button>
                        @endif
                    </div>
                @endif
            </div>
        </main>

        @include('forum.partials.ask-modal')
    </div>
</x-layouts.student>
