@php
    $cardSlot = $slot ?? 'group';
    $sections = $test->sections;
    $modules = $sections->flatMap->modules->unique('id');
    $isFullLengthTest = in_array(
        $test->test_type,
        [\App\Models\Test::TYPE_FULL, \App\Models\Test::TYPE_ADAPTIVE_FULL],
        true,
    );
    $duration = $isFullLengthTest
        ? (2 * \App\Models\Module::RW_DURATION) + (2 * \App\Models\Module::MATH_DURATION)
        : ($test->total_duration_minutes ?: $sections->sum(
            fn($section) => $section->modules
                ->unique('module_number')
                ->sum('duration_minutes'),
        ));

    $inProgressAttempt = $test->userTests->firstWhere('status', 'in_progress');
    $latestCompletedAttempt = $test->userTests->firstWhere('status', 'completed');
    $cardMergeState = $mergeStatesByTestId[$test->id] ?? null;
    $requiresMerge = ! empty($cardMergeState['requires_merge']);
    $hasFreshRw = ! empty($cardMergeState['has_fresh_rw']);
    $hasFreshMath = ! empty($cardMergeState['has_fresh_math']);
    $hasPartialSection = ! empty($cardMergeState['supports_section_practice']) && ! $requiresMerge && ($hasFreshRw xor $hasFreshMath);
    $partialSectionText = null;
    if ($hasPartialSection) {
        $doneCandidate = $hasFreshRw
            ? ($cardMergeState['rw_candidates'][0] ?? null)
            : ($cardMergeState['math_candidates'][0] ?? null);
        $donePrefix = $hasFreshRw ? 'R&W' : 'Math';
        $nextPrefix = $hasFreshRw ? 'Math' : 'R&W';
        $doneScoreLabel = isset($doneCandidate['score']) && $doneCandidate['score'] !== null
            ? $donePrefix.' '.$doneCandidate['score']
            : $donePrefix.' done';
        $partialSectionText = $doneScoreLabel.' · '.$nextPrefix.' remaining';
    }
    $isRetake = !$inProgressAttempt && !$requiresMerge && !$hasPartialSection && $latestCompletedAttempt;
    $isFeatured = $test->isLibraryFeatured();
    $category = trim((string) ($test->libraryCategory() ?? ''));
    $isHiddenFromPublic = ! $test->is_public;
    $hideInInitialView = $isAdmin && $isHiddenFromPublic;
    $typeLockReason = $typeLockReasons[$test->id] ?? null;
    $uploadedAt = $isAdmin ? $test->libraryUploadedAt() : null;
    $titleDomId = "test-card-{$cardSlot}-{$test->id}-title";
    $commerceEntry = ($commerceByTestId ?? [])[$test->id] ?? null;
    $commercialOffer = $commerceEntry['offer'] ?? null;
    $commercialState = $commerceEntry['state'] ?? null;
    $commerceBadge = null;
    if ($commercialOffer && $commercialState) {
        $commerceBadge = match (true) {
            $commercialOffer->is_free => ['label' => 'Free', 'class' => 'library-pill--category'],
            $commercialState['unlimited'] => ['label' => 'Owned', 'class' => 'library-pill--category'],
            $commercialState['has_pass'] => ['label' => '1 pass ready', 'class' => 'library-pill--featured'],
            default => ['label' => 'Store', 'class' => 'library-pill--hidden'],
        };
    }
@endphp
<article
    class="index-card test-index-card {{ $inProgressAttempt ? 'is-in-progress' : '' }} {{ $isFeatured ? 'is-featured' : '' }} {{ $isHiddenFromPublic ? 'is-hidden-test' : '' }}"
    data-library-card="1"
    data-card-slot="{{ $cardSlot }}"
    data-test-id="{{ $test->id }}"
    data-title="{{ $test->title }}"
    data-description="{{ $test->description ?? '' }}"
    data-test-type="{{ $test->test_type }}"
    data-category="{{ $category }}"
    data-composition='@json(($testCompositions ?? [])[$test->id] ?? null)'
    data-is-featured="{{ $isFeatured ? '1' : '0' }}"
    data-is-public="{{ $test->is_public ? '1' : '0' }}"
    data-in-progress="{{ $inProgressAttempt ? '1' : '0' }}"
    data-completed="{{ $latestCompletedAttempt ? '1' : '0' }}"
    data-can-edit-test-type="{{ $typeLockReason === null ? '1' : '0' }}"
    data-test-type-lock-reason="{{ $typeLockReason ?? '' }}"
    @if ($isAdmin)
        data-uploaded-at="{{ $uploadedAt?->getTimestamp() ?? 0 }}"
    @endif
    aria-labelledby="{{ $titleDomId }}"
    @if ($hideInInitialView) hidden @endif>
    <div class="library-card-badges" @if (! $isFeatured && $category === '' && ! $isHiddenFromPublic && ! $commerceBadge) hidden @endif>
        @if ($isFeatured)
            <span class="library-pill library-pill--featured">Featured</span>
        @endif
        @if ($category !== '')
            <span class="library-pill library-pill--category">{{ $category }}</span>
        @endif
        @if ($commerceBadge)
            <span class="library-pill {{ $commerceBadge['class'] }}">{{ $commerceBadge['label'] }}</span>
        @endif
        @if ($isHiddenFromPublic)
            <span class="library-pill library-pill--hidden">Hidden</span>
        @endif
    </div>
    <div class="test-card-top">
        <span class="type-tag">{{ $test->test_type ? \Illuminate\Support\Str::headline($test->test_type) : 'Full-length' }}</span>
        @if ($inProgressAttempt)
            <span class="status-pill pending"><span class="d"></span>In Progress</span>
        @elseif ($requiresMerge)
            <span class="status-pill pending"><span class="d"></span>Ready to Merge</span>
        @elseif ($hasPartialSection)
            <span class="status-pill pending"><span class="d"></span>1/2 Sections</span>
        @elseif($latestCompletedAttempt)
            <span class="status-pill ok"><span class="d"></span>Completed</span>
        @else
            <span class="status-pill new"><span class="d"></span>New</span>
        @endif
    </div>
    <div class="card-title" id="{{ $titleDomId }}">{{ $test->title }}</div>
    @if ($test->description)
        <p class="test-card-desc">{{ \Illuminate\Support\Str::limit($test->description, 140) }}</p>
    @else
        <p class="test-card-desc">Complete a scored digital SAT practice session and review your results afterward.</p>
    @endif

    <div class="test-card-meta-flat">
        <span>{{ $duration ?: '--' }} min</span>
        <span class="dot-sep" aria-hidden="true">&bull;</span>
        <span>{{ $sections->count() ?: '--' }} sections</span>
        <span class="dot-sep" aria-hidden="true">&bull;</span>
        <span>{{ $modules->count() ?: '--' }} modules</span>
        @if ($partialSectionText)
            <span class="dot-sep" aria-hidden="true">&bull;</span>
            <span class="library-partial-hint">{{ $partialSectionText }}</span>
        @elseif ($latestCompletedAttempt?->total_score !== null)
            <span class="dot-sep" aria-hidden="true">&bull;</span>
            <span>Best {{ $latestCompletedAttempt->total_score }}</span>
        @endif
    </div>

    <div class="test-card-action">
        @if ($commercialState && !$commercialState['unlimited'] && !$commercialState['has_pass'] && !$inProgressAttempt && !$requiresMerge)
            @php($fromTokens = $isFullLengthTest ? min($commercialState['lifetime_tokens'], $commercialState['attempt_tokens']) : $commercialState['lifetime_tokens'])
            <a href="{{ route('commerce.store') }}#offer-{{ $commercialOffer->id }}" class="library-btn-primary">Choose access · from {{ $fromTokens }} tokens</a>
        @else
        <button type="button" class="library-btn-primary {{ $isRetake ? 'library-btn-primary--retake' : '' }}" data-test-id="{{ $test->id }}"
            @if ($inProgressAttempt?->attempt_type === 'section' && $inProgressAttempt->section_type) data-section-type="{{ $inProgressAttempt->section_type }}" @endif>
            @if ($inProgressAttempt)
                Resume practice
            @elseif ($requiresMerge)
                Merge sections
            @elseif ($hasPartialSection)
                Continue {{ $hasFreshRw ? 'Math' : 'R&W' }}
            @elseif($isRetake)
                Retake test
            @else
                Start practice
            @endif
        </button>
        @endif
    </div>

    @if ($isAdmin)
        <div class="library-card-admin-bar" hidden>
            @if ($uploadedAt)
                <div class="library-card-admin-meta">Added {{ $uploadedAt->format('M j, Y') }}</div>
            @endif
            <div class="library-card-admin-group">
                <label class="library-select-wrap" title="Select for bulk action">
                    <input type="checkbox" class="library-card-select" data-action="select-card" aria-label="Select {{ $test->title }}">
                </label>
                <span class="library-drag-handle" aria-hidden="true" title="Drag card to reorder or move between groups">&#8942;&#8942;</span>
                <span class="library-pos-badge">#{{ $position }}</span>
                <button type="button" class="library-admin-btn" data-action="move-up" aria-label="Move {{ $test->title }} up" title="Move up">&uarr;</button>
                <button type="button" class="library-admin-btn" data-action="move-down" aria-label="Move {{ $test->title }} down" title="Move down">&darr;</button>
            </div>
            <div class="library-card-admin-group">
                <button type="button" class="library-admin-btn {{ $isFeatured ? 'is-active' : '' }}" data-action="toggle-featured" aria-pressed="{{ $isFeatured ? 'true' : 'false' }}">
                    {{ $isFeatured ? 'Featured' : 'Feature' }}
                </button>
                <button type="button" class="library-admin-btn" data-action="toggle-public" aria-pressed="{{ $test->is_public ? 'true' : 'false' }}" aria-label="{{ $test->is_public ? "Hide {$test->title} from public" : "Show {$test->title} to public" }}">
                    {{ $test->is_public ? 'Hide' : 'Show' }}
                </button>
                <button type="button" class="library-admin-btn" data-action="quick-edit" aria-label="Quick edit {{ $test->title }}">
                    Edit
                </button>
            </div>
        </div>
    @endif
</article>
