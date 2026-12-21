@props(['idPrefix' => 'reportIssue'])
<div id="{{ $idPrefix }}Panel" hidden data-endpoint="{{ route('student.question-reports.store') }}" class="mt-4 rounded-xl border border-[var(--ds-border-default)] bg-[var(--ds-surface-muted)] p-4">
    <div class="mb-2 flex items-start justify-between gap-2">
        <div>
            <p class="m-0 text-sm font-bold text-[var(--ds-text-primary)]">Report a question issue</p>
            <p class="m-0 text-sm text-[var(--ds-text-secondary)]">Sent privately to our content team — never posted publicly.</p>
        </div>
        <button type="button" id="{{ $idPrefix }}CancelBtn" class="text-sm font-semibold text-[var(--ds-text-secondary)] underline-offset-2 hover:underline">Cancel</button>
    </div>
    <div class="grid gap-3">
        <label class="grid gap-1 text-sm font-semibold text-[var(--ds-text-primary)]">
            <span>Issue category</span>
            <select id="{{ $idPrefix }}Category" class="w-full rounded-lg border border-[var(--ds-border-strong)] bg-[var(--ds-surface)] px-3 py-2 text-base font-normal text-[var(--ds-text-primary)]">
                @foreach(\App\Models\QuestionReport::CATEGORY_LABELS as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label class="grid gap-1 text-sm font-semibold text-[var(--ds-text-primary)]">
            <span>Details <span class="font-normal text-[var(--ds-text-secondary)]">(optional, max 300 characters)</span></span>
            <textarea id="{{ $idPrefix }}Note" rows="2" maxlength="300" placeholder="Briefly describe the typo, display issue, or answer question…" class="w-full rounded-lg border border-[var(--ds-border-strong)] bg-[var(--ds-surface)] px-3 py-2 text-base font-normal text-[var(--ds-text-primary)]"></textarea>
        </label>
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.button type="button" size="sm" id="{{ $idPrefix }}SubmitBtn">Send private report</x-ui.button>
            <p id="{{ $idPrefix }}Status" role="status" aria-live="polite" class="m-0 text-sm font-medium text-[var(--ds-text-secondary)] empty:hidden"></p>
        </div>
    </div>
</div>
