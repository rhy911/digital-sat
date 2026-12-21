<x-layouts.admin ui="product" title="Content Suite">
    @push('styles')
        @vite(['resources/css/admin/test-builder.css'])
    @endpush

    @php
        $workspaceUrl = auth()->user()->role === 'admin' ? route('admin.teacher-applications.index') : route('home');
        $workspaceLabel = auth()->user()->role === 'admin' ? 'Admin workspace' : 'Home';
    @endphp

    <div data-test-builder-shell class="test-builder-shell flex bg-[var(--ds-bg)] text-[var(--ds-text-primary)] relative font-sans"
        x-data="{
            activeTab: (() => {
                const hashTab = window.location.hash.replace('#', '');
                const tabs = ['tests', 'builder', 'sections', 'modules', 'questions', 'question-reports', 'recycle-bin'];
                if (tabs.includes(hashTab)) return hashTab;
                const stored = sessionStorage.getItem('testDashboardActiveTab');
                return stored ? stored.replace('#', '') : 'tests';
            })(),
            mobileSidebarOpen: false,
            tabs: ['tests', 'builder', 'sections', 'modules', 'questions', 'question-reports', 'recycle-bin'],
            activateTab(tab) {
                if (tab !== 'builder' && window.confirmBuilderNavigation && !window.confirmBuilderNavigation()) {
                    return;
                }
                this.activeTab = tab;
                this.mobileSidebarOpen = false;
                history.replaceState(null, '', `${window.location.pathname}${window.location.search}#${tab}`);
            },
            focusNext() {
                let cur = this.tabs.indexOf(this.activeTab);
                let next = (cur + 1) % this.tabs.length;
                let nextBtn = document.getElementById(this.tabs[next] + '-tab');
                if (nextBtn) { nextBtn.focus();
                    nextBtn.click(); }
            },
            focusPrev() {
                let cur = this.tabs.indexOf(this.activeTab);
                let prev = (cur - 1 + this.tabs.length) % this.tabs.length;
                let prevBtn = document.getElementById(this.tabs[prev] + '-tab');
                if (prevBtn) { prevBtn.focus();
                    prevBtn.click(); }
            }
        }">
        <div id="alert-container" class="fixed top-6 right-6 z-50"></div>

        <!-- Mobile Sidebar Backdrop -->
        <div x-show="mobileSidebarOpen" x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0" @click="mobileSidebarOpen = false"
            class="fixed inset-0 z-30 bg-slate-900/50 lg:hidden" style="display: none;"></div>

        <!-- Sidebar Navigation -->
        <aside id="testDashboardSidebar"
            class="test-builder-sidebar h-screen bg-[var(--ds-rail-bg)] border-r border-[#1e293b]/70 flex flex-col shrink-0 text-slate-300 z-40 fixed inset-y-0 left-0 transform -translate-x-full transition-transform duration-200 lg:static lg:translate-x-0"
            :class="mobileSidebarOpen ? 'translate-x-0' : '-translate-x-full'"
            @keydown.escape.window="mobileSidebarOpen = false">
            <div class="test-builder-sidebar-header border-b border-white/15">
                <a href="{{ $workspaceUrl }}" class="test-builder-sidebar-brand flex flex-col gap-1 no-underline"
                    title="Return to {{ $workspaceLabel }}">
                    <span class="test-builder-sidebar-wordmark"><x-brand.wordmark size="sm"
                            tone="inverse" /></span>
                    <span
                        class="test-builder-sidebar-label text-sm text-slate-200 font-semibold">Content
                        Suite</span>
                </a>
                <button type="button" class="test-builder-sidebar-toggle" data-sidebar-toggle
                    aria-controls="testDashboardSidebar" aria-expanded="true" aria-label="Compact sidebar"
                    title="Compact sidebar">
                    <x-ui.icon name="layout-sidebar-inset" aria-hidden="true" />
                </button>
            </div>


            <nav class="flex-1 overflow-y-auto px-3 py-5" id="dashboardTabs" role="tablist"
                @keydown.arrow-down.prevent="focusNext()" @keydown.arrow-up.prevent="focusPrev()">
                <p class="test-builder-nav-group test-builder-sidebar-label">Authoring</p>
                <button
                    class="sidebar-link w-full text-left px-3 py-2.5 rounded-lg text-sm flex items-center gap-3 cursor-pointer"
                    :class="{ 'active': activeTab === 'tests' }" id="tests-tab" x-on:click="activateTab('tests')"
                    data-bs-target="#tests" type="button" role="tab"
                    :aria-selected="activeTab === 'tests' ? 'true' : 'false'" aria-controls="tests"
                    :tabindex="activeTab === 'tests' ? '0' : '-1'" title="Practice Tests">
                    <x-ui.icon name="journal-text" class="w-5 h-5" /><span class="test-builder-sidebar-label">Practice
                        Tests</span>
                </button>
                <button
                    class="sidebar-link-builder mt-1 w-full text-left px-3 py-2.5 rounded-lg text-sm flex items-center gap-3 cursor-pointer"
                    :class="{ 'active': activeTab === 'builder' }" id="builder-tab" x-on:click="activateTab('builder')"
                    data-bs-target="#builder" type="button" role="tab"
                    :aria-selected="activeTab === 'builder' ? 'true' : 'false'" aria-controls="builder"
                    :tabindex="activeTab === 'builder' ? '0' : '-1'" title="Easy Builder">
                    <x-ui.icon name="pencil-square" class="w-5 h-5" /><span class="test-builder-sidebar-label">Easy
                        Builder</span>
                </button>

                <p class="test-builder-nav-group test-builder-sidebar-label mt-6">Library</p>
                <button
                    class="sidebar-link w-full text-left px-3 py-2.5 rounded-lg text-sm flex items-center gap-3 cursor-pointer"
                    :class="{ 'active': activeTab === 'sections' }" id="sections-tab"
                    x-on:click="activateTab('sections')" data-bs-target="#sections" type="button" role="tab"
                    :aria-selected="activeTab === 'sections' ? 'true' : 'false'" aria-controls="sections"
                    :tabindex="activeTab === 'sections' ? '0' : '-1'" title="Sections">
                    <x-ui.icon name="folder2-open" class="w-5 h-5" /><span class="test-builder-sidebar-label">Sections</span>
                </button>
                <button
                    class="sidebar-link mt-1 w-full text-left px-3 py-2.5 rounded-lg text-sm flex items-center gap-3 cursor-pointer"
                    :class="{ 'active': activeTab === 'modules' }" id="modules-tab"
                    x-on:click="activateTab('modules')" data-bs-target="#modules" type="button" role="tab"
                    :aria-selected="activeTab === 'modules' ? 'true' : 'false'" aria-controls="modules"
                    :tabindex="activeTab === 'modules' ? '0' : '-1'" title="Modules">
                    <x-ui.icon name="box-seam" class="w-5 h-5" /><span class="test-builder-sidebar-label">Modules</span>
                </button>
                <button
                    class="sidebar-link mt-1 w-full text-left px-3 py-2.5 rounded-lg text-sm flex items-center gap-3 cursor-pointer"
                    :class="{ 'active': activeTab === 'questions' }" id="questions-tab"
                    x-on:click="activateTab('questions')" data-bs-target="#questions" type="button" role="tab"
                    :aria-selected="activeTab === 'questions' ? 'true' : 'false'" aria-controls="questions"
                    :tabindex="activeTab === 'questions' ? '0' : '-1'" title="Question Bank">
                    <x-ui.icon name="database" class="w-5 h-5" /><span class="test-builder-sidebar-label">Question
                        Bank</span>
                </button>
                <button
                    class="sidebar-link mt-1 w-full text-left px-3 py-2.5 rounded-lg text-sm flex items-center gap-3 cursor-pointer"
                    :class="{ 'active': activeTab === 'question-reports' }" id="question-reports-tab"
                    x-on:click="activateTab('question-reports')" data-bs-target="#question-reports" type="button" role="tab"
                    :aria-selected="activeTab === 'question-reports' ? 'true' : 'false'" aria-controls="question-reports"
                    :tabindex="activeTab === 'question-reports' ? '0' : '-1'" title="Question Reports">
                    <x-ui.icon name="flag" class="w-5 h-5" /><span class="test-builder-sidebar-label">Question Reports</span>
                    <span id="questionReportsOpenBadge" class="test-builder-sidebar-label ml-auto rounded-full bg-[var(--brand-gold)] px-2 py-0.5 text-xs font-extrabold text-[var(--brand-navy)]" @if(($openQuestionReportsCount ?? 0) <= 0) hidden @endif>{{ $openQuestionReportsCount ?? 0 }}</span>
                </button>
                <p class="test-builder-nav-group test-builder-sidebar-label mt-6">Recovery</p>
                <button
                    class="sidebar-link mt-1 w-full text-left px-3 py-2.5 rounded-lg text-sm flex items-center gap-3 cursor-pointer"
                    :class="{ 'active': activeTab === 'recycle-bin' }" id="recycle-bin-tab"
                    x-on:click="activateTab('recycle-bin')" data-bs-target="#recycle-bin" type="button" role="tab"
                    :aria-selected="activeTab === 'recycle-bin' ? 'true' : 'false'" aria-controls="recycle-bin"
                    :tabindex="activeTab === 'recycle-bin' ? '0' : '-1'" title="Recycle bin">
                    <x-ui.icon name="trash" class="w-5 h-5" /><span class="test-builder-sidebar-label">Recycle bin</span>
                </button>
            </nav>
        </aside>

        <!-- Main Content Area -->
        <main class="test-builder-main flex-1 flex flex-col bg-[var(--ds-bg)]">
            <!-- Modern Header inside Main Area -->
            <header
                class="test-builder-header flex justify-between items-center gap-4 border-b border-[#e2e8f0] z-10 bg-white text-[var(--ds-text-primary)]">
                <div class="flex min-w-0 items-center">
                    <button @click="mobileSidebarOpen = !mobileSidebarOpen"
                        class="lg:hidden p-2 text-slate-600 hover:text-slate-900 hover:bg-slate-100 rounded-lg mr-3 shrink-0"
                        aria-label="Open navigation menu" aria-controls="testDashboardSidebar"
                        :aria-expanded="mobileSidebarOpen ? 'true' : 'false'">
                        <x-ui.icon name="list" class="w-6 h-6" />
                    </button>
                    <div class="min-w-0">
                        <h1 id="dashboard-active-title"
                            class="truncate text-lg font-extrabold tracking-tight text-slate-900">Practice Tests</h1>
                        <p id="dashboard-active-description"
                            class="hidden truncate text-xs font-medium text-slate-600 md:block">Create and manage SAT
                            practice tests.</p>
                    </div>
                </div>
                @auth
                    <div class="flex items-center gap-2 shrink-0 sm:gap-3">
                        <x-ui.button variant="primary" aria-label="Create test"
                            x-on:click="if (!window.confirmBuilderNavigation || window.confirmBuilderNavigation()) $dispatch('open-modal', 'createTestWizardModal')">
                            <x-slot:icon>
                                <x-ui.icon name="plus-lg" class="w-3.5 h-3.5" />
                            </x-slot:icon>
                            <span class="hidden sm:inline">Create test</span>
                        </x-ui.button>
                        <div class="hidden sm:flex flex-col text-right">
                            <span
                                class="text-sm font-bold text-slate-800 leading-none">{{ auth()->user()->name ?? (auth()->user()->username ?? auth()->user()->email) }}</span>
                            <span
                                class="text-[10px] text-brand font-extrabold uppercase tracking-widest mt-1.5 flex items-center gap-2 justify-end">
                                <span class="w-1.5 h-1.5 rounded-full bg-brand"></span>
                                {{ auth()->user()->role === 'teacher' ? 'Teacher' : 'Administrator' }}
                            </span>
                        </div>
                        <div class="hidden sm:block w-px h-8 bg-slate-200"></div>
                        <div class="flex items-center gap-2">
                            <a href="{{ $workspaceUrl }}"
                                class="text-slate-500 hover:text-brand flex items-center justify-center w-10 h-10 rounded-xl hover:bg-slate-100"
                                title="Return to {{ $workspaceLabel }}" aria-label="Return to {{ $workspaceLabel }}">
                                <x-ui.icon name="house" class="w-5 h-5" />
                            </a>
                            <form id="logoutForm" action="{{ route('logout') }}" method="POST">
                                @csrf
                                <button type="submit"
                                    class="text-slate-500 hover:text-rose-600 flex items-center justify-center w-10 h-10 rounded-xl hover:bg-slate-100 cursor-pointer"
                                    title="Logout" aria-label="Logout">
                                    <x-ui.icon name="box-arrow-right" class="w-5 h-5" />
                                </button>
                            </form>
                        </div>
                    </div>
                @endauth
            </header>

            <div class="test-builder-content">
                <div class="tab-content test-builder-tab-content" id="dashboardTabContent">
                    <x-admin.test-builder.tests-tab :tests="$tests" />
                    <x-admin.test-builder.sections-tab :tests="$tests" />
                    <x-admin.test-builder.modules-tab :tests="$tests" :all-modules="$allModules" />
                    <x-admin.test-builder.questions-tab :tests="$tests" :questions="$questions" :questions-total="$questionsTotal" />
                    <x-admin.test-builder.question-reports-tab />
                    <x-admin.test-builder.builder-tab :tests="$tests" />
                    <x-admin.test-builder.recycle-bin-tab />
                </div>
            </div>
        </main>
    </div>

    <x-admin.test-builder.modals />
    <x-admin.test-builder.quick-author-wizard />

    @push('scripts')
        <script>
            window.__currentUserRole = "{{ auth()->user()->role }}";
            window.__currentUserId = {{ auth()->id() }};
            window.TestDashboardConfig = {
                SNAPSHOT_URL: "{{ route('home-dashboard.snapshot') }}",
                QUESTIONS_LIST_URL: "{{ route('home-dashboard.questions.list') }}",
                QUESTIONS_SEARCH_URL: "{{ route('home-dashboard.questions.search') }}",
                BULK_PREVIEW_URL: "{{ route('home-dashboard.questions.bulk-preview') }}",
                ZIP_BULK_PREVIEW_URL: "{{ route('home-dashboard.questions.bulk-zip-preview') }}",
                ZIP_BULK_URL: "{{ route('home-dashboard.questions.bulk-zip') }}",
                BULK_STORE_URL: "{{ route('home-dashboard.questions.bulk-store') }}",
                QUESTIONS_EXPORT_URL: "{{ route('home-dashboard.questions.export') }}",
                QUESTIONS_BATCH_UPDATE_URL: "{{ route('home-dashboard.questions.batch-update') }}",
                QUESTIONS_BATCH_DELETE_URL: "{{ route('home-dashboard.questions.batch-delete') }}",
                QUESTIONS_BATCH_ATTACH_URL: "{{ route('home-dashboard.questions.batch-attach') }}",
                QUESTIONS_BATCH_DETACH_URL: "{{ route('home-dashboard.questions.batch-detach') }}",
                QUESTION_DETACH_URL_TEMPLATE: "{{ route('home-dashboard.questions.detach', ['id' => '__ID__'], false) }}",
                MEDIA_UPLOAD_URL: "{{ route('home-dashboard.media.upload') }}",
                TESTS_STORE_URL: "{{ route('home-dashboard.tests.store') }}",
                TESTS_BATCH_STATUS_URL: "{{ route('home-dashboard.tests.batch-status') }}",
                TESTS_BATCH_DELETE_URL: "{{ route('home-dashboard.tests.batch-delete') }}",
                TEST_EXPORT_URL_TEMPLATE: "{{ route('home-dashboard.tests.export', ['id' => '__ID__'], false) }}",
                SECTIONS_STORE_URL: "{{ route('home-dashboard.sections.store') }}",
                MODULES_STORE_URL: "{{ route('home-dashboard.modules.store') }}",
                MODULES_BATCH_UPDATE_URL: "{{ route('home-dashboard.modules.batch-update') }}",
                MODULES_BATCH_DELETE_URL: "{{ route('home-dashboard.modules.batch-delete') }}",
                MODULE_REORDER_QUESTIONS_URL_TEMPLATE: "{{ route('home-dashboard.modules.reorder-questions', ['id' => '__ID__'], false) }}",
                MODULE_EXPORT_URL_TEMPLATE: "{{ route('home-dashboard.modules.export', ['id' => '__ID__'], false) }}",
                QUESTIONS_ATTACH_URL: "{{ route('home-dashboard.questions.attach') }}",
                TEACHERS_SEARCH_URL: "{{ route('home-dashboard.teachers.search') }}",
                TEST_UPDATE_URL_TEMPLATE: "{{ route('home-dashboard.tests.update', ['id' => '__ID__'], false) }}",
                SECTION_UPDATE_URL_TEMPLATE: "{{ route('home-dashboard.sections.update', ['id' => '__ID__'], false) }}",
                MODULE_UPDATE_URL_TEMPLATE: "{{ route('home-dashboard.modules.update', ['id' => '__ID__'], false) }}",
                QUESTION_UPDATE_URL_TEMPLATE: "{{ route('home-dashboard.questions.update', ['id' => '__ID__'], false) }}",
                RECYCLE_BIN_URL: "{{ route('home-dashboard.recycle-bin.index') }}",
                RECYCLE_BIN_BATCH_RESTORE_URL: "{{ route('home-dashboard.recycle-bin.batch-restore') }}",
                RECYCLE_BIN_BATCH_DELETE_URL: "{{ route('home-dashboard.recycle-bin.batch-delete') }}",
                RECYCLE_BIN_RESTORE_URL_TEMPLATE: "{{ route('home-dashboard.recycle-bin.restore', ['type' => '__TYPE__', 'id' => '__ID__'], false) }}",
                RECYCLE_BIN_CLEAR_URL: "{{ route('home-dashboard.recycle-bin.destroy-all') }}",
                RECYCLE_BIN_DELETE_URL_TEMPLATE: "{{ route('home-dashboard.recycle-bin.destroy', ['type' => '__TYPE__', 'id' => '__ID__'], false) }}",
                QUESTION_REPORTS_URL: "{{ route('home-dashboard.question-reports.index') }}",
                QUESTION_REPORT_DECIDE_URL_TEMPLATE: "{{ route('home-dashboard.question-reports.decide', ['questionReport' => '__ID__'], false) }}",
                BASE_URL: "/admin",
                QUESTIONS_PER_PAGE: 30,
                {{-- Served from config/sat_taxonomy.php so the builder, the importer and the
                     docs cannot drift apart on what counts as a valid skill. --}}
                SKILL_TAXONOMY: @json(\App\Support\SatTaxonomy::all())
            };
        </script>
        @vite(['resources/js/test-dashboard.js'])
        <script>
            document.addEventListener('DOMContentLoaded', () => {
                const logoutForm = document.getElementById('logoutForm');
                if (logoutForm && typeof window.initAjaxLogout === 'function') {
                    window.initAjaxLogout({
                        formEl: logoutForm,
                        redirectTo: '/signin'
                    });
                }
            });
        </script>
    @endpush
</x-layouts.admin>
