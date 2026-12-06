<x-layouts.student :user="$user" :title="$thread->title" header-type="none" ui="product">
    @push('styles')
        @vite(['resources/css/community.css'])
    @endpush

    @push('scripts')
        @vite(['resources/js/question-renderer.js'])
    @endpush

    @php
        $acceptedReply = $thread->acceptedReply;
        $acceptedOnCurrentPage = $acceptedReply !== null && $replies->getCollection()->contains('id', $acceptedReply->id);
        $canModerate = $user->can('pin', $thread) || $user->can('lock', $thread);
        $threadEditHasErrors = $errors->updateThread->any();
        $replyFormHasErrors = $errors->storeReply->any();
    @endphp

    <div class="app-shell app-shell--no-list"
        x-data="{
            editingThread: {{ $errors->updateThread->any() ? 'true' : 'false' }},
            editingReplyUlid: @js(session('editing_reply_ulid')),
            deleteReplyAction: ''
        }">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'forum')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="community-shell community-shell--thread">
                <div class="forum-mod-bar">
                    <nav aria-label="Breadcrumb">
                        <a href="{{ route('forum.index') }}" class="community-back-link">
                            <x-ui.icon name="arrow-left" class="w-4 h-4" />
                            All discussions
                        </a>
                    </nav>

                    @if ($canModerate)
                        <div class="community-article-actions">
                            @can('pin', $thread)
                                <form method="POST" action="{{ route('forum.pin', $thread) }}">
                                    @csrf
                                    <x-ui.button type="submit" variant="secondary" size="sm">
                                        <x-slot:icon><x-ui.icon name="pin" class="w-4 h-4" /></x-slot:icon>
                                        {{ $thread->is_pinned ? 'Unpin' : 'Pin' }}
                                    </x-ui.button>
                                </form>
                            @endcan

                            @can('lock', $thread)
                                <form method="POST" action="{{ route('forum.lock', $thread) }}">
                                    @csrf
                                    <x-ui.button type="submit" variant="secondary" size="sm">
                                        <x-slot:icon><x-ui.icon name="unlock" class="w-4 h-4" /></x-slot:icon>
                                        {{ $thread->is_locked ? 'Unlock' : 'Lock' }}
                                    </x-ui.button>
                                </form>
                            @endcan
                        </div>
                    @endif
                </div>

                @if ($thread->is_locked)
                    <div class="community-notice-bar community-notice-bar--locked" role="status">
                        <div>
                            <strong>Locked discussion.</strong>
                            @can('reply', $thread)
                                Students cannot post new replies, though instructors can still add closing notes.
                            @else
                                This discussion is locked and no longer accepts new replies.
                            @endcan
                        </div>
                    </div>
                @endif

                <article class="community-paper">
                    <header class="community-article-head">
                        <div class="community-article-head__top">
                            <div class="community-pills">
                                <span class="community-tag" data-topic="{{ $thread->category }}">{{ $thread->category }}</span>
                                @if ($thread->is_pinned)
                                    <span class="community-tag community-tag--pinned">
                                        <x-ui.icon name="pin" class="w-3.5 h-3.5" />
                                        Pinned
                                    </span>
                                @endif
                                @if ($acceptedReply)
                                    <span class="community-tag community-tag--solved">
                                        <x-ui.icon name="check-circle" class="w-3.5 h-3.5" />
                                        Solved
                                    </span>
                                @endif
                                @if ($thread->is_locked)
                                    <span class="community-tag community-tag--locked">Locked</span>
                                @endif
                            </div>

                            @if ($user->can('update', $thread) || $user->can('delete', $thread))
                                <div class="community-article-actions">
                                    @can('update', $thread)
                                        <x-ui.button type="button" variant="secondary" size="sm"
                                            @click="editingThread = !editingThread">
                                            <x-slot:icon><x-ui.icon name="pencil" class="w-4 h-4" /></x-slot:icon>
                                            Edit
                                        </x-ui.button>
                                    @endcan
                                    @can('delete', $thread)
                                        <x-ui.button type="button" variant="secondary" size="sm" class="community-btn-danger-outline"
                                            @click="$dispatch('open-modal', 'modal-delete-thread')">
                                            <x-slot:icon><x-ui.icon name="trash" class="w-4 h-4" /></x-slot:icon>
                                            Delete
                                        </x-ui.button>
                                    @endcan
                                </div>
                            @endif
                        </div>

                        <h1 class="community-title">{{ $thread->title }}</h1>

                        <div class="community-byline">
                            <span @class(['community-avatar', 'community-avatar--instructor' => $thread->isAuthorInstructor()]) aria-hidden="true">{{ $thread->authorInitials() }}</span>
                            <span class="community-author-name">{{ $thread->authorName() }}</span>
                            @if ($thread->isAuthorInstructor())
                                <span class="community-tag community-tag--instructor">Instructor</span>
                            @endif
                            <span class="community-dot" aria-hidden="true">&middot;</span>
                            <span>Posted {{ $thread->created_at->diffForHumans() }}</span>
                            @if ($thread->wasEdited())
                                <span class="community-dot" aria-hidden="true">&middot;</span>
                                <span>Edited {{ $thread->updated_at->diffForHumans() }}</span>
                            @endif
                            @if ($acceptedReply)
                                <span class="community-dot" aria-hidden="true">&middot;</span>
                                <a href="#accepted-answer" class="community-back-link min-h-0 p-0">Jump to accepted answer</a>
                            @endif
                        </div>
                    </header>

                    <div x-show="!editingThread" class="community-prose community-prose--compact pt-5" data-math-container>
                        {!! \App\Support\QuestionContentRenderer::communityMarkdown($thread->body, 3) !!}
                    </div>

                    @can('update', $thread)
                        <form x-show="editingThread" x-cloak method="POST" action="{{ route('forum.update', $thread) }}" class="community-form pt-5">
                            @csrf
                            @method('PUT')

                            <div class="community-field">
                                <label for="edit-thread-title" class="community-label">Title</label>
                                <input id="edit-thread-title" type="text" name="title" maxlength="150" required
                                    value="{{ $threadEditHasErrors ? old('title', $thread->title) : $thread->title }}" class="community-input"
                                    @if ($errors->updateThread->has('title')) aria-invalid="true" aria-describedby="edit-thread-title-error" @endif>
                                @error('title', 'updateThread')
                                    <p id="edit-thread-title-error" class="community-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="community-field">
                                <label for="edit-thread-category" class="community-label">Category</label>
                                <select id="edit-thread-category" name="category" required class="community-select community-select--full"
                                    @if ($errors->updateThread->has('category')) aria-invalid="true" aria-describedby="edit-thread-category-error" @endif>
                                    @foreach ($categories as $category)
                                        <option value="{{ $category }}" @selected(($threadEditHasErrors ? old('category', $thread->category) : $thread->category) === $category)>{{ $category }}</option>
                                    @endforeach
                                </select>
                                @error('category', 'updateThread')
                                    <p id="edit-thread-category-error" class="community-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="community-field">
                                <label for="edit-thread-body" class="community-label">Details</label>
                                <textarea id="edit-thread-body" name="body" rows="6" maxlength="5000" required class="community-textarea"
                                    @if ($errors->updateThread->has('body')) aria-invalid="true" aria-describedby="edit-thread-body-error" @endif>{{ $threadEditHasErrors ? old('body', $thread->body) : $thread->body }}</textarea>
                                @error('body', 'updateThread')
                                    <p id="edit-thread-body-error" class="community-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="flex items-center justify-end gap-2.5">
                                <x-ui.button type="button" variant="secondary" size="sm" @click="editingThread = false">Cancel</x-ui.button>
                                <x-ui.button type="submit" variant="primary" size="sm">Save changes</x-ui.button>
                            </div>
                        </form>
                    @endcan
                </article>

                @if ($acceptedReply && ! $acceptedOnCurrentPage)
                    <section id="accepted-answer" aria-labelledby="accepted-answer-heading" class="forum-reply-card is-accepted">
                        <div class="forum-reply-card__head">
                            <h2 id="accepted-answer-heading" class="community-section-heading">Accepted solution</h2>
                            <span class="community-tag community-tag--solved">
                                <x-ui.icon name="check-circle" class="w-3.5 h-3.5" />
                                Solved
                            </span>
                        </div>
                        <div class="community-byline">
                            <span @class(['community-avatar', 'community-avatar--instructor' => $acceptedReply->isAuthorInstructor()]) aria-hidden="true">{{ $acceptedReply->authorInitials() }}</span>
                            <span class="community-author-name">{{ $acceptedReply->authorName() }}</span>
                            @if ($acceptedReply->isAuthorInstructor())
                                <span class="community-tag community-tag--instructor">Instructor</span>
                            @endif
                            <span class="community-dot" aria-hidden="true">&middot;</span>
                            <span>{{ $acceptedReply->created_at->diffForHumans() }}</span>
                        </div>
                        <div class="community-prose community-prose--compact" data-math-container>
                            {!! \App\Support\QuestionContentRenderer::communityMarkdown($acceptedReply->body, 3) !!}
                        </div>
                    </section>
                @endif

                <section aria-labelledby="replies-heading" class="flex flex-col gap-4">
                    <h2 id="replies-heading" class="community-section-heading community-meta-num">
                        {{ $replies->total() }} {{ \Illuminate\Support\Str::plural('reply', $replies->total()) }}
                    </h2>

                    @if ($replies->isNotEmpty())
                        <div class="forum-reply-list">
                            @foreach ($replies as $reply)
                                @php
                                    $isAccepted = (int) $thread->accepted_reply_id === (int) $reply->id;
                                    $isInstructor = $reply->isAuthorInstructor();
                                @endphp
                                <article id="reply-{{ $reply->ulid }}"
                                    @class(['forum-reply-card', 'is-accepted' => $isAccepted, 'is-instructor' => $isInstructor && ! $isAccepted])>
                                    @if ($isAccepted)
                                        <span id="accepted-answer" class="sr-only">Accepted solution</span>
                                    @endif

                                    <div class="forum-reply-card__head">
                                        <div class="community-byline">
                                            <span @class(['community-avatar', 'community-avatar--instructor' => $isInstructor]) aria-hidden="true">{{ $reply->authorInitials() }}</span>
                                            <span class="community-author-name">{{ $reply->authorName() }}</span>
                                            @if ($isInstructor)
                                                <span class="community-tag community-tag--instructor">Instructor</span>
                                            @endif
                                            <span class="community-dot" aria-hidden="true">&middot;</span>
                                            <span>{{ $reply->created_at->diffForHumans() }}</span>
                                            @if ($reply->wasEdited())
                                                <span class="community-dot" aria-hidden="true">&middot;</span>
                                                <span>Edited {{ $reply->updated_at->diffForHumans() }}</span>
                                            @endif
                                        </div>

                                        @if ($isAccepted)
                                            <div class="forum-reply-card__badges">
                                                <span class="community-tag community-tag--solved">
                                                    <x-ui.icon name="check-circle" class="w-3.5 h-3.5" />
                                                    Accepted solution
                                                </span>
                                            </div>
                                        @endif
                                    </div>

                                    <div x-show="editingReplyUlid !== '{{ $reply->ulid }}'" class="community-prose community-prose--compact" data-math-container>
                                        {!! \App\Support\QuestionContentRenderer::communityMarkdown($reply->body, 3) !!}
                                    </div>

                                    @can('update', $reply)
                                        <form x-show="editingReplyUlid === '{{ $reply->ulid }}'" x-cloak
                                            method="POST"
                                            action="{{ route('forum.replies.update', [$thread, $reply]) }}"
                                            class="community-form">
                                            @csrf
                                            @method('PUT')
                                            <div class="community-field">
                                                <label for="edit-reply-{{ $reply->ulid }}" class="community-label">Edit reply</label>
                                                <textarea id="edit-reply-{{ $reply->ulid }}" name="body" rows="4" maxlength="3000" required
                                                    class="community-textarea"
                                                    @if (session('editing_reply_ulid') === $reply->ulid && $errors->updateReply->has('body')) aria-invalid="true" aria-describedby="edit-reply-error-{{ $reply->ulid }}" @endif>{{ session('editing_reply_ulid') === $reply->ulid ? old('body', $reply->body) : $reply->body }}</textarea>
                                                @if (session('editing_reply_ulid') === $reply->ulid)
                                                    @error('body', 'updateReply')
                                                        <p id="edit-reply-error-{{ $reply->ulid }}" class="community-error">{{ $message }}</p>
                                                    @enderror
                                                @endif
                                            </div>
                                            <div class="flex items-center justify-end gap-2.5">
                                                <x-ui.button type="button" variant="secondary" size="sm" @click="editingReplyUlid = null">Cancel</x-ui.button>
                                                <x-ui.button type="submit" variant="primary" size="sm">Save changes</x-ui.button>
                                            </div>
                                        </form>
                                    @endcan

                                    @if ($user->can('acceptReply', $thread) || $user->can('update', $reply) || $user->can('delete', $reply))
                                        <div class="forum-reply-card__actions">
                                            @can('acceptReply', $thread)
                                                <form method="POST" action="{{ route('forum.replies.accept', [$thread, $reply]) }}">
                                                    @csrf
                                                    <x-ui.button type="submit" variant="secondary" size="sm">
                                                        <x-slot:icon><x-ui.icon name="check-circle" class="w-4 h-4" /></x-slot:icon>
                                                        {{ $isAccepted ? 'Remove solution' : 'Mark as solution' }}
                                                    </x-ui.button>
                                                </form>
                                            @endcan

                                            @can('update', $reply)
                                                <x-ui.button type="button" variant="secondary" size="sm"
                                                    @click="editingReplyUlid = editingReplyUlid === '{{ $reply->ulid }}' ? null : '{{ $reply->ulid }}'">
                                                    Edit
                                                </x-ui.button>
                                            @endcan

                                            @can('delete', $reply)
                                                <x-ui.button type="button" variant="secondary" size="sm" class="community-btn-danger-outline"
                                                    @click="deleteReplyAction = '{{ route('forum.replies.destroy', [$thread, $reply]) }}'; $dispatch('open-modal', 'modal-delete-reply')">
                                                    Delete
                                                </x-ui.button>
                                            @endcan
                                        </div>
                                    @endif
                                </article>
                            @endforeach
                        </div>

                        @if ($replies->hasPages())
                            <div>{{ $replies->links() }}</div>
                        @endif
                    @else
                        <div class="community-empty">
                            <h3 class="community-empty__title">No replies yet</h3>
                            <p class="community-empty__body">Share a clear step-by-step hint or explanation below.</p>
                        </div>
                    @endif
                </section>

                @can('reply', $thread)
                    <section class="community-paper" aria-labelledby="reply-composer-heading">
                        <h2 id="reply-composer-heading" class="community-section-heading mb-4">Add a reply</h2>
                        <form method="POST" action="{{ route('forum.replies.store', $thread) }}" class="community-form">
                            @csrf
                            <div class="community-field">
                                <label for="reply-body" class="community-label">Your answer or follow-up</label>
                                <textarea id="reply-body" name="body" rows="5" maxlength="3000" required
                                    placeholder="Explain your reasoning clearly. Use $...$ for math formulas."
                                    class="community-textarea"
                                    aria-describedby="reply-body-hint{{ $errors->storeReply->has('body') ? ' reply-body-error' : '' }}"
                                    @if ($errors->storeReply->has('body')) aria-invalid="true" @endif>{{ $replyFormHasErrors ? old('body') : '' }}</textarea>
                                <p id="reply-body-hint" class="community-hint">Supports Markdown and inline math like <code>$y = mx + b$</code>. Up to 3,000 characters.</p>
                                @error('body', 'storeReply')
                                    <p id="reply-body-error" class="community-error">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="flex justify-end">
                                <x-ui.button type="submit" variant="primary">Post reply</x-ui.button>
                            </div>
                        </form>
                    </section>
                @else
                    <div class="community-notice-bar community-notice-bar--locked">
                        <span>Replies are closed because this discussion is locked.</span>
                    </div>
                @endcan
            </div>
        </main>

        @can('delete', $thread)
            <x-ui.modal id="modal-delete-thread" title="Delete discussion?" maxWidth="sm">
                <p class="m-0 text-base text-slate-700">
                    Delete <strong>{{ $thread->title }}</strong> and all of its replies? This action cannot be undone.
                </p>
                <x-slot:footer>
                    <form method="POST" action="{{ route('forum.destroy', $thread) }}">
                        @csrf
                        @method('DELETE')
                        <x-ui.button type="submit" variant="danger" size="sm">Delete discussion</x-ui.button>
                    </form>
                    <x-ui.button type="button" variant="secondary" size="sm"
                        @click="$dispatch('close-modal', 'modal-delete-thread')">Cancel</x-ui.button>
                </x-slot:footer>
            </x-ui.modal>
        @endcan

        <x-ui.modal id="modal-delete-reply" title="Delete reply?" maxWidth="sm">
            <p class="m-0 text-base text-slate-700">
                Delete this reply permanently? This action cannot be undone.
            </p>
            <x-slot:footer>
                <form method="POST" :action="deleteReplyAction">
                    @csrf
                    @method('DELETE')
                    <x-ui.button type="submit" variant="danger" size="sm">Delete reply</x-ui.button>
                </form>
                <x-ui.button type="button" variant="secondary" size="sm"
                    @click="$dispatch('close-modal', 'modal-delete-reply')">Cancel</x-ui.button>
            </x-slot:footer>
        </x-ui.modal>
    </div>
</x-layouts.student>
