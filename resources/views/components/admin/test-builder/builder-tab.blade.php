@props(['tests'])

<div x-show="activeTab === 'builder'" id="builder" role="tabpanel" aria-labelledby="builder-tab"
    :aria-hidden="activeTab === 'builder' ? 'false' : 'true'" :class="{ 'active': activeTab === 'builder' }"
    class="tab-pane" style="display: none;">
    <!-- Easy Question Builder Card -->
    <div class="dash-panel mb-5 overflow-hidden">
        <div class="px-6 py-4 bg-slate-50 border-b border-slate-200 flex justify-between items-center">
            <h5 class="font-bold text-slate-800 mb-0 text-sm">Question workspace</h5>
            <div class="flex items-center gap-2">
                <button type="button" id="builderPreviewToggle" aria-expanded="false"
                    class="inline-flex min-h-10 items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-bold text-slate-700 hover:bg-slate-50 xl:hidden">
                    <x-ui.icon name="eye" class="w-4 h-4" aria-hidden="true" /><span>Show preview</span>
                </button>
                <span id="builderAdaptiveIrtBadge" class="hidden font-bold px-3 py-1 text-sm rounded-full"></span>
                <span id="builderActiveCountBadge"
                    class="bg-[var(--color-brand-soft)] border border-brand/20 text-brand font-bold px-3 py-1 text-sm rounded-full">0
                    questions</span>
            </div>
        </div>

        <div class="p-5">
            <div x-data="{ dismissed: localStorage.getItem('test_builder_instructions_dismissed') === 'true' }" x-show="!dismissed"
                class="bg-brand-soft border border-brand/20 rounded-xl p-4 flex gap-4 items-start mb-5 relative group">
                <div
                    class="w-10 h-10 rounded-lg bg-white border border-brand/20 flex items-center justify-center shrink-0">
                    <x-ui.icon name="info-circle-fill" class="w-5 h-5 text-brand" />
                </div>
                <div class="pr-12">
                    <h6 class="text-sm font-bold text-brand mb-1">Start here</h6>
                    <p class="text-sm text-brand leading-relaxed mb-0 font-medium">
                        Choose a module, set the first question number, then add your first question card. The preview
                        updates markdown and LaTeX as you write.
                    </p>
                </div>
                <button type="button" id="builderDismissInstructionsBtn"
                    @click="localStorage.setItem('test_builder_instructions_dismissed', 'true'); dismissed = true"
                    class="absolute top-4 right-4 text-brand hover:text-brand text-sm font-bold flex items-center gap-1 cursor-pointer transition-colors duration-150 py-1 px-2.5 rounded-lg bg-white hover:bg-[var(--color-brand-soft)] border border-brand/20"
                    aria-label="Dismiss Instructions">
                    <x-ui.icon name="x-lg" class="w-2.5 h-2.5" /> Got it
                </button>
            </div>

            <div id="builderUnpublishedChangesAlert" class="hidden bg-amber-50 border border-amber-200 rounded-xl p-4 flex flex-wrap justify-between gap-3 items-center mb-5 text-sm text-amber-900">
                <div class="flex items-center gap-3">
                    <x-ui.icon name="exclamation-triangle-fill" class="w-5 h-5 text-amber-600 shrink-0" />
                    <span>This draft contains unpublished changes. Republish when ready to release a new student-facing version.</span>
                </div>
                <button type="button" id="builderRepublishNowBtn"
                    class="px-3.5 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-sm font-bold cursor-pointer shrink-0">
                    Republish Now
                </button>
            </div>

            <div id="builderCapacityWarningAlert" class="hidden bg-amber-50 border border-amber-300 rounded-xl p-3.5 flex items-center gap-3 mb-5 text-sm font-medium text-amber-900">
                <x-ui.icon name="exclamation-triangle-fill" class="w-5 h-5 text-amber-600 shrink-0" />
                <span id="builderCapacityWarningText"></span>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-12 gap-5 mb-5">
                <div class="md:col-span-8">
                    <label for="builderModuleId" class="text-sm font-bold text-slate-600 mb-2 block">Module <span
                            class="text-rose-500">*</span></label>
                    <select
                        class="form-select tom-select w-full bg-white border border-slate-200 text-slate-800 text-sm placeholder-slate-400 hover:border-brand/40 focus:border-brand focus:ring-4 focus:ring-brand/10 focus:outline-hidden transition-all duration-200 rounded-xl"
                        id="builderModuleId" required>
                        <option value="">Search module...</option>
                        @php
                            $hasModules = false;
                            foreach ($tests as $test) {
                                foreach ($test->sections as $section) {
                                    foreach ($section->modules as $module) {
                                        if (
                                            auth()->user()->role !== 'teacher' ||
                                            $module->created_by === auth()->id()
                                        ) {
                                            $hasModules = true;
                                            break 3;
                                        }
                                    }
                                }
                            }
                        @endphp
                        @if (!$hasModules)
                            <option value="" disabled>No data yet</option>
                        @endif
                        @foreach ($tests as $test)
                            @continue($test->status === 'archived')
                            @foreach ($test->sections as $section)
                                @foreach ($section->modules as $module)
                                    @if (auth()->user()->role !== 'teacher' || $module->created_by === auth()->id())
                                        @php
                                            $modQCount = $module->questions->count();
                                            $modQLimit = (int) $module->total_questions;
                                        @endphp
                                        <option value="{{ $module->id }}" data-section-type="{{ $section->type }}" data-section-id="{{ $section->id }}" data-test-id="{{ $test->id }}" data-has-unpublished-changes="{{ $test->has_unpublished_changes ? 'true' : 'false' }}" data-questions-count="{{ $modQCount }}" data-total-questions="{{ $modQLimit }}">
                                            {{ $test->title }} |
                                            {{ $section->type === 'reading_writing' ? 'R&W' : 'Math' }} - Mod
                                            {{ $module->module_number }} ({{ ucfirst($module->difficulty_level) }})@if ($modQLimit > 0) [{{ $modQCount }}/{{ $modQLimit }}{{ $modQCount > $modQLimit ? ' OVER' : '' }}]@endif
                                        </option>
                                    @endif
                                @endforeach
                            @endforeach
                        @endforeach
                    </select>
                </div>
                <div class="md:col-span-4">
                    <label for="builderStartPosition" class="text-sm font-bold text-slate-600 mb-2 block">Start at
                        question</label>
                    <input type="number"
                        class="w-full px-4 py-2.5 rounded-xl border border-slate-200 bg-white text-slate-800 text-sm placeholder-slate-400 hover:border-brand/40 focus:border-brand focus:ring-4 focus:ring-brand/10 focus:outline-hidden transition-all duration-200"
                        id="builderStartPosition" value="1" min="1">
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 builder-grid-empty" id="builderMainGrid">
                <!-- Left Sidebar Navigator -->
                <div class="lg:col-span-3 left-navigator">
                    <div class="sticky top-6">
                        <div class="rounded-xl border border-slate-200 bg-white overflow-hidden">
                            <div class="px-4 py-3 bg-slate-50 border-b border-slate-200 flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <input type="checkbox" id="builderSidebarSelectAll"
                                        class="w-4 h-4 rounded border-slate-300 text-brand cursor-pointer"
                                        aria-label="Select all module questions">
                                    <h6 class="text-sm font-bold text-slate-600 flex items-center gap-1.5 mb-0">
                                        <x-ui.icon name="compass" class="w-4 h-4 text-brand" /> Module questions
                                    </h6>
                                </div>
                                <button type="button" id="builderSaveOrderBtn"
                                    class="hidden px-2.5 py-1 text-sm font-bold rounded-lg bg-amber-600 hover:bg-amber-700 text-white cursor-pointer">
                                    Save Order
                                </button>
                            </div>
                            <div id="builderSidebarBatchBar"
                                class="hidden px-3 py-2 bg-brand/5 border-b border-brand/20 flex flex-wrap items-center gap-1.5">
                                <span id="builderSidebarSelectedCount" class="px-2 py-0.5 rounded-full bg-brand text-white text-sm font-bold">0</span>
                                <button type="button" id="builderSidebarLoadBtn"
                                    class="px-2 py-1 text-sm font-bold rounded bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer">Load</button>
                                <button type="button" id="builderSidebarDetachBtn"
                                    class="px-2 py-1 text-sm font-bold rounded bg-amber-50 border border-amber-200 text-amber-800 hover:bg-amber-100 cursor-pointer">Detach</button>
                                <button type="button" id="builderSidebarDeleteBtn"
                                    class="px-2 py-1 text-sm font-bold rounded bg-rose-50 border border-rose-200 text-rose-700 hover:bg-rose-100 cursor-pointer">Delete</button>
                                <button type="button" id="builderSidebarClearBtn"
                                    class="ml-auto text-sm font-semibold text-slate-500 hover:text-slate-800 cursor-pointer">Clear</button>
                            </div>
                            <div class="p-3">
                                <div class="flex flex-col gap-1.5 max-h-[400px] overflow-y-auto"
                                    id="builderSidebarNavigator">
                                    <div class="text-slate-400 text-center py-8 text-sm font-medium">
                                        <x-ui.icon name="layers" class="w-6 h-6 block mb-2 text-slate-350" />
                                        Add a question card to start
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Middle Question Builder Workspace -->
                <div class="lg:col-span-5 relative builder-workspace-scroller workspace-panel"
                    id="builderWorkspaceScroller">
                    <!-- Sticky Breadcrumb -->
                    <div class="sticky top-0 bg-white/95 backdrop-blur-xs border-b border-slate-200 pb-3 mb-4 pt-1 z-3 hidden"
                        id="builderInteractiveBreadcrumb">
                        <nav aria-label="breadcrumb">
                            <ol class="flex items-center gap-1.5 text-sm text-slate-500 mb-0">
                                <li class="flex items-center gap-1.5">
                                    <x-ui.icon name="journal-text" class="w-3.5 h-3.5 text-slate-400" />
                                    <span id="bc-test-title" class="truncate font-semibold text-slate-700 max-w-[100px]"
                                        title="Test">Test</span>
                                </li>
                                <li class="flex items-center gap-1.5">
                                    <span class="text-slate-450">/</span>
                                    <div class="relative inline-block text-left" x-data="{ open: false }"
                                        @click.outside="open = false">
                                        <span class="cursor-pointer font-semibold text-slate-700 hover:text-brand"
                                            @click="open = !open" id="bc-section-title">Section</span>
                                        <ul x-show="open" @click="open = false" x-transition style="display: none;"
                                            class="absolute left-0 z-50 mt-2 min-w-48 py-1 shadow-md border border-slate-250 rounded-xl text-sm bg-white text-slate-700"
                                            id="bc-section-dropdown"></ul>
                                    </div>
                                </li>
                                <li class="flex items-center gap-1.5">
                                    <span class="text-slate-450">/</span>
                                    <div class="relative inline-block text-left" x-data="{ open: false }"
                                        @click.outside="open = false">
                                        <span class="cursor-pointer font-bold text-brand hover:text-brand"
                                            @click="open = !open" id="bc-module-title">Module</span>
                                        <ul x-show="open" @click="open = false" x-transition style="display: none;"
                                            class="absolute left-0 z-50 mt-2 min-w-48 py-1 shadow-md border border-slate-250 rounded-xl text-sm bg-white text-slate-700"
                                            id="bc-module-dropdown"></ul>
                                    </div>
                                </li>
                            </ol>
                        </nav>
                    </div>

                    <div id="builderBlocksContainer" class="space-y-4">
                        <!-- Question blocks will be added here -->
                    </div>

                    <div>
                        <button type="button"
                            class="w-full py-3 border border-dashed border-brand/30 hover:border-brand hover:bg-[var(--color-brand-soft)] text-brand font-semibold text-sm rounded-xl flex items-center justify-center gap-2 cursor-pointer transition-all duration-150"
                            id="addBuilderBlockBtn">
                            <x-ui.icon name="plus-circle-fill" class="w-4 h-4" /> Add question card
                        </button>
                    </div>
                </div>

                <!-- Right Live Preview Drawer -->
                <div class="lg:col-span-4 live-preview-drawer">
                    <div class="sticky top-6">
                        <div
                            class="rounded-xl border border-slate-200 bg-white overflow-hidden flex flex-col live-preview-drawer-container">
                            <div class="px-4 py-3 bg-slate-50 border-b border-slate-200">
                                <h6 class="text-sm font-bold text-slate-600 flex items-center gap-2 mb-0">
                                    <x-ui.icon name="eye-fill" class="w-4 h-4 text-brand" /> Live preview
                                </h6>
                            </div>
                            <div class="p-4 overflow-y-auto grow bg-white" id="builderLivePreviewDrawer">
                                <div class="text-slate-400 text-center py-12 text-sm font-medium">
                                    <x-ui.icon name="file-earmark-richtext" class="w-8 h-8 block mb-2 text-slate-350" />
                                    A Bluebook-style preview appears as you write.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div
            class="builder-save-footer px-6 py-4 bg-white border-t border-slate-200 flex justify-between items-center gap-4">
            <span id="builderAutoSaveIndicator"
                class="text-slate-500 text-sm font-medium opacity-0 flex items-center gap-2" aria-live="polite">
                <x-ui.icon name="cloud-check" class="w-4 h-4 text-emerald-600" /> Draft saved at <span
                    class="time font-bold text-slate-800"></span>
            </span>
            <div class="flex gap-2">
                <button type="button"
                    class="px-4 py-2.5 bg-white border border-slate-200 text-slate-700 font-semibold text-sm rounded-lg hover:bg-slate-50 shadow-sm flex items-center justify-center gap-2 cursor-pointer transition-colors duration-150"
                    id="clearBuilderBtn">
                    <x-ui.icon name="trash" class="w-4 h-4" /> Clear all
                </button>
                <button type="button"
                    class="px-4 py-2.5 bg-white border border-slate-200 text-slate-700 font-semibold text-sm rounded-lg hover:bg-slate-50 shadow-sm flex items-center justify-center gap-2 cursor-pointer transition-colors duration-150"
                    id="clearUnchangedBtn" title="Clear opened questions with no modifications">
                    <x-ui.icon name="eraser" class="w-4 h-4" /> Clear unchanged
                </button>
                <button type="button"
                    class="px-5 py-2.5 bg-[var(--ui-action-bg)] hover:bg-[var(--ui-action-hover)] text-[var(--ui-action-fg)] font-semibold text-sm rounded-lg shadow-sm flex items-center justify-center gap-2 cursor-pointer transition-colors duration-150"
                    id="submitBuilderBtn" title="Shortcut: Ctrl+S">
                    <x-ui.icon name="cloud-arrow-up" class="w-4 h-4" /> Save questions
                </button>
            </div>
        </div>
    </div>
</div>
