import { TEST_DASHBOARD_TAB_KEY, SECTIONS_STORE_URL, MODULES_STORE_URL } from './core/config.js';
import './core/examples.js';
import { showAlert, showCustomConfirm } from './utils/custom-alert.js';
import { captureTomSelectPreservation, initTomSelectOn } from './utils/tomselect.js';
import { loadHeavyDependencies } from './utils/script-loader.js';
import { removeMediaFromEditModal } from './ui/editors.js';
import { initModulesSearch } from './components/modules.js';
import { initQuestionsBatchActions, openEditQuestionModal } from './components/questions.js';
import {
    addBuilderBlock, clearBuilderWorkspace, fetchModuleQuestions, submitBuilderQuestions,
    handleClearBuilder, restoreBuilderDraft, clearUnchangedQuestions, hasUnsavedChanges
} from './components/builder.js';
import { initQuickAuthorWizard } from './components/wizard.js';
import * as BulkImport from './components/bulk-import.js';
import './ui/sidebar.js';
import {
    rememberTestDashboardTab, renderActiveTab, refreshQuestionsTableOnly,
    refreshTestDashboardData, updateQuestionsFilter, resetQuestionsFilter
} from './dashboard-data.js';
import { initTestDashboardDelegatedActions } from './dashboard-crud-actions.js';
import { initRecycleBin } from './components/recycle-bin.js';
import { initQuestionReports } from './components/question-reports.js';
import { initEditQuestionModal } from './edit-question-modal.js';
import { initBladeGlobalHelpers } from './blade-globals.js';

document.addEventListener('DOMContentLoaded', async function () {
    // Expose to window for global access immediately
    window.refreshTestDashboardData = async function (preserve = null) {
        rememberTestDashboardTab();
        return refreshTestDashboardData(preserve || captureTomSelectPreservation(null));
    };
    window.removeMediaFromEditModal = removeMediaFromEditModal;
    window.addBuilderBlock = addBuilderBlock;
    window.showCustomConfirm = showCustomConfirm;

    initBladeGlobalHelpers();
    initEditQuestionModal();

    await loadHeavyDependencies();

    // Generic form setup
    function setupForm(formId, url) {
        const form = document.getElementById(formId);
        if (!form) return;
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            const formData = new FormData(this);
            const data = Object.fromEntries(formData.entries());
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify(data)
                });
                const result = await response.json();
                if (response.ok) {
                    showAlert('success', result.message || 'Created successfully!');
                    const preserve = captureTomSelectPreservation(this);
                    this.reset();
                    await refreshTestDashboardData(preserve);

                    // Auto-close offcanvas if form is inside one
                    const offcanvas = this.closest('[id$="Offcanvas"]');
                    if (offcanvas) {
                        window.dispatchEvent(new CustomEvent('close-offcanvas', { detail: offcanvas.id }));
                    }
                } else {
                    let msg = result.message || 'Validation failed';
                    if (result.errors) msg = Object.values(result.errors).flat().join(' ');
                    showAlert('danger', msg);
                }
            } catch (error) { showAlert('danger', 'Network error: ' + error.message); }
        });
    }

    setupForm('sectionForm', SECTIONS_STORE_URL);
    setupForm('moduleForm', MODULES_STORE_URL);

    // Initializations
    initTestDashboardDelegatedActions();
    initRecycleBin();
    initQuestionReports();
    initModulesSearch();

    document.querySelectorAll('#dashboardTabs .sidebar-link, #dashboardTabs .sidebar-link-builder').forEach(btn => {
        btn.addEventListener('click', (e) => {
            const target = btn.getAttribute('data-bs-target');
            if (target) {
                sessionStorage.setItem(TEST_DASHBOARD_TAB_KEY, target);
                requestAnimationFrame(() => {
                    setTimeout(() => {
                        renderActiveTab(target);
                    }, 50);
                });
            }
        });
    });

    const tomSelectEls = Array.from(document.querySelectorAll('.tom-select')).filter(el => !el.classList.contains('tom-select-remote-question'));
    function initTomSelectBatch(index = 0) {
        if (index >= tomSelectEls.length) return;
        const batchSize = 5;
        for (let i = 0; i < batchSize && index + i < tomSelectEls.length; i++) {
            initTomSelectOn(tomSelectEls[index + i]);
        }
        setTimeout(() => initTomSelectBatch(index + batchSize), 0);
    }
    initTomSelectBatch();

    document.getElementById('addBuilderBlockBtn')?.addEventListener('click', addBuilderBlock);

    // Clear All button
    document.getElementById('clearBuilderBtn')?.addEventListener('click', handleClearBuilder);

    // Clear Unchanged button
    document.getElementById('clearUnchangedBtn')?.addEventListener('click', clearUnchangedQuestions);

    // Save All button
    document.getElementById('submitBuilderBtn')?.addEventListener('click', submitBuilderQuestions);

    document.getElementById('builderPreviewToggle')?.addEventListener('click', event => {
        const preview = document.querySelector('#builderMainGrid .live-preview-drawer');
        if (!preview) return;
        const open = preview.classList.toggle('is-open');
        event.currentTarget.setAttribute('aria-expanded', String(open));
        event.currentTarget.querySelector('span').textContent = open ? 'Hide preview' : 'Show preview';
        if (open) {
            const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
            requestAnimationFrame(() => preview.scrollIntoView({ behavior, block: 'nearest' }));
        }
    });

    // Dismiss tips banner
    document.getElementById('builderDismissInstructionsBtn')?.addEventListener('click', function () {
        localStorage.setItem('test_builder_instructions_dismissed', 'true');
        const banner = this.closest('.bg-brand-soft');
        if (banner) {
            banner.remove();
        }
    });

    // Module ID select change handler with unsaved changes guard
    let previousBuilderModuleId = document.getElementById('builderModuleId')?.value || '';
    let builderModuleChangeGeneration = 0;

    function syncCachedBuilderModuleId(id = null) {
        previousBuilderModuleId = String(id ?? document.getElementById('builderModuleId')?.value ?? '');
    }

    window.addEventListener('builder-module-synced', (e) => {
        if (e.detail?.moduleId) {
            syncCachedBuilderModuleId(e.detail.moduleId);
        }
    });

    document.getElementById('builderModuleId')?.addEventListener('change', async (e) => {
        const newModuleId = e.target.value;
        const currentGen = ++builderModuleChangeGeneration;
        if (hasUnsavedChanges()) {
            const confirmed = await showCustomConfirm(
                'You have unsaved changes in the builder workspace. Switching modules will discard them. Continue?',
                'warning',
                'Discard Unsaved Changes'
            );
            if (! confirmed) {
                const sel = document.getElementById('builderModuleId');
                if (sel?.tomselect) {
                    sel.tomselect.setValue(previousBuilderModuleId, true);
                } else if (sel) {
                    sel.value = previousBuilderModuleId;
                }
                return;
            }
        }
        if (currentGen !== builderModuleChangeGeneration || document.getElementById('builderModuleId')?.value !== newModuleId) {
            return;
        }
        previousBuilderModuleId = newModuleId;
        clearBuilderWorkspace();
        if (newModuleId) {
            const restored = await restoreBuilderDraft(newModuleId);
            if (currentGen !== builderModuleChangeGeneration || document.getElementById('builderModuleId')?.value !== newModuleId) {
                return;
            }
            if (!restored) {
                await fetchModuleQuestions(newModuleId);
            }
        }
    });

    initQuickAuthorWizard({
        onCreated: async test => {
            const sections = [...(test.sections || [])].sort((a, b) => (a.order || 0) - (b.order || 0));
            const firstModule = sections
                .flatMap(section => [...(section.modules || [])].sort((a, b) => (a.order || 0) - (b.order || 0)))
                .find(Boolean);

            if (!firstModule) throw new Error('Draft created, but no module was returned. Open it from Practice Tests.');

            await refreshTestDashboardData({ builderModuleId: String(firstModule.id) });
            const builderTab = document.getElementById('builder-tab');
            builderTab?.click();
            sessionStorage.setItem(TEST_DASHBOARD_TAB_KEY, '#builder');

            const moduleSelect = document.getElementById('builderModuleId');
            if (moduleSelect?.tomselect) {
                moduleSelect.tomselect.setValue(String(firstModule.id), true);
            } else if (moduleSelect) {
                moduleSelect.value = String(firstModule.id);
            }
            syncCachedBuilderModuleId(firstModule.id);

            clearBuilderWorkspace();
            await fetchModuleQuestions(firstModule.id);
            return document.getElementById('addBuilderBlockBtn');
        },
    });
    BulkImport.initBulkImport();
    initQuestionsBatchActions();

    // Question Bank Filters Event Listeners
    const applyFilterBtn = document.getElementById('questionsTableFilterBtn');
    const clearFilterBtn = document.getElementById('questionsTableFilterClearBtn');

    if (applyFilterBtn) {
        applyFilterBtn.addEventListener('click', async function () {
            const query = document.getElementById('questionsTableFilter')?.value || '';
            const section = document.getElementById('questionsTableSectionFilter')?.value || '';
            const status = document.getElementById('questionsTableStatusFilter')?.value || '';
            const difficulty = document.getElementById('questionsTableDifficultyFilter')?.value || '';
            const domain = document.getElementById('questionsTableDomainFilter')?.value || '';
            const pretest = document.getElementById('questionsTablePretestFilter')?.value || '';

            const moduleFilterEl = document.getElementById('questionsTableModuleFilter');
            const module = moduleFilterEl
                ? (moduleFilterEl.tomselect ? moduleFilterEl.tomselect.getValue() : moduleFilterEl.value)
                : '';

            updateQuestionsFilter({ query, section, status, module, difficulty, domain, pretest, page: 1 });
            try {
                await refreshQuestionsTableOnly();
            } catch (err) {
                showAlert('danger', 'Filter failed: ' + err.message);
            }
        });
    }

    document.getElementById('questionsPerPageSelect')?.addEventListener('change', async function (e) {
        updateQuestionsFilter({ per_page: Number(e.target.value) || 30, page: 1 });
        try {
            await refreshQuestionsTableOnly();
        } catch (err) {
            showAlert('danger', 'Failed updating page size: ' + err.message);
        }
    });

    if (clearFilterBtn) {
        clearFilterBtn.addEventListener('click', async function () {
            const filterInput = document.getElementById('questionsTableFilter');
            const secFilter = document.getElementById('questionsTableSectionFilter');
            const statusFilter = document.getElementById('questionsTableStatusFilter');
            const modFilter = document.getElementById('questionsTableModuleFilter');
            const diffFilter = document.getElementById('questionsTableDifficultyFilter');
            const domainFilter = document.getElementById('questionsTableDomainFilter');
            const pretestFilter = document.getElementById('questionsTablePretestFilter');

            if (filterInput) filterInput.value = '';
            if (secFilter) secFilter.value = '';
            if (statusFilter) statusFilter.value = '';
            if (diffFilter) diffFilter.value = '';
            if (domainFilter) domainFilter.value = '';
            if (pretestFilter) pretestFilter.value = '';
            if (modFilter) {
                if (modFilter.tomselect) modFilter.tomselect.setValue('', true);
                else modFilter.value = '';
            }

            resetQuestionsFilter();

            try {
                await refreshQuestionsTableOnly();
            } catch (err) {
                showAlert('danger', 'Reset failed: ' + err.message);
            }
        });
    }

    document.getElementById('questionsShowSharedToggle')?.addEventListener('change', async function () {
        updateQuestionsFilter({ page: 1 });
        try {
            await refreshQuestionsTableOnly();
        } catch (err) {
            showAlert('danger', 'Filter failed: ' + err.message);
        }
    });

    // Global click handler to manage actions-dropdown menus
    document.addEventListener('click', function (e) {
        const trigger = e.target.closest('[data-dropdown-trigger]');
        const openMenus = document.querySelectorAll('.actions-dropdown .dropdown-menu:not(.hidden)');

        if (trigger) {
            e.preventDefault();
            e.stopPropagation();
            const dropdown = trigger.closest('.actions-dropdown');
            const menu = dropdown?.querySelector('.dropdown-menu');

            openMenus.forEach(m => {
                if (m !== menu) m.classList.add('hidden');
            });

            if (menu) {
                const isOpening = menu.classList.contains('hidden');
                menu.classList.toggle('hidden');
                const isOpen = !menu.classList.contains('hidden');
                trigger.setAttribute('aria-expanded', String(isOpen));

                if (isOpen) {
                    const rect = trigger.getBoundingClientRect();
                    const menuHeight = menu.offsetHeight || 80;
                    const menuWidth = menu.offsetWidth || 140;

                    menu.style.position = 'fixed';
                    menu.style.right = 'auto';
                    menu.style.left = (rect.right - menuWidth) + 'px';

                    if (rect.bottom + menuHeight + 8 > window.innerHeight) {
                        menu.style.top = (rect.top - menuHeight - 4) + 'px';
                    } else {
                        menu.style.top = (rect.bottom + 4) + 'px';
                    }
                }
            }
        } else {
            openMenus.forEach(m => {
                m.classList.add('hidden');
                const trig = m.closest('.actions-dropdown')?.querySelector('[data-dropdown-trigger]');
                if (trig) trig.setAttribute('aria-expanded', 'false');
            });
        }
    });

    // Close actions-dropdown menus on scroll to keep fixed positioning aligned
    document.addEventListener('scroll', function () {
        const openMenus = document.querySelectorAll('.actions-dropdown .dropdown-menu:not(.hidden)');
        openMenus.forEach(menu => {
            menu.classList.add('hidden');
            const trigger = menu.closest('.actions-dropdown')?.querySelector('[data-dropdown-trigger]');
            if (trigger) trigger.setAttribute('aria-expanded', 'false');
        });
    }, true);

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        document.querySelectorAll('.actions-dropdown .dropdown-menu:not(.hidden)').forEach(menu => {
            menu.classList.add('hidden');
            const trigger = menu.closest('.actions-dropdown')?.querySelector('[data-dropdown-trigger]');
            if (trigger) trigger.setAttribute('aria-expanded', 'false');
        });
    });

    // Apply quick-navigate deep links before the initial dashboard fetch.
    const urlParams = new URLSearchParams(window.location.search);
    const digits = (k) => (/^\d+$/.test(urlParams.get(k) || '') ? urlParams.get(k) : '');
    const editQuestionId = digits('edit_question');
    const moduleIdParam = !editQuestionId ? digits('module_id') : '';
    const testSearchParam = urlParams.get('test_search') || '';
    const focusParam = urlParams.get('focus') || '';

    const preserve = captureTomSelectPreservation(null);
    if (editQuestionId) {
        const filterInput = document.getElementById('questionsTableFilter');
        if (filterInput) filterInput.value = editQuestionId;
        updateQuestionsFilter({ query: editQuestionId, page: 1 });
    } else if (moduleIdParam) {
        updateQuestionsFilter({ module: moduleIdParam, page: 1 });
        preserve.questionsTableModuleFilter = moduleIdParam;
    }
    if (testSearchParam) {
        const testSearchInput = document.getElementById('testsTableSearch');
        if (testSearchInput) testSearchInput.value = testSearchParam;
    }
    if (editQuestionId || moduleIdParam || testSearchParam || focusParam) {
        history.replaceState(null, '', window.location.pathname + window.location.hash);
    }

    // Start data fetch
    refreshTestDashboardData(preserve)
        .then(async () => {
            await restoreBuilderDraft();
            syncCachedBuilderModuleId();

            // Check if builderModuleId has a value and load questions if empty
            const modSelect = document.getElementById('builderModuleId');
            if (modSelect && modSelect.tomselect) {
                const modId = modSelect.tomselect.getValue();
                if (modId && (!window.__builderExistingQuestions || window.__builderExistingQuestions.length === 0)) {
                    fetchModuleQuestions(modId);
                }
            }

            if (editQuestionId) {
                await openEditQuestionModal(editQuestionId, focusParam);
            }
        })
        .catch(err => console.error('Initial dashboard load failed:', err));
});
