<x-layouts.student :user="$user" title="Notifications">
    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user)" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="notif-page flex flex-col gap-5">
                <header class="page-header flex flex-wrap items-start justify-between gap-4">
                    <div class="min-w-0">
                        <h1>Notifications</h1>
                        <p>Assignments, class updates, and account activity.</p>
                        <p class="notif-meta">
                            {{ number_format($unreadCount) }} unread &middot; {{ number_format($totalCount) }} total
                        </p>
                    </div>
                    @if ($unreadCount > 0)
                        <form method="POST" action="{{ route('notifications.read-all') }}">
                            @csrf
                            <x-ui.button type="submit" variant="secondary" size="sm">Mark all read</x-ui.button>
                        </form>
                    @endif
                </header>

                <nav class="filter-tabs" aria-label="Filter notifications">
                    <a href="{{ route('notifications.index') }}"
                        class="filter-tab {{ $filter === 'all' ? 'is-active' : '' }}"
                        @if ($filter === 'all') aria-current="page" @endif>
                        <span>All</span>
                        <span class="filter-tab__count">{{ number_format($totalCount) }}</span>
                    </a>
                    <a href="{{ route('notifications.index', ['filter' => 'unread']) }}"
                        class="filter-tab {{ $filter === 'unread' ? 'is-active' : '' }}"
                        @if ($filter === 'unread') aria-current="page" @endif>
                        <span>Unread</span>
                        <span class="filter-tab__count">{{ number_format($unreadCount) }}</span>
                    </a>
                </nav>

                @if ($notifications->isNotEmpty())
                    <ul class="flex list-none flex-col gap-3 p-0 m-0">
                        @foreach ($notifications as $notification)
                            @php
                                $data = $notification->data;
                                $url = $data['url'] ?? null;
                                $isUnread = $notification->read_at === null;
                            @endphp
                            <li>
                                <a href="{{ $url ?? request()->fullUrl() }}"
                                    class="ui-card notif-item border {{ $isUnread ? 'is-unread' : '' }}"
                                    @if ($isUnread) data-notif-link data-read-url="{{ route('notifications.read', $notification->id) }}" @if (!$url) data-notif-stay @endif @endif>
                                    <div class="min-w-0 flex-1">
                                        <div class="notif-item__title">
                                            @if ($isUnread)
                                                <span class="notif-unread-badge">
                                                    <span class="notif-dot" aria-hidden="true"></span>
                                                    Unread
                                                </span>
                                            @endif
                                            <span>{{ $data['title'] ?? 'Notification' }}</span>
                                        </div>
                                        @if (!empty($data['body']))
                                            <p class="notif-item__text">{{ $data['body'] }}</p>
                                        @endif
                                    </div>
                                    <time class="notif-time" datetime="{{ $notification->created_at->toIso8601String() }}">
                                        {{ $notification->created_at->diffForHumans() }}
                                    </time>
                                </a>
                            </li>
                        @endforeach
                    </ul>

                    {{ $notifications->links() }}
                @else
                    <div class="ui-card notif-empty border">
                        @if ($filter === 'unread' && $totalCount > 0)
                            <strong>You're all caught up</strong>
                            <p>You have no unread notifications right now.</p>
                            <a href="{{ route('notifications.index') }}" class="notif-empty__link">View all notifications</a>
                        @else
                            <strong>No notifications yet</strong>
                            <p>You'll see assignment and class updates here.</p>
                        @endif
                    </div>
                @endif
            </div>
        </main>
    </div>
</x-layouts.student>
