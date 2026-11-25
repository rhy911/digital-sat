@props(['tests', 'questions', 'questionsTotal'])

<!-- Existing Questions -->
<div id="questionsTableContainer"
    class="relative rounded-xl border border-slate-200 bg-white shadow-sm overflow-hidden mb-6">
    <div class="px-6 py-4 bg-slate-50 border-b border-slate-200 flex flex-wrap justify-between items-center gap-3">
        <div class="flex items-center gap-3 flex-wrap">
            <h5 class="font-bold text-slate-800 mb-0 text-sm">All questions</h5>
            <span class="status-chip status-chip-readonly" id="questionsPoolCountBadge">{{ $questionsTotal }} questions</span>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <label for="questionsPerPageSelect" class="text-sm font-bold text-slate-500">Per page:</label>
            <select id="questionsPerPageSelect"
                class="px-2.5 py-1.5 text-sm font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 focus:border-brand focus-visible:ring-2 focus-visible:ring-brand/20 focus:outline-none">
                <option value="30" selected>30</option>
                <option value="100">100</option>
                <option value="200">200</option>
            </select>
            <button type="button" id="questionsExportFilteredJsonBtn"
                class="px-2.5 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 cursor-pointer">
                Export JSON
            </button>
            <button type="button" id="questionsExportFilteredCsvBtn"
                class="px-2.5 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 cursor-pointer">
                Export CSV
            </button>
            <button type="button" id="questionsExportFilteredZipBtn"
                class="px-2.5 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 cursor-pointer">
                Export ZIP
            </button>
        </div>
    </div>

    <div class="p-6">
        <div class="questions-filter-row flex flex-wrap gap-2.5 items-center justify-between mb-4 bg-slate-50 p-3 rounded-lg border border-slate-200">
            <div class="questions-filter-inputs flex flex-wrap gap-2 items-center flex-1">
                <div class="relative w-full max-w-[210px]">
                    <span class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-slate-400">
                        <x-ui.icon name="search" class="w-3.5 h-3.5" />
                    </span>
                    <input type="text"
                        class="w-full pl-9 pr-3 py-2 text-sm rounded-lg border border-slate-200 bg-white text-slate-800 placeholder-slate-500 focus:border-brand focus:ring-2 focus:ring-brand/20 outline-none"
                        id="questionsTableFilter" placeholder="Search question text or ID..."
                        aria-label="Search question text">
                </div>

                @if (auth()->user()->role === 'teacher')
                    <div class="flex items-center gap-2 bg-white px-3 py-2 rounded-lg border border-slate-200">
                        <label for="questionsShowSharedToggle"
                            class="text-sm font-bold text-slate-600 cursor-pointer select-none">Show shared</label>
                        <input type="checkbox" id="questionsShowSharedToggle"
                            class="w-4 h-4 text-brand border-slate-300 bg-white rounded cursor-pointer questions-show-shared-toggle">
                    </div>
                @endif

                <select class="px-3 py-2 text-sm rounded-lg border border-slate-200 bg-white text-slate-800 w-full max-w-[125px] focus:border-brand focus-visible:ring-2 focus-visible:ring-brand/20 focus:outline-none"
                    id="questionsTableSectionFilter" aria-label="Filter by section">
                    <option value="">All sections</option>
                    <option value="reading_writing">R&amp;W</option>
                    <option value="math">Math</option>
                </select>

                <select class="px-3 py-2 text-sm rounded-lg border border-slate-200 bg-white text-slate-800 w-full max-w-[155px] focus:border-brand focus-visible:ring-2 focus-visible:ring-brand/20 focus:outline-none"
                    id="questionsTableDomainFilter" aria-label="Filter by domain">
                    <option value="">All domains</option>
                    @foreach (\App\Support\SatTaxonomy::domains() as $domain)
                        <option value="{{ $domain }}">{{ ucwords(str_replace('_', ' ', $domain)) }}</option>
                    @endforeach
                </select>

                <select class="px-3 py-2 text-sm rounded-lg border border-slate-200 bg-white text-slate-800 w-full max-w-[120px] focus:border-brand focus-visible:ring-2 focus-visible:ring-brand/20 focus:outline-none"
                    id="questionsTableDifficultyFilter" aria-label="Filter by difficulty">
                    <option value="">Difficulty</option>
                    <option value="easy">Easy</option>
                    <option value="medium">Medium</option>
                    <option value="hard">Hard</option>
                </select>

                <select class="px-3 py-2 text-sm rounded-lg border border-slate-200 bg-white text-slate-800 w-full max-w-[115px] focus:border-brand focus-visible:ring-2 focus-visible:ring-brand/20 focus:outline-none"
                    id="questionsTablePretestFilter" aria-label="Filter by pretest">
                    <option value="">Usage</option>
                    <option value="0">Scored</option>
                    <option value="1">Pretest</option>
                </select>

                <select class="px-3 py-2 text-sm rounded-lg border border-slate-200 bg-white text-slate-800 w-full max-w-[120px] focus:border-brand focus-visible:ring-2 focus-visible:ring-brand/20 focus:outline-none"
                    id="questionsTableStatusFilter" aria-label="Filter by status">
                    <option value="">All status</option>
                    <option value="1">Complete</option>
                    <option value="0">Incomplete</option>
                </select>

                <select
                    class="text-sm rounded-lg border border-slate-200 bg-white text-slate-800 w-full max-w-xs tom-select tom-select-filter focus:border-brand focus-visible:ring-2 focus-visible:ring-brand/20 focus:outline-none"
                    id="questionsTableModuleFilter" aria-label="Filter by module">
                    <option value="">All modules</option>
                    @foreach ($tests as $test)
                        @foreach ($test->sections as $section)
                            @foreach ($section->modules as $module)
                                <option value="{{ $module->id }}">
                                    {{ $test->title }} |
                                    {{ $section->type === 'reading_writing' ? 'R&W' : 'Math' }} - Mod
                                    {{ $module->module_number }} ({{ ucfirst($module->difficulty_level) }})
                                </option>
                            @endforeach
                        @endforeach
                    @endforeach
                </select>
            </div>
            <div class="questions-filter-actions flex gap-2">
                <button type="button"
                    class="min-h-10 px-4 py-2 bg-[var(--ui-action-bg)] hover:bg-[var(--ui-action-hover)] text-[var(--ui-action-fg)] rounded-lg text-sm font-bold flex items-center gap-1.5 cursor-pointer"
                    id="questionsTableFilterBtn">
                    <x-ui.icon name="filter" class="w-3.5 h-3.5" /> Apply
                </button>
                <button type="button"
                    class="min-h-10 px-4 py-2 bg-white border border-slate-200 text-slate-600 rounded-lg hover:bg-slate-50 text-sm font-bold flex items-center gap-1.5 cursor-pointer"
                    id="questionsTableFilterClearBtn">
                    <x-ui.icon name="x-circle" class="w-3.5 h-3.5" /> Clear
                </button>
            </div>
        </div>

        <!-- Batch Action Bar -->
        <div id="questionsBatchBar"
            class="hidden mb-4 p-3 rounded-xl bg-brand/5 border border-brand/20 flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-2 text-sm font-bold text-slate-800">
                <span id="questionsSelectedCount" class="px-2.5 py-0.5 rounded-full bg-brand text-white text-sm font-extrabold">0</span>
                <span>question(s) selected</span>
                <span class="text-sm font-normal text-slate-500 hidden sm:inline">(Shift+Click for range)</span>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" id="questionsBatchEditBtn"
                    class="px-3 py-1.5 text-sm font-bold rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer">
                    Batch Edit
                </button>
                <button type="button" id="questionsBatchAttachBtn"
                    class="px-3 py-1.5 text-sm font-bold rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer">
                    Attach / Move
                </button>
                <button type="button" id="questionsBatchDetachBtn"
                    class="hidden px-3 py-1.5 text-sm font-bold rounded-lg bg-amber-50 border border-amber-200 text-amber-800 hover:bg-amber-100 cursor-pointer">
                    Detach from Module
                </button>
                <button type="button" id="questionsBatchExportJsonBtn"
                    class="px-3 py-1.5 text-sm font-bold rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer">
                    Export JSON
                </button>
                <button type="button" id="questionsBatchExportCsvBtn"
                    class="px-3 py-1.5 text-sm font-bold rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer">
                    Export CSV
                </button>
                <button type="button" id="questionsBatchExportZipBtn"
                    class="px-3 py-1.5 text-sm font-bold rounded-lg bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer">
                    Export ZIP
                </button>
                <button type="button" id="questionsBatchDeleteBtn"
                    class="px-3 py-1.5 text-sm font-bold rounded-lg bg-rose-50 border border-rose-200 text-rose-700 hover:bg-rose-100 cursor-pointer">
                    Delete Selected
                </button>
                <button type="button" id="questionsBatchClearBtn"
                    class="px-2.5 py-1.5 text-sm font-semibold text-slate-500 hover:text-slate-800 cursor-pointer">
                    Clear
                </button>
            </div>
        </div>

        <div class="overflow-x-auto rounded-lg border border-slate-200 shadow-sm bg-white">
            <table class="teacher-data-table teacher-questions-table w-full text-left text-sm text-slate-600">
                <thead class="bg-slate-50 text-slate-400 border-b border-slate-200 font-semibold uppercase tracking-wider text-sm">
                    <tr>
                        <th class="py-2.5 w-10 text-center">
                            <input type="checkbox" id="questionsSelectAll"
                                class="w-4 h-4 rounded border-slate-300 text-brand cursor-pointer"
                                aria-label="Select all questions on page">
                        </th>
                        <th class="py-2.5 font-semibold text-sm text-slate-400 w-16 text-center tracking-wider">Id</th>
                        <th class="py-2.5 font-semibold text-sm text-slate-400 w-24 text-center tracking-wider">Q. Number</th>
                        <th class="py-2.5 font-semibold text-sm text-slate-400 w-20 text-center tracking-wider">Section</th>
                        <th class="px-5 py-2.5 font-semibold text-sm text-slate-400 stem-column tracking-wider" title="Stem Snippet">Stem Snippet</th>
                        <th class="py-2.5 font-semibold text-sm text-slate-400 w-24 text-center tracking-wider">Usage</th>
                        <th class="px-5 py-2.5 font-semibold text-sm text-slate-400 w-44 tracking-wider">Domain</th>
                        <th class="py-2.5 font-semibold text-sm text-slate-400 w-28 text-center tracking-wider">Difficulty</th>
                        <th class="py-2.5 font-semibold text-sm text-slate-400 text-center w-36 tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody id="questionsTableBody" class="divide-y divide-slate-100 bg-transparent">
                    @forelse($questions as $question)
                        @php
                            $isOwner = $question->created_by === auth()->id() || auth()->user()->role === 'admin';
                        @endphp
                        <tr class="{{ !$isOwner ? 'row-shared' : '' }}">
                            <td class="px-3 py-3.5 text-center">
                                <input type="checkbox" class="question-select-cb w-4 h-4 rounded border-slate-300 text-brand cursor-pointer"
                                    data-id="{{ $question->id }}" data-owner="{{ $isOwner ? '1' : '0' }}" aria-label="Select question #{{ $question->id }}">
                            </td>
                            <td class="px-5 py-3.5 font-mono font-normal text-slate-400 text-center">{{ $question->id }}</td>
                            <td class="px-5 py-3.5 text-center">
                                <div class="flex items-center justify-center gap-2">
                                    <span class="font-medium text-slate-600">{{ $question->question_number ?? '-' }}</span>
                                    @if (!$question->is_complete)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-md text-sm font-bold bg-rose-50 text-rose-700 border border-rose-100 uppercase tracking-wide"
                                            title="Missing Domain or Difficulty">
                                            <x-ui.icon name="exclamation-triangle-fill" class="w-2.5 h-2.5 mr-1" /> Incomplete
                                        </span>
                                    @endif
                                </div>
                            </td>
                            <td class="px-5 py-3.5 text-center">
                                @if ($question->section_type === 'reading_writing')
                                    <span class="status-chip status-chip-shared">R&amp;W</span>
                                @else
                                    <span class="status-chip status-chip-active">Math</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-slate-500 font-medium stem-column" title="{{ strip_tags($question->stem) }}">
                                {{ strip_tags($question->stem) }}
                            </td>
                            <td class="px-5 py-3.5 text-center">
                                @if ($question->is_pretest)
                                    <span class="status-chip text-rose-700 bg-rose-50 border border-rose-100">Pretest</span>
                                @else
                                    <span class="status-chip status-chip-readonly">Active</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5"><span class="text-slate-600 font-medium text-sm block truncate"
                                    title="{{ ucwords(str_replace('_', ' ', $question->skill_domain)) }}">{{ ucwords(str_replace('_', ' ', $question->skill_domain)) }}</span>
                            </td>
                            <td class="px-5 py-3.5 text-center">
                                @if (strtolower($question->difficulty) === 'easy')
                                    <span class="status-chip text-emerald-700 bg-emerald-50 border border-emerald-100">{{ ucfirst($question->difficulty) }}</span>
                                @elseif(strtolower($question->difficulty) === 'medium')
                                    <span class="status-chip text-amber-700 bg-amber-50 border border-amber-100">{{ ucfirst($question->difficulty) }}</span>
                                @else
                                    <span class="status-chip text-rose-700 bg-rose-50 border border-rose-100">{{ ucfirst($question->difficulty) }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-center">
                                <div class="flex justify-center gap-1.5">
                                    @if ($isOwner)
                                        <div class="actions-dropdown">
                                            <button type="button"
                                                class="px-2.5 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white text-slate-700 cursor-pointer hover:bg-slate-50 flex items-center gap-1"
                                                data-dropdown-trigger="true" aria-expanded="false" aria-label="Toggle actions menu">
                                                Actions <x-ui.icon name="chevron-down" class="w-2.5 h-2.5" />
                                            </button>
                                            <div class="dropdown-menu hidden">
                                                <button type="button" class="dropdown-item edit-question-btn" data-id="{{ $question->id }}">
                                                    <x-ui.icon name="pencil" class="w-4 h-4 mr-2" /> Edit
                                                </button>
                                                <button type="button" class="dropdown-item text-danger delete-question-btn" data-id="{{ $question->id }}">
                                                    <x-ui.icon name="trash" class="w-4 h-4 mr-2" /> Delete
                                                </button>
                                            </div>
                                        </div>
                                    @else
                                        <button
                                            class="px-2.5 py-1.5 border border-slate-200 text-slate-600 bg-white hover:bg-slate-50 rounded-lg text-sm font-bold flex items-center gap-1 edit-question-btn cursor-pointer"
                                            data-id="{{ $question->id }}" aria-label="View question details">
                                            <x-ui.icon name="eye" class="w-3 h-3 leading-none" /> View
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="px-5 py-12 text-center text-slate-400">
                                <div class="flex flex-col items-center justify-center">
                                    <div class="w-12 h-12 rounded-full bg-slate-50 border border-slate-200 flex items-center justify-center mb-3">
                                        <x-ui.icon name="database-fill-x" class="w-6 h-6 text-slate-400" />
                                    </div>
                                    <p class="text-sm font-semibold text-slate-600">No questions found</p>
                                    <p class="text-sm text-slate-400 mt-1">Populate your bank by importing items above!</p>
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div id="questionsPoolPagination" class="mt-5 flex justify-center"></div>
    </div>
</div>

<!-- Batch Edit Questions Modal -->
<x-ui.modal id="batchEditQuestionsModal" max-width="lg">
    <x-slot:title>
        <div class="flex items-center gap-2">
            <x-ui.icon name="sliders" class="w-4 h-4 text-brand" /> Batch Edit Selected Questions
        </div>
    </x-slot:title>
    <form id="batchEditQuestionsForm" class="space-y-4">
        <p class="text-sm text-slate-600">Only fields you fill in will be updated. Leave a field blank to preserve each question's existing value.</p>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label for="batchEditDifficulty" class="block text-sm font-bold text-slate-600 mb-1">Difficulty</label>
                <select id="batchEditDifficulty" name="difficulty" class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
                    <option value="">— Keep existing —</option>
                    <option value="easy">Easy</option>
                    <option value="medium">Medium</option>
                    <option value="hard">Hard</option>
                </select>
            </div>
            <div>
                <label for="batchEditExpectedTime" class="block text-sm font-bold text-slate-600 mb-1">Expected Time (seconds)</label>
                <input type="number" id="batchEditExpectedTime" name="expected_time" min="0" placeholder="Leave unchanged"
                    class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
            </div>
            <div>
                <label for="batchEditSkillDomain" class="block text-sm font-bold text-slate-600 mb-1">Skill Domain</label>
                <select id="batchEditSkillDomain" name="skill_domain" class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
                    <option value="">— Keep existing —</option>
                    @foreach (\App\Support\SatTaxonomy::domains() as $domain)
                        <option value="{{ $domain }}">{{ ucwords(str_replace('_', ' ', $domain)) }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="batchEditSkillSubdomain" class="block text-sm font-bold text-slate-600 mb-1">Skill Subdomain</label>
                <select id="batchEditSkillSubdomain" name="skill_subdomain" class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
                    <option value="">— Keep existing —</option>
                </select>
            </div>
            <div>
                <label for="batchEditIsPretest" class="block text-sm font-bold text-slate-600 mb-1">Usage (Pretest)</label>
                <select id="batchEditIsPretest" name="is_pretest" class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
                    <option value="">— Keep existing —</option>
                    <option value="0">Scored (Active)</option>
                    <option value="1">Pretest (Experimental)</option>
                </select>
            </div>
            <div>
                <label for="batchEditCalculatorAllowed" class="block text-sm font-bold text-slate-600 mb-1">Calculator Allowed</label>
                <select id="batchEditCalculatorAllowed" name="calculator_allowed" class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
                    <option value="">— Keep existing —</option>
                    <option value="1">Yes</option>
                    <option value="0">No</option>
                </select>
            </div>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 p-3 bg-slate-50 rounded-xl border border-slate-200">
            <div>
                <label for="batchEditIrtA" class="block text-sm font-bold text-slate-600 mb-1">IRT a</label>
                <input type="number" step="0.01" min="0.01" max="10" id="batchEditIrtA" name="irt_a" placeholder="Unchanged"
                    class="w-full px-2.5 py-1.5 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
            </div>
            <div>
                <label for="batchEditIrtB" class="block text-sm font-bold text-slate-600 mb-1">IRT b</label>
                <input type="number" step="0.01" min="-6" max="6" id="batchEditIrtB" name="irt_b" placeholder="Unchanged"
                    class="w-full px-2.5 py-1.5 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
            </div>
            <div>
                <label for="batchEditIrtC" class="block text-sm font-bold text-slate-600 mb-1">IRT c</label>
                <input type="number" step="0.01" min="0" max="1" id="batchEditIrtC" name="irt_c" placeholder="Unchanged"
                    class="w-full px-2.5 py-1.5 text-sm border border-slate-300 rounded-lg bg-white text-slate-800">
            </div>
        </div>
        <div class="flex justify-end gap-2 pt-3 border-t border-slate-200">
            <button type="button" class="px-4 py-2 text-sm font-semibold rounded-lg border border-slate-200 text-slate-700 bg-white hover:bg-slate-50 cursor-pointer"
                x-on:click="$dispatch('close-modal', 'batchEditQuestionsModal')">Cancel</button>
            <button type="submit" class="px-4 py-2 text-sm font-semibold rounded-lg bg-[var(--ui-action-bg)] hover:bg-[var(--ui-action-hover)] text-[var(--ui-action-fg)] cursor-pointer">Apply Changes</button>
        </div>
    </form>
</x-ui.modal>

<!-- Batch Attach / Move Questions Modal -->
<x-ui.modal id="batchAttachQuestionsModal" max-width="md">
    <x-slot:title>
        <div class="flex items-center gap-2">
            <x-ui.icon name="box-arrow-in-right" class="w-4 h-4 text-brand" /> Attach / Move Questions
        </div>
    </x-slot:title>
    <form id="batchAttachQuestionsForm" class="space-y-4">
        <div>
            <label for="batchAttachTargetModule" class="block text-sm font-bold text-slate-600 mb-1">Destination Draft Module <span class="text-rose-500">*</span></label>
            <select id="batchAttachTargetModule" class="w-full px-3 py-2 text-sm border border-slate-300 rounded-lg bg-white text-slate-800" required>
                <option value="">Select destination module...</option>
                @foreach ($tests as $test)
                    @continue($test->status === 'archived')
                    @foreach ($test->sections as $section)
                        @foreach ($section->modules as $module)
                            @if (auth()->user()->role !== 'teacher' || $module->created_by === auth()->id())
                                @php
                                    $modQCount = $module->questions->count();
                                    $modQLimit = (int) $module->total_questions;
                                @endphp
                                <option value="{{ $module->id }}">
                                    {{ $test->title }} | {{ $section->type === 'reading_writing' ? 'R&W' : 'Math' }} - Mod {{ $module->module_number }} ({{ ucfirst($module->difficulty_level) }})@if ($modQLimit > 0) [{{ $modQCount }}/{{ $modQLimit }}{{ $modQCount > $modQLimit ? ' OVER' : '' }}]@endif
                                </option>
                            @endif
                        @endforeach
                    @endforeach
                @endforeach
            </select>
        </div>
        <div class="space-y-2">
            <label class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
                <input type="radio" name="batch_attach_action" id="batchAttachActionAttach" value="attach" checked>
                <span>Attach independent copies to destination module</span>
            </label>
            <label id="batchMoveActionWrapper" class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer hidden">
                <input type="radio" name="batch_attach_action" id="batchAttachActionMove" value="move">
                <span>Move out of currently filtered module into destination</span>
            </label>
        </div>
        <div class="flex justify-end gap-2 pt-3 border-t border-slate-200">
            <button type="button" class="px-4 py-2 text-sm font-semibold rounded-lg border border-slate-200 text-slate-700 bg-white hover:bg-slate-50 cursor-pointer"
                x-on:click="$dispatch('close-modal', 'batchAttachQuestionsModal')">Cancel</button>
            <button type="submit" class="px-4 py-2 text-sm font-semibold rounded-lg bg-[var(--ui-action-bg)] hover:bg-[var(--ui-action-hover)] text-[var(--ui-action-fg)] cursor-pointer">Confirm</button>
        </div>
    </form>
</x-ui.modal>
