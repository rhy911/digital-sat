<template id="builderBlockTemplate">
    <div class="dash-panel overflow-hidden mb-6 builder-block" data-index="{INDEX}">
        <div class="px-5 py-3 bg-slate-50 border-b border-slate-200 flex justify-between items-center">
            <span class="text-sm font-bold text-slate-800 flex items-center gap-2 builder-block-title">
                <x-ui.icon name="question-circle" class="w-4 h-4 text-brand" /> Question #{DISPLAY_INDEX}
            </span>
            <button type="button"
                class="px-2.5 py-1 text-sm border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-700 font-bold rounded-lg remove-block-btn"
                aria-label="Remove question card">
                Remove
            </button>
        </div>
        <div class="p-5 space-y-5">
            <!-- R&W Passage (Hidden by default, shown if module is R&W) -->
            <div class="builder-passage-container hidden">
                <label for="passage_{INDEX}" class="block text-sm font-bold text-slate-600 tracking-wider uppercase mb-2">Passage (Reading &
                    Writing only)</label>
                <textarea
                    class="w-full px-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-white text-slate-800 placeholder-slate-400 focus:border-brand focus:ring-4 focus:ring-brand/10 outline-none builder-passage"
                    rows="3" placeholder="Enter passage text..."></textarea>
            </div>

            <div>
                <label for="stem_{INDEX}" class="block text-sm font-bold text-slate-600 tracking-wider uppercase mb-2">Question Stem <span
                        class="text-rose-500">*</span></label>
                <textarea
                    class="w-full px-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-white text-slate-800 placeholder-slate-400 focus:border-brand focus:ring-4 focus:ring-brand/10 outline-none builder-stem"
                    rows="2" placeholder="e.g. What is the value of x?" required></textarea>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-12 gap-4 items-end">
                <div class="md:col-span-4">
                    <label for="builder_domain_{INDEX}" class="block text-sm font-bold text-slate-600 tracking-wider uppercase mb-2">Domain
                        (Optional)</label>
                    <select id="builder_domain_{INDEX}"
                        class="w-full px-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-white text-slate-800 focus:border-brand focus:ring-4 focus:ring-brand/10 outline-none appearance-none bg-no-repeat bg-[right_1rem_center] bg-[length:1em_1em] builder-domain"
                        style="background-image: url('data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 fill=%22none%22 viewBox=%220 0 24 24%22 stroke=%22%2394a3b8%22 stroke-width=%222%22%3E%3Cpath stroke-linecap=%22round%22 stroke-linejoin=%22round%22 d=%22M19 9l-7 7-7-7%22 /%3E%3C/svg%3E')">
                        <option value="">Select domain...</option>
                    </select>
                </div>
                <div class="md:col-span-4">
                    <label for="builder_subdomain_{INDEX}" class="block text-sm font-bold text-slate-600 tracking-wider uppercase mb-2">Subdomain</label>
                    <select id="builder_subdomain_{INDEX}"
                        class="w-full px-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-white text-slate-800 focus:border-brand focus:ring-4 focus:ring-brand/10 outline-none appearance-none bg-no-repeat bg-[right_1rem_center] bg-[length:1em_1em] builder-subdomain"
                        style="background-image: url('data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 fill=%22none%22 viewBox=%220 0 24 24%22 stroke=%22%2394a3b8%22 stroke-width=%222%22%3E%3Cpath stroke-linecap=%22round%22 stroke-linejoin=%22round%22 d=%22M19 9l-7 7-7-7%22 /%3E%3C/svg%3E')">
                        <option value="">Select subdomain...</option>
                    </select>
                </div>
                <div class="md:col-span-2">
                    <label for="builder_difficulty_{INDEX}" class="block text-sm font-bold text-slate-600 tracking-wider uppercase mb-2">Difficulty</label>
                    <select id="builder_difficulty_{INDEX}"
                        class="w-full px-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-white text-slate-800 focus:border-brand focus:ring-4 focus:ring-brand/10 outline-none appearance-none bg-no-repeat bg-[right_1rem_center] bg-[length:1em_1em] builder-difficulty"
                        style="background-image: url('data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 fill=%22none%22 viewBox=%220 0 24 24%22 stroke=%22%2394a3b8%22 stroke-width=%222%22%3E%3Cpath stroke-linecap=%22round%22 stroke-linejoin=%22round%22 d=%22M19 9l-7 7-7-7%22 /%3E%3C/svg%3E')">
                        <option value="">Select...</option>
                        <option value="easy">Easy</option>
                        <option value="medium">Medium</option>
                        <option value="hard">Hard</option>
                    </select>
                </div>
                <div class="md:col-span-2 pb-2.5">
                    <label class="flex items-center gap-2 cursor-pointer text-sm font-semibold text-slate-700">
                        <input type="checkbox" class="w-4 h-4 text-brand border-slate-300 rounded builder-is-pretest">
                        <span>Pretest?</span>
                    </label>
                </div>
            </div>

            <div>
                <span class="block text-sm font-bold text-slate-600 tracking-wider uppercase mb-2">Question
                    Format</span>
                <div class="flex rounded-xl overflow-hidden border border-slate-200 p-1 bg-slate-50 gap-1"
                    role="radiogroup" aria-label="Question format">
                    <div class="flex-1">
                        <input type="radio" class="sr-only peer builder-format-radio builder-format-mcq"
                            name="format_{INDEX}" id="format_mcq_{INDEX}" autocomplete="off" checked
                            value="multiple_choice" role="radio" aria-checked="true">
                        <label
                            class="flex items-center justify-center gap-1.5 px-3 py-2 text-sm font-bold text-slate-600 rounded-lg cursor-pointer hover:bg-slate-100 peer-checked:bg-white peer-checked:text-brand peer-checked:shadow-sm"
                            for="format_mcq_{INDEX}">
                            <x-ui.icon name="list-ol" class="w-4 h-4" /> Multiple Choice (MCQ)
                        </label>
                    </div>
                    <div class="flex-1">
                        <input type="radio" class="sr-only peer builder-format-radio builder-format-spr"
                            name="format_{INDEX}" id="format_spr_{INDEX}" autocomplete="off"
                            value="student_produced_response" role="radio" aria-checked="false">
                        <label
                            class="flex items-center justify-center gap-1.5 px-3 py-2 text-sm font-bold text-slate-600 rounded-lg cursor-pointer hover:bg-slate-100 peer-checked:bg-white peer-checked:text-brand peer-checked:shadow-sm"
                            for="format_spr_{INDEX}">
                            <x-ui.icon name="pencil-square" class="w-4 h-4" /> Student Produced Response (SPR)
                        </label>
                    </div>
                </div>
            </div>

            <div class="border-t border-slate-200 pt-4">
                <!-- MCQ Container -->
                <div class="builder-mcq-container space-y-3">
                    <h6
                        class="text-sm font-bold text-brand uppercase tracking-wider flex items-center gap-1.5 mb-3">
                        <x-ui.icon name="list-stars" class="w-4 h-4" /> MCQ Choices (Mark correct one)</h6>
                    <div class="builder-choices-container space-y-2.5">
                        <!-- 4 choices -->
                        @foreach (['A', 'B', 'C', 'D'] as $choiceLabel)
                            <div class="flex rounded-xl overflow-hidden border border-slate-200">
                                <div
                                    class="bg-slate-50 border-r border-slate-200 px-3.5 flex items-center gap-2.5 shrink-0">
                                    <input
                                        class="w-4 h-4 text-brand border-slate-200 bg-white focus:ring-brand focus:ring-offset-white builder-correct-radio"
                                        type="radio" name="correct_{INDEX}" value="{{ $choiceLabel }}"
                                        aria-label="Mark option {{ $choiceLabel }} as correct"
                                        @if ($choiceLabel === 'A') checked @endif>
                                    <span class="text-sm font-bold text-slate-600">{{ $choiceLabel }}</span>
                                </div>
                                <input type="text"
                                    class="w-full px-4 py-2.5 text-sm text-slate-800 bg-white placeholder-slate-400 focus:border-brand focus:ring-4 focus:ring-brand/10 outline-none builder-choice-content"
                                    data-label="{{ $choiceLabel }}" placeholder="Option {{ $choiceLabel }} content"
                                    aria-label="Option {{ $choiceLabel }} content"
                                    required>
                            </div>
                        @endforeach
                    </div>
                </div>

                <!-- SPR Container -->
                <div class="builder-spr-container hidden space-y-2">
                    <h6
                        class="text-sm font-bold text-brand uppercase tracking-wider flex items-center gap-1.5 mb-3">
                        <x-ui.icon name="check-all" class="w-4 h-4" /> SPR Accepted Answers <span class="text-rose-500">*</span></h6>
                    <input type="text"
                        class="w-full px-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-white text-slate-800 placeholder-slate-400 focus:border-brand focus:ring-4 focus:ring-brand/10 outline-none builder-spr-answers"
                        aria-label="SPR accepted answers"
                        placeholder="e.g. 3|3.0 (separate multiple answers with | or ;)">
                    <div class="text-sm text-slate-500 mt-2 flex items-center gap-1.5 font-medium"><x-ui.icon name="info-circle"
                            class="w-4 h-4" /> Use | or ; to specify multiple accepted formats (e.g. decimal
                        and fraction).</div>
                </div>
            </div>

            <div class="border-t border-slate-200 pt-4">
                <label for="builder_explanation_{INDEX}" class="block text-sm font-bold text-slate-600 tracking-wider uppercase mb-2">Explanation
                    (Optional)</label>
                <textarea id="builder_explanation_{INDEX}"
                    class="w-full px-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-white text-slate-800 placeholder-slate-400 focus:border-brand focus:ring-4 focus:ring-brand/10 outline-none builder-explanation"
                    rows="2" placeholder="Why is this answer correct?"></textarea>
            </div>

            <details class="border border-slate-200 rounded-xl p-3 bg-slate-50/70 builder-advanced-details">
                <summary class="cursor-pointer text-sm font-bold uppercase tracking-wider text-slate-600 select-none">
                    Advanced Metadata, IRT &amp; Choice Rationales
                </summary>
                <div class="mt-3 space-y-3">
                    <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                        <div class="md:col-span-4">
                            <label for="builder_spr_hint_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">SPR Hint</label>
                            <input id="builder_spr_hint_{INDEX}" type="text" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-spr-hint" placeholder="Optional hint">
                        </div>
                        <div class="md:col-span-2">
                            <label for="builder_expected_time_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">Time (s)</label>
                            <input id="builder_expected_time_{INDEX}" type="number" min="0" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-expected-time" placeholder="60">
                        </div>
                        <div class="md:col-span-3">
                            <label for="builder_external_id_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">External ID</label>
                            <input id="builder_external_id_{INDEX}" type="text" maxlength="100" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-external-id" placeholder="e.g. RW-01">
                        </div>
                        <div class="md:col-span-3 pb-1.5">
                            <label class="flex items-center gap-2 cursor-pointer text-sm font-semibold text-slate-700">
                                <input type="checkbox" class="w-4 h-4 text-brand border-slate-300 rounded builder-calculator-allowed" checked>
                                <span>Calculator Allowed</span>
                            </label>
                        </div>
                    </div>
                    <div class="grid grid-cols-3 gap-3">
                        <div>
                            <label for="builder_irt_a_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">IRT a</label>
                            <input id="builder_irt_a_{INDEX}" type="number" step="0.01" min="0.01" max="10" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-irt-a" placeholder="Auto">
                        </div>
                        <div>
                            <label for="builder_irt_b_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">IRT b</label>
                            <input id="builder_irt_b_{INDEX}" type="number" step="0.01" min="-6" max="6" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-irt-b" placeholder="Auto">
                        </div>
                        <div>
                            <label for="builder_irt_c_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">IRT c</label>
                            <input id="builder_irt_c_{INDEX}" type="number" step="0.01" min="0" max="1" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-irt-c" placeholder="Auto">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <label for="builder_rationale_a_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">Rationale A</label>
                            <textarea id="builder_rationale_a_{INDEX}" rows="1" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-rationale-a"></textarea>
                        </div>
                        <div>
                            <label for="builder_rationale_b_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">Rationale B</label>
                            <textarea id="builder_rationale_b_{INDEX}" rows="1" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-rationale-b"></textarea>
                        </div>
                        <div>
                            <label for="builder_rationale_c_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">Rationale C</label>
                            <textarea id="builder_rationale_c_{INDEX}" rows="1" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-rationale-c"></textarea>
                        </div>
                        <div>
                            <label for="builder_rationale_d_{INDEX}" class="block text-sm font-bold text-slate-600 mb-1">Rationale D</label>
                            <textarea id="builder_rationale_d_{INDEX}" rows="1" class="w-full px-2.5 py-1.5 text-sm rounded-lg border border-slate-300 bg-white text-slate-800 builder-rationale-d"></textarea>
                        </div>
                    </div>
                </div>
            </details>
        </div>
    </div>
</template>
