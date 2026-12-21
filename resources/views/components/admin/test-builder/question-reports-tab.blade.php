<div x-show="activeTab === 'question-reports'" id="question-reports" role="tabpanel" aria-labelledby="question-reports-tab"
    :aria-hidden="activeTab === 'question-reports' ? 'false' : 'true'" :class="{ 'active': activeTab === 'question-reports' }"
    class="tab-pane" style="display: none;">
    <div class="grid gap-5">
        <section class="flex flex-wrap items-center justify-between gap-4 rounded-2xl border border-[var(--ds-border-default)] bg-[var(--ds-surface)] p-5" aria-labelledby="questionReportsTitle">
            <div class="min-w-0">
                <h2 id="questionReportsTitle" class="m-0 text-xl font-extrabold text-[var(--ds-text-primary)]">Question reports</h2>
                <p class="m-0 mt-1 text-sm text-[var(--ds-text-secondary)]">Private issue reports submitted by students from score reports and practice drills.</p>
            </div>
            <x-ui.button type="button" variant="secondary" size="sm" id="questionReportsRefreshBtn">Refresh</x-ui.button>
        </section>

        <div class="filter-tabs" role="group" aria-label="Report status">
            @foreach(['open' => 'Open', 'resolved' => 'Resolved', 'dismissed' => 'Dismissed'] as $s => $label)
                <button type="button" class="filter-tab{{ $loop->first ? ' is-active' : '' }}" data-qr-status="{{ $s }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">
                    <span>{{ $label }}</span>
                    <span class="filter-tab__count" data-qr-count="{{ $s }}">0</span>
                </button>
            @endforeach
        </div>

        <p id="questionReportsError" role="alert" class="m-0 rounded-xl border border-[var(--ds-danger)] bg-[var(--ds-danger-soft)] px-4 py-3 text-sm font-medium text-[var(--ds-danger-text)] empty:hidden"></p>
        <div id="questionReportsLoading" class="rounded-2xl border border-[var(--ds-border-default)] bg-[var(--ds-surface)] p-6 text-sm text-[var(--ds-text-secondary)]">Loading question reports…</div>
        <div id="questionReportsEmpty" hidden class="rounded-2xl border border-[var(--ds-border-default)] bg-[var(--ds-surface)] p-8 text-center">
            <h3 class="m-0 text-base font-bold text-[var(--ds-text-primary)]">No reports in this queue</h3>
            <p class="m-0 mt-1 text-sm text-[var(--ds-text-secondary)]">Student-reported typos, display problems, and answer questions will appear here.</p>
        </div>
        <div id="questionReportsList" class="grid gap-3" aria-live="polite"></div>
    </div>
</div>
