@props(['tests'])

<!-- 1-2-3 Wizard Flow -->
<div class="dash-panel p-5 mb-5">
    <div
        class="border-b border-slate-100 pb-4 mb-5 flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
        <div>
            <h3 class="text-lg font-bold text-slate-800 flex items-center gap-2 tracking-tight mb-1">
                <x-ui.icon name="cloud-arrow-up" class="w-5 h-5 text-brand leading-none" /> Import Questions
            </h3>
            <p class="text-sm text-slate-600 mb-0">Add SAT questions from a JSON file, a ZIP package with images, or
                pasted JSON. Preview catches missing fields before anything is saved.</p>
        </div>
        <button type="button" x-data x-on:click="$dispatch('open-modal', 'importGuideModal')"
            class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-[var(--color-brand-soft)] hover:bg-[var(--color-brand-soft)] text-brand hover:text-brand rounded-lg text-sm font-bold transition-colors cursor-pointer border border-brand/20 shadow-xs shrink-0">
            <x-ui.icon name="info-circle" class="w-3.5 h-3.5 leading-none" />
            <span>Import Guide</span>
        </button>
    </div>

    <div class="space-y-6">
        <!-- STEP 1 -->
        <div>
            <div class="flex items-center gap-3 mb-4">
                <span
                    class="flex items-center justify-center w-8 h-8 rounded-full bg-[var(--color-brand-soft)] text-brand font-bold text-sm border border-brand/20">1</span>
                <h4 class="text-base font-bold text-slate-800 tracking-tight">Choose where questions should go</h4>
            </div>
            <div class="pl-11 space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-12 gap-5 items-start">
                    <div class="md:col-span-5">
                        <span class="block text-sm font-bold text-slate-600 mb-1.5">Import Scope</span>
                        <div class="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-1 w-full">
                            <label class="flex-1 text-center cursor-pointer">
                                <input type="radio" name="bulk_import_scope" id="bulkImportScopeModule" value="module" class="sr-only peer">
                                <span class="block rounded-md px-3 py-1.5 text-sm font-semibold text-slate-600 peer-checked:bg-white peer-checked:text-brand peer-checked:shadow-xs peer-focus-visible:ring-2 peer-focus-visible:ring-brand/40 peer-focus-visible:outline-none">Single Module</span>
                            </label>
                            <label class="flex-1 text-center cursor-pointer">
                                <input type="radio" name="bulk_import_scope" id="bulkImportScopeTest" value="test" class="sr-only peer" checked>
                                <span class="block rounded-md px-3 py-1.5 text-sm font-semibold text-slate-600 peer-checked:bg-white peer-checked:text-brand peer-checked:shadow-xs peer-focus-visible:ring-2 peer-focus-visible:ring-brand/40 peer-focus-visible:outline-none">Whole Test</span>
                            </label>
                        </div>
                    </div>
                    <div class="md:col-span-4">
                        <label for="bulkImportMode" class="block text-sm font-bold text-slate-600 mb-1.5">Import Mode</label>
                        <select id="bulkImportMode" class="w-full px-3 py-2 text-sm text-slate-800 bg-white border border-slate-200 rounded-lg focus:outline-hidden focus:ring-2 focus:ring-brand/20 focus:border-brand">
                            <option value="insert">Insert / Append (new rows)</option>
                            <option value="upsert" selected>Upsert (update matched + append new)</option>
                            <option value="replace">Replace (sync order &amp; remove omitted)</option>
                        </select>
                        <div id="bulkModeHint" class="text-sm text-slate-500 mt-1">Matches by question_id -&gt; external_id -&gt; position, patches provided fields, and appends new rows.</div>
                    </div>
                    <div class="md:col-span-3 hidden" id="bulkStartPositionContainer">
                        <label for="bulkStartPosition" class="block text-sm font-bold text-slate-600 mb-1.5">Start at question <span class="text-rose-500">*</span></label>
                        <input type="number"
                            class="w-full px-3 py-2 text-sm text-slate-800 bg-white border border-slate-200 rounded-lg placeholder-slate-400 focus:outline-hidden focus:ring-2 focus:ring-brand/20 focus:border-brand"
                            id="bulkStartPosition" min="1" value="1" required>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-12 gap-5">
                    <div class="md:col-span-12 hidden" id="bulkQuestionModuleContainer">
                        <label for="bulkQuestionModule" class="block text-sm font-bold text-slate-600 mb-1.5">Target Module <span class="text-rose-500">*</span></label>
                        <select
                            class="w-full text-sm text-slate-800 bg-white border border-slate-200 rounded-lg focus:outline-hidden focus:ring-2 focus:ring-brand/20 focus:border-brand tom-select"
                            id="bulkQuestionModule" required>
                            <option value="">Search module to import into...</option>
                            @foreach ($tests as $test)
                                @continue($test->status === 'archived')
                                @foreach ($test->sections as $section)
                                    @foreach ($section->modules as $module)
                                        @if (auth()->user()->role !== 'teacher' || $module->created_by === auth()->id())
                                            @php
                                                $modQCount = $module->questions->count();
                                                $modQLimit = (int) $module->total_questions;
                                            @endphp
                                            <option value="{{ $module->id }}" data-section-type="{{ $section->type }}" data-questions-count="{{ $modQCount }}" data-total-questions="{{ $modQLimit }}">
                                                {{ $test->title }} |
                                                {{ $section->type === 'reading_writing' ? 'R&W' : 'Math' }} - Mod
                                                {{ $module->module_number }} ({{ ucfirst($module->difficulty_level) }})@if ($modQLimit > 0) [{{ $modQCount }}/{{ $modQLimit }}{{ $modQCount > $modQLimit ? ' OVER' : '' }}]@endif
                                            </option>
                                        @endif
                                    @endforeach
                                @endforeach
                            @endforeach
                        </select>
                        <div class="text-sm text-slate-500 mt-1.5">Select the test module that will receive or re-sync these questions.</div>
                    </div>

                    <div class="md:col-span-12 space-y-4" id="bulkQuestionTestContainer">
                        <div>
                            <label for="bulkQuestionTest" class="block text-sm font-bold text-slate-600 mb-1.5">Target Draft Test <span class="text-rose-500">*</span></label>
                            <select
                                class="w-full text-sm text-slate-800 bg-white border border-slate-200 rounded-lg focus:outline-hidden focus:ring-2 focus:ring-brand/20 focus:border-brand tom-select"
                                id="bulkQuestionTest">
                                <option value="">Select draft test...</option>
                                <option value="__new__">+ Create new draft test</option>
                                @foreach ($tests as $test)
                                    @continue($test->status === 'archived')
                                    @if (auth()->user()->role !== 'teacher' || $test->created_by === auth()->id())
                                        <option value="{{ $test->id }}">{{ $test->title }} ({{ ucfirst($test->status) }})</option>
                                    @endif
                                @endforeach
                            </select>
                            <div class="text-sm text-slate-500 mt-1.5">Items route by <code>section_type</code>, <code>module_number</code>, and <code>difficulty_level</code>. Missing sections/modules on drafts are created automatically.</div>
                        </div>

                        <div id="bulkNewTestFields" class="hidden grid grid-cols-1 md:grid-cols-12 gap-4 p-4 rounded-xl bg-slate-50 border border-slate-200">
                            <div class="md:col-span-8">
                                <label for="bulkNewTestTitle" class="block text-sm font-bold text-slate-700 mb-1.5">New Draft Title <span class="text-rose-500">*</span></label>
                                <input type="text" id="bulkNewTestTitle" class="w-full px-3 py-2 text-sm text-slate-800 bg-white border border-slate-200 rounded-lg focus:outline-hidden focus:ring-2 focus:ring-brand/20 focus:border-brand" placeholder="e.g., Practice Test 8">
                            </div>
                            <div class="md:col-span-4">
                                <label for="bulkNewTestType" class="block text-sm font-bold text-slate-700 mb-1.5">Format</label>
                                <select id="bulkNewTestType" class="w-full px-3 py-2 text-sm text-slate-800 bg-white border border-slate-200 rounded-lg focus:outline-hidden focus:ring-2 focus:ring-brand/20 focus:border-brand">
                                    <option value="full_length">Full Length (Linear)</option>
                                    <option value="adaptive_full_length">Adaptive Full Length</option>
                                    <option value="short_test">Short Test</option>
                                    <option value="section_only">Section Only</option>
                                    <option value="module_only">Module Only</option>
                                    <option value="custom_test">Custom Test</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <hr class="border-slate-200 ml-11">
        <!-- STEP 2 -->
        <div>
            <div class="flex items-center gap-3 mb-4">
                <span
                    class="flex items-center justify-center w-8 h-8 rounded-full bg-[var(--color-brand-soft)] text-brand font-bold text-sm border border-brand/20">2</span>
                <h4 class="text-base font-bold text-slate-800 tracking-tight">Add question data</h4>
            </div>
            <div class="pl-11">
                <p class="text-slate-500 text-sm mb-4 leading-relaxed">
                    Drop a <code>.json</code> file or a <code>.zip</code> package with images, or paste JSON directly
                    into the editor. File format is detected automatically.
                </p>

                <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
                    <div class="lg:col-span-5 flex flex-col justify-between">
                        <div>
                            <label for="bulkImportFile"
                                class="block text-sm font-bold text-slate-600 uppercase tracking-wider mb-2">Upload
                                File (JSON or ZIP)</label>
                            <div
                                class="file-dropzone border-2 border-dashed border-slate-200 rounded-xl p-6 text-center bg-slate-50 relative cursor-pointer hover:bg-slate-100/60 hover:border-brand/50">
                                <input type="file"
                                    class="absolute inset-0 w-full h-full opacity-0 cursor-pointer"
                                    id="bulkImportFile"
                                    accept=".json,.zip,application/json,application/zip,application/x-zip-compressed"
                                    style="z-index: 10;" aria-label="Upload JSON or ZIP questions file">
                                <x-ui.icon name="cloud-arrow-up"
                                    class="w-10 h-10 text-slate-400 mx-auto mb-2 block" />
                                <span
                                    class="font-semibold block text-slate-700 text-sm mb-1 drag-instruction">Drag
                                    &amp; drop .json or .zip here</span>
                                <span class="text-slate-450 text-sm">or click to browse — format is detected
                                    automatically</span>
                            </div>

                            <div id="bulkDetectedFileBar"
                                class="hidden mt-3 flex items-center justify-between gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span id="bulkDetectedFormatBadge"
                                        class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-bold uppercase tracking-wide shrink-0 bg-[var(--color-brand-soft)] text-brand">JSON</span>
                                    <span id="bulkDetectedFileName"
                                        class="truncate font-semibold text-slate-700"></span>
                                </div>
                                <button type="button" id="bulkClearFileBtn"
                                    class="text-xs font-bold text-rose-600 hover:text-rose-700 cursor-pointer shrink-0">Remove</button>
                            </div>

                            <div id="bulkZipHint"
                                class="hidden mt-2.5 rounded-lg border border-brand/20 bg-[var(--color-brand-soft)]/50 px-3 py-2 text-sm text-slate-700 leading-snug">
                                ZIP package detected. Preview and Import will use <code>questions.json</code> and
                                bundled images from this archive directly until removed.
                            </div>

                            <p class="text-sm text-slate-500 mt-2 leading-normal">JSON files populate the editor for
                                quick review. ZIP packages should contain <code>questions.json</code> plus referenced
                                images in the root or <code>images/</code> folder.</p>
                        </div>

                        <div class="mt-6">
                            <h6 class="text-sm font-bold text-slate-400 mb-3 tracking-wide uppercase">
                                Examples &amp; Templates</h6>
                            <div class="space-y-2">
                                <button type="button"
                                    class="w-full text-left px-3.5 py-2.5 text-sm bg-white border border-slate-200 rounded-xl hover:bg-slate-50 text-slate-700 flex items-center font-semibold cursor-pointer"
                                    id="bulkLoadExampleRwBtn">
                                    <x-ui.icon name="plus-circle"
                                        class="w-4 h-4 mr-2 text-brand leading-none" />
                                    Insert R&amp;W Example
                                </button>
                                <button type="button"
                                    class="w-full text-left px-3.5 py-2.5 text-sm bg-white border border-slate-200 rounded-xl hover:bg-slate-50 text-slate-700 flex items-center font-semibold cursor-pointer"
                                    id="bulkLoadExampleMathBtn">
                                    <x-ui.icon name="plus-circle"
                                        class="w-4 h-4 mr-2 text-brand leading-none" />
                                    Insert Math Example
                                </button>
                                <div class="flex gap-2 pt-1.5">
                                    <button type="button"
                                        class="flex-1 px-3 py-2 text-sm font-semibold text-brand bg-[var(--color-brand-soft)] hover:bg-[var(--color-brand-soft)] rounded-lg border border-brand/20 cursor-pointer"
                                        id="bulkDownloadRwSampleBtn">R&amp;W Sample.json</button>
                                    <button type="button"
                                        class="flex-1 px-3 py-2 text-sm font-semibold text-brand bg-[var(--color-brand-soft)] hover:bg-[var(--color-brand-soft)] rounded-lg border border-brand/20 cursor-pointer"
                                        id="bulkDownloadMathSampleBtn">Math Sample.json</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="lg:col-span-7 flex flex-col">
                        <div class="flex justify-between items-center mb-2">
                            <label for="bulkQuestionsJson"
                                class="text-sm font-bold text-slate-600 uppercase tracking-wider mb-0">Question
                                data</label>
                            <button type="button" class="text-sm font-bold text-rose-600 hover:text-rose-700 cursor-pointer"
                                id="bulkClearEditorBtn">Clear Editor</button>
                        </div>
                        <textarea
                            class="w-full px-3 py-2.5 text-sm text-slate-800 bg-white border border-slate-200 rounded-lg placeholder-slate-400 focus:outline-hidden focus:ring-2 focus:ring-brand/20 focus:border-brand font-mono"
                            id="bulkQuestionsJson" rows="12" spellcheck="false" placeholder='{ "items": [ ... ] }'></textarea>
                    </div>
                </div>

                <div class="flex justify-end gap-3 mt-6 pt-4 border-t border-slate-100">
                    <button type="button"
                        class="inline-flex items-center justify-center gap-2 px-4 py-2 bg-white border border-slate-200 text-slate-700 hover:text-slate-900 rounded-lg hover:bg-slate-50 shadow-xs text-sm font-semibold cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed"
                        id="bulkPreviewBtn">
                        <x-ui.icon name="eye" class="w-4 h-4 shrink-0" />
                        <span>Preview</span>
                    </button>
                    <button type="button"
                        class="inline-flex items-center justify-center gap-2 px-5 py-2 bg-[var(--ui-action-bg)] hover:bg-[var(--ui-action-hover)] text-[var(--ui-action-fg)] font-semibold text-sm rounded-lg shadow-xs cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed"
                        id="bulkImportSubmitBtn">
                        <x-ui.icon name="cloud-arrow-up" class="w-4 h-4 shrink-0" />
                        <span>Import Questions</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<x-admin.test-builder.questions.import-guide-modal />
