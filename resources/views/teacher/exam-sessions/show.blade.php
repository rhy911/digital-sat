@php
    $user = auth()->user();
    $joinUrl = url('/exam-join/'.$examSession->code);

    // Counted off the already-loaded roster, so the summary can never disagree
    // with the list rendered underneath it.
    $inProgressCount = $candidates->where('status', 'in_progress')->count();
    $completedCount = $candidates->where('status', 'completed')->count();
    $scored = $candidates->whereNotNull('total_score');
    $averageScore = $scored->isNotEmpty() ? round($scored->avg('total_score')) : null;

    $statusOptions = [
        'active' => 'Active',
        'paused' => 'Paused',
        'closed' => 'Closed',
    ];
@endphp

<x-layouts.student ui="product" body-class="antialiased teacher-workspace" :user="$user" title="{{ $examSession->title }}" header-type="none">
    @push('styles')
        {{-- Same trio /home loads: classroom-workspace.css owns the app shell
             (.app-shell/.shell-content), analytics.css the shared `.home*`
             dashboard vocabulary, and exam-sessions.css only what /home lacks. --}}
        @vite([
            'resources/css/classroom-workspace.css',
            'resources/css/student/analytics.css',
            'resources/css/teacher/exam-sessions.css',
        ])
    @endpush

    <div class="app-shell app-shell--no-list">
        <x-shell.icon-rail :logo-href="\App\Support\NavRail::logoHrefForUser($user)" :avatar-label="$user->initials"
            :items="\App\Support\NavRail::forUser($user, 'exam-sessions')" />

        <main class="shell-content">
            <x-ui.flash />

            <div class="home">
                <header class="home-head">
                    <div class="home-head__lead">
                        <div class="home-head__meta">
                            <a href="{{ route('teacher.exam-sessions.index') }}" class="home-link">
                                <x-ui.icon name="arrow-left" class="w-3.5 h-3.5" />
                                All exam sessions
                            </a>
                            <x-ui.status-badge
                                :status="match ($examSession->status) {
                                    'active' => 'success',
                                    'paused' => 'warning',
                                    default => 'neutral',
                                }">
                                {{ ucfirst($examSession->status) }}
                            </x-ui.status-badge>
                        </div>
                        <h1 class="home-title">{{ $examSession->title }}</h1>
                        <p class="home-subtitle">
                            {{ $examSession->test->title }}
                            @if ($examSession->expires_at)
                                &middot; {{ $examSession->isExpired() ? 'Expired' : 'Expires' }}
                                {{ $examSession->expires_at->diffForHumans() }}
                            @endif
                        </p>
                        @php
                            $examSessionAttemptCount = $examSession->userTests()->count();
                            $versionMeta = $examSession->test->versionMetadata($examSessionAttemptCount);
                        @endphp
                        @if ($versionMeta['has_newer_version'])
                            <div class="mt-3 p-3 bg-amber-50 border border-amber-200 rounded-xl flex items-center justify-between gap-3 text-sm">
                                <div class="flex items-center gap-2 text-amber-800">
                                    <x-ui.icon name="info-circle" class="w-4 h-4 text-amber-600 shrink-0" />
                                    <span>A newer version of this test is available (v{{ $versionMeta['latest_version_number'] }}). Currently using v{{ $versionMeta['version_number'] ?? 1 }}.</span>
                                </div>
                                @if ($versionMeta['can_switch_version'])
                                    <form method="POST" action="{{ route('teacher.exam-sessions.update-version', $examSession) }}" onsubmit="return confirm('This exam session will use version {{ $versionMeta['latest_version_number'] }}. No candidates have started yet. Continue?');">
                                        @csrf
                                        <input type="hidden" name="expected_version" value="{{ $versionMeta['version_number'] ?? 1 }}">
                                        <input type="hidden" name="requested_version" value="{{ $versionMeta['latest_version_number'] }}">
                                        <button type="submit" class="btn-sm-primary bg-amber-600 hover:bg-amber-700 text-white font-semibold px-3 py-1.5 rounded-lg text-sm">
                                            Update to latest version
                                        </button>
                                    </form>
                                @endif
                            </div>
                        @endif
                    </div>

                    <div class="home-head__actions">
                        <x-ui.button size="sm" variant="secondary"
                            :href="route('teacher.exam-sessions.export.csv', $examSession)">
                            <x-slot:icon><x-ui.icon name="download" class="w-4 h-4" /></x-slot:icon>
                            Export CSV
                        </x-ui.button>
                    </div>
                </header>

                <x-ui.card aria-labelledby="share-code-title">
                    <div class="exam-hero">
                        <div class="exam-hero__lead">
                            <p class="exam-hero__label" id="share-code-title">Share code</p>
                            <span class="exam-hero__code">{{ $examSession->code }}</span>
                            <span class="exam-hero__url">{{ $joinUrl }}</span>
                        </div>

                        <div class="exam-hero__actions">
                            <x-ui.button size="sm" variant="secondary" id="copyJoinLink"
                                data-join-url="{{ $joinUrl }}" data-label="Copy link">
                                <x-slot:icon><x-ui.icon name="copy" class="w-4 h-4" /></x-slot:icon>
                                <span data-copy-label>Copy link</span>
                            </x-ui.button>

                            <x-ui.button size="sm" variant="secondary" id="showQrCode">
                                <x-slot:icon><x-ui.icon name="grid-3x3-gap-fill" class="w-4 h-4" /></x-slot:icon>
                                Show QR
                            </x-ui.button>
                        </div>
                    </div>
                </x-ui.card>

                <x-ui.card :padded="false" class="home-stats" role="group" aria-label="Session at a glance">
                    <div class="home-stats__grid">
                        <div class="home-stat">
                            <span class="home-stat__label">Candidates</span>
                            <span class="home-stat__value home-num" id="candidateCount">{{ $candidates->count() }}</span>
                        </div>

                        <div class="home-stat">
                            <span class="home-stat__label">In progress</span>
                            <span class="home-stat__value home-num" id="inProgressCount">{{ $inProgressCount }}</span>
                        </div>

                        <div class="home-stat">
                            <span class="home-stat__label">Completed</span>
                            <span class="home-stat__value home-num" id="completedCount">{{ $completedCount }}</span>
                        </div>

                        <div class="home-stat">
                            <span class="home-stat__label">Average total</span>
                            <span class="home-stat__value home-num" id="averageScore">{{ $averageScore ?? '—' }}</span>
                            <span class="home-stat__note">Scored attempts only</span>
                        </div>
                    </div>
                </x-ui.card>

                <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
                    <div class="lg:col-span-8">
                        <x-ui.card stretch aria-labelledby="candidates-title">
                            <x-slot:header>
                                <div class="home-panel__headline">
                                    <h2 id="candidates-title" class="home-panel__title">Candidates</h2>
                                    <p class="home-panel__sub">Live roster and scores</p>
                                </div>
                                <span class="exam-live">
                                    <span class="exam-live__dot" aria-hidden="true"></span>
                                    Updating every 4s
                                </span>
                            </x-slot:header>

                            <div id="candidateList" aria-live="polite">
                                @include('teacher.exam-sessions.partials.candidate-rows')
                            </div>
                        </x-ui.card>
                    </div>

                    <div class="lg:col-span-4 flex flex-col gap-6">
                        <x-ui.card aria-labelledby="session-state-title">
                            <x-slot:header>
                                <div class="home-panel__headline">
                                    <h2 id="session-state-title" class="home-panel__title">Session state</h2>
                                    <p class="home-panel__sub">Applies to new joins immediately</p>
                                </div>
                            </x-slot:header>

                            {{-- Three submit buttons in one form rather than a select + onchange:
                                 the current state stays readable at a glance, and it works with
                                 JS off. Deliberately no data-confirm — app.js's confirm handler
                                 resubmits the form itself, which drops the clicked submitter and
                                 with it the status value. --}}
                            <form method="POST" action="{{ route('teacher.exam-sessions.status.update', $examSession) }}">
                                @csrf
                                @method('PUT')
                                <div class="home-switch" role="group" aria-label="Session status">
                                    @foreach ($statusOptions as $value => $label)
                                        <button type="submit" name="status" value="{{ $value }}"
                                            data-status="{{ $value }}"
                                            class="home-switch__btn exam-switch__btn {{ $examSession->status === $value ? 'is-active' : '' }}"
                                            @if ($examSession->status === $value) aria-current="true" @endif>
                                            {{ $label }}
                                        </button>
                                    @endforeach
                                </div>
                            </form>

                            <p class="home-note">
                                @switch($examSession->status)
                                    @case('active')
                                        Anyone with the code can join and start.
                                        @break
                                    @case('paused')
                                        New candidates are turned away. Anyone already taking the exam keeps
                                        going — their clock does not stop.
                                        @break
                                    @default
                                        The session is closed to new candidates.
                                @endswitch
                            </p>

                            <x-slot:footer>
                                <div class="home-panel__foot">
                                    <span>Exam clock runs server-side</span>
                                </div>
                            </x-slot:footer>
                        </x-ui.card>

                        <x-ui.card aria-labelledby="danger-zone-title" class="exam-danger-card">
                            <x-slot:header>
                                <div class="home-panel__headline">
                                    <h2 id="danger-zone-title" class="home-panel__title exam-danger-card__title">Danger zone</h2>
                                    <p class="home-panel__sub">Irreversible session removal</p>
                                </div>
                            </x-slot:header>

                            <p class="exam-danger-card__body">
                                Permanently delete this session and disable its join code. You can choose whether to
                                remove all attempts or keep completed results.
                            </p>

                            <x-ui.button type="button" size="sm" variant="danger" id="openDeleteSessionModal">
                                <x-slot:icon><x-ui.icon name="trash" class="w-4 h-4" /></x-slot:icon>
                                Delete session
                            </x-ui.button>
                        </x-ui.card>
                    </div>
                </div>
            </div>
        </main>
    </div>

    {{-- QR dialog --}}
    <div id="qrModal" class="fixed inset-0 z-50 hidden items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
        role="dialog" aria-modal="true" aria-labelledby="qrModalTitle">
        <div class="w-full max-w-sm rounded-2xl bg-white p-6 text-center shadow-xl">
            <h2 id="qrModalTitle" class="home-panel__title">Scan to join</h2>
            <p class="home-panel__sub mb-4">Point a phone or tablet camera at the code</p>

            <div class="exam-qr__frame mb-4">
                <img class="exam-qr__img"
                    src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data={{ urlencode($joinUrl) }}"
                    alt="QR code linking to {{ $joinUrl }}">
            </div>

            <p class="exam-qr__code mb-4">{{ $examSession->code }}</p>

            <x-ui.button id="closeQrCode" size="sm" variant="secondary" class="w-full">Close</x-ui.button>
        </div>
    </div>

    {{-- Delete session dialog --}}
    <div id="deleteSessionModal" class="fixed inset-0 z-50 hidden items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm"
        role="dialog" aria-modal="true" aria-labelledby="deleteSessionModalTitle" aria-describedby="deleteSessionSummary">
        <div class="w-full max-w-lg rounded-2xl bg-white p-6 shadow-xl">
            <h2 id="deleteSessionModalTitle" class="home-panel__title">Delete "{{ $examSession->title }}"?</h2>
            <p id="deleteSessionSummary" class="home-panel__sub mt-1"></p>

            <div id="deleteSessionActiveWarning" class="exam-delete-alert mt-4 hidden" role="alert"></div>

            <form id="deleteSessionForm" method="POST" action="{{ route('teacher.exam-sessions.destroy', $examSession) }}" class="mt-4">
                @csrf
                @method('DELETE')

                <input type="hidden" id="deleteSessionDirectPolicy" name="attempt_policy" value="delete_all"
                    @disabled($completedCount > 0)>

                <fieldset id="deleteSessionPolicyGroup" class="exam-delete-options{{ $completedCount === 0 ? ' hidden' : '' }}">
                    <legend class="sr-only">Choose what happens to saved attempts</legend>

                    <label class="exam-delete-option">
                        <input type="radio" name="attempt_policy" value="delete_all" @disabled($completedCount === 0)>
                        <span class="exam-delete-option__body">
                            <span class="exam-delete-option__title">Delete session and all attempts</span>
                            <span class="exam-delete-option__desc">
                                Permanently deletes all <span data-delete-total>{{ $candidates->count() }}</span>
                                attempt(s) (<span data-delete-completed>{{ $completedCount }}</span> completed,
                                <span data-delete-incomplete>{{ max(0, $candidates->count() - $completedCount) }}</span> incomplete),
                                including all answers and score history.
                            </span>
                        </span>
                    </label>

                    <label class="exam-delete-option">
                        <input type="radio" name="attempt_policy" value="keep_completed" @disabled($completedCount === 0)>
                        <span class="exam-delete-option__body">
                            <span class="exam-delete-option__title">Delete session, keep completed attempts</span>
                            <span class="exam-delete-option__desc">
                                Keeps <span data-delete-completed>{{ $completedCount }}</span> completed attempt(s)
                                with candidates (they will no longer appear in Exam Sessions) and permanently deletes
                                <span data-delete-incomplete>{{ max(0, $candidates->count() - $completedCount) }}</span> incomplete attempt(s).
                            </span>
                        </span>
                    </label>
                </fieldset>

                <div class="mt-5 flex items-center justify-end gap-2">
                    <x-ui.button type="button" size="sm" variant="secondary" id="cancelDeleteSession">Cancel</x-ui.button>
                    <x-ui.button type="submit" size="sm" variant="danger" id="confirmDeleteSessionBtn" :disabled="$completedCount > 0">
                        Delete permanently
                    </x-ui.button>
                </div>
            </form>
        </div>
    </div>

    <script>
        (function () {
            const liveStatusUrl = @json(route('teacher.exam-sessions.live-status', $examSession));
            const sessionCode = @json($examSession->code);
            const list = document.getElementById('candidateList');
            const qrModal = document.getElementById('qrModal');
            const deleteModal = document.getElementById('deleteSessionModal');
            const copyBtn = document.getElementById('copyJoinLink');

            // --- Copy link -------------------------------------------------
            // navigator.clipboard only exists in a secure context (HTTPS or
            // localhost). Local dev runs on http://digital-sat.test, which is
            // neither, so the API is undefined there and the promise path throws
            // before it ever copies — hence the execCommand fallback, which
            // works on plain HTTP.
            async function copyText(text) {
                if (navigator.clipboard?.writeText) {
                    try {
                        await navigator.clipboard.writeText(text);
                        return true;
                    } catch {
                        // Fall through: permission denied, or a browser that
                        // exposes the API but refuses it on this origin.
                    }
                }

                const scratch = document.createElement('textarea');
                scratch.value = text;
                scratch.setAttribute('readonly', '');
                // Off-screen rather than display:none — execCommand('copy')
                // needs the node to be selectable.
                scratch.style.position = 'fixed';
                scratch.style.top = '-9999px';
                document.body.appendChild(scratch);
                scratch.select();

                let ok = false;
                try {
                    ok = document.execCommand('copy');
                } catch {
                    ok = false;
                }

                scratch.remove();

                return ok;
            }

            copyBtn?.addEventListener('click', async () => {
                const label = copyBtn.querySelector('[data-copy-label]');
                const copied = await copyText(copyBtn.dataset.joinUrl);

                label.textContent = copied ? 'Copied' : 'Copy failed';
                setTimeout(() => { label.textContent = copyBtn.dataset.label; }, 2000);
            });

            // --- QR dialog -------------------------------------------------
            const openQr = () => qrModal.classList.replace('hidden', 'flex');
            const closeQr = () => qrModal.classList.replace('flex', 'hidden');

            document.getElementById('showQrCode')?.addEventListener('click', openQr);
            document.getElementById('closeQrCode')?.addEventListener('click', closeQr);
            qrModal?.addEventListener('click', (event) => {
                if (event.target === qrModal) closeQr();
            });

            // --- Delete session dialog -------------------------------------
            const openDeleteBtn = document.getElementById('openDeleteSessionModal');
            const cancelDeleteBtn = document.getElementById('cancelDeleteSession');
            const deleteForm = document.getElementById('deleteSessionForm');
            const deleteSummary = document.getElementById('deleteSessionSummary');
            const deleteActiveWarning = document.getElementById('deleteSessionActiveWarning');
            const directPolicyInput = document.getElementById('deleteSessionDirectPolicy');
            const policyGroup = document.getElementById('deleteSessionPolicyGroup');
            const confirmDeleteBtn = document.getElementById('confirmDeleteSessionBtn');
            const policyRadios = Array.from(deleteForm?.querySelectorAll('input[type="radio"][name="attempt_policy"]') ?? []);

            const readInt = (id) => {
                const parsed = Number.parseInt(document.getElementById(id)?.textContent ?? '', 10);
                return Number.isNaN(parsed) ? 0 : Math.max(0, parsed);
            };

            const syncDeleteModal = ({ preserveSelection = false } = {}) => {
                if (!deleteModal) return 0;

                const total = readInt('candidateCount');
                const inProgress = readInt('inProgressCount');
                const completed = readInt('completedCount');
                const incomplete = Math.max(0, total - completed);
                const hasCompleted = completed > 0;
                const wasDirectMode = policyGroup?.classList.contains('hidden') ?? true;

                deleteModal.querySelectorAll('[data-delete-total]').forEach((el) => { el.textContent = String(total); });
                deleteModal.querySelectorAll('[data-delete-completed]').forEach((el) => { el.textContent = String(completed); });
                deleteModal.querySelectorAll('[data-delete-incomplete]').forEach((el) => { el.textContent = String(incomplete); });

                if (deleteSummary) {
                    const detail = hasCompleted
                        ? `Choose how to handle the ${total} saved ${total === 1 ? 'attempt' : 'attempts'} below.`
                        : (total > 0
                            ? `All ${total} ${total === 1 ? 'attempt' : 'attempts'} will be permanently deleted.`
                            : 'No candidates have joined yet.');
                    deleteSummary.textContent = `This permanently removes the session and immediately disables code ${sessionCode}. ${detail}`;
                }

                if (deleteActiveWarning) {
                    deleteActiveWarning.textContent = inProgress > 0
                        ? `${inProgress} ${inProgress === 1 ? 'candidate' : 'candidates'} currently in progress will be disconnected immediately.`
                        : '';
                    deleteActiveWarning.classList.toggle('hidden', inProgress === 0);
                }

                policyGroup?.classList.toggle('hidden', !hasCompleted);
                const resetRadios = !preserveSelection || !hasCompleted || (wasDirectMode && hasCompleted);
                policyRadios.forEach((radio) => {
                    if (resetRadios) radio.checked = false;
                    radio.disabled = !hasCompleted;
                });
                if (directPolicyInput) directPolicyInput.disabled = hasCompleted;
                if (confirmDeleteBtn) {
                    confirmDeleteBtn.disabled = hasCompleted && !policyRadios.some((r) => r.checked);
                    if (confirmDeleteBtn.disabled && document.activeElement === confirmDeleteBtn) {
                        policyRadios[0]?.focus();
                    }
                }

                return completed;
            };

            const openDeleteModal = () => {
                if (!deleteModal) return;
                const completed = syncDeleteModal();
                deleteModal.classList.replace('hidden', 'flex');
                (completed > 0 ? policyRadios[0] : cancelDeleteBtn)?.focus();
            };

            const closeDeleteModal = () => {
                if (!deleteModal || !deleteModal.classList.contains('flex')) return;
                deleteModal.classList.replace('flex', 'hidden');
                openDeleteBtn?.focus();
            };

            openDeleteBtn?.addEventListener('click', openDeleteModal);
            cancelDeleteBtn?.addEventListener('click', closeDeleteModal);
            deleteModal?.addEventListener('click', (event) => {
                if (event.target === deleteModal) closeDeleteModal();
            });
            policyRadios.forEach((radio) => {
                radio.addEventListener('change', () => {
                    if (confirmDeleteBtn) confirmDeleteBtn.disabled = false;
                });
            });
            deleteForm?.addEventListener('submit', () => {
                if (confirmDeleteBtn) confirmDeleteBtn.disabled = true;
            });

            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    if (qrModal?.classList.contains('flex')) closeQr();
                    if (deleteModal?.classList.contains('flex')) closeDeleteModal();
                    return;
                }

                if (event.key === 'Tab' && deleteModal?.classList.contains('flex')) {
                    const focusables = Array.from(
                        deleteModal.querySelectorAll('button:not([disabled]), input:not([disabled]):not([type="hidden"]), [href], [tabindex]:not([tabindex="-1"])')
                    ).filter((el) => el.offsetParent !== null);
                    if (focusables.length === 0) return;

                    const first = focusables[0];
                    const last = focusables[focusables.length - 1];
                    if (event.shiftKey && (document.activeElement === first || !deleteModal.contains(document.activeElement))) {
                        event.preventDefault();
                        last.focus();
                    } else if (!event.shiftKey && (document.activeElement === last || !deleteModal.contains(document.activeElement))) {
                        event.preventDefault();
                        first.focus();
                    }
                }
            });

            // --- Live roster -----------------------------------------------
            // The server ships rendered HTML from the same Blade partial used on
            // first paint, so the polled roster can never drift from it.
            const setText = (id, value) => {
                const el = document.getElementById(id);
                if (el) el.textContent = value;
            };

            async function pollLiveStatus() {
                try {
                    const res = await fetch(liveStatusUrl, { headers: { Accept: 'application/json' } });
                    if (!res.ok) return;

                    const data = await res.json();

                    setText('candidateCount', data.candidate_count);
                    setText('inProgressCount', data.in_progress_count);
                    setText('completedCount', data.completed_count);
                    setText('averageScore', data.average_score ?? '—');

                    if (deleteModal?.classList.contains('flex')) {
                        syncDeleteModal({ preserveSelection: true });
                    }

                    // Replacing the roster destroys and rebuilds every row, which
                    // would close an Actions menu the teacher is mid-way through
                    // using. The counters above still refresh; only the list
                    // holds until the menu is dismissed.
                    if (list?.querySelector('[data-menu-open="true"]')) {
                        return;
                    }

                    if (list && typeof data.html === 'string') {
                        list.innerHTML = data.html;
                    }
                } catch (error) {
                    // A dropped poll is not worth interrupting the teacher over;
                    // the next tick recovers on its own.
                    console.error('Live status polling failed:', error);
                }
            }

            setInterval(pollLiveStatus, 4000);
        })();
    </script>
</x-layouts.student>
