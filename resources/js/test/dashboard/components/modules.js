import { escapeHtml, capitalizeFirstLetter } from '../utils/text.js';
import { showTableLoader, hideTableLoader } from '../utils/table-loader.js';
import { showAlert, showCustomConfirm } from '../utils/custom-alert.js';
import { createBulkSelection } from '../utils/bulk-select.js';
import { captureTomSelectPreservation } from '../utils/tomselect.js';
import { icon } from '../../../shared/icons.js';
import {
    BASE_URL,
    MODULE_UPDATE_URL_TEMPLATE,
    MODULES_BATCH_UPDATE_URL,
    MODULES_BATCH_DELETE_URL,
    MODULE_EXPORT_URL_TEMPLATE,
    dashboardJsonResponse,
    dashboardJsonFetch,
    dashboardJsonWithCapacityConfirm,
    dashboardResourceUrl,
} from '../core/config.js';

const modulesSelection = createBulkSelection({
    containerSelector: '#modulesTableBody',
    checkboxSelector: '.module-select-cb',
    selectAllSelector: '#modulesSelectAll',
    barSelector: '#modulesBatchBar',
    countSelector: '#modulesSelectedCount',
    keyAttr: 'data-id',
});

function moduleUpdateUrl(moduleId) {
    return dashboardResourceUrl(MODULE_UPDATE_URL_TEMPLATE, 'modules', moduleId);
}

function moduleExportUrl(moduleId, format) {
    return `${dashboardResourceUrl(MODULE_EXPORT_URL_TEMPLATE, 'modules', moduleId)}?format=${encodeURIComponent(format)}`;
}

export function moduleDifficultyBadgeClass(level) {
    if (level === 'hard') {
        return 'status-chip-archived text-rose-700 bg-rose-50 border-rose-100';
    }
    if (level === 'easy') {
        return 'status-chip-active text-emerald-700 bg-emerald-50 border-emerald-100';
    }
    return 'status-chip-shared text-brand bg-[var(--color-brand-soft)] border-brand/20';
}

let localAllModules = [];

function renderModuleRowHtml(mod) {
    const diffClass = moduleDifficultyBadgeClass(mod.difficulty_level);

    let linkedHtml = '';
    const sections = mod.sections || [];
    if (sections.length === 0) {
        linkedHtml = '<span class="status-chip status-chip-readonly">'
            + icon('unlock', 'w-4 h-4 mr-1.5') + ' Standalone'
            + '</span>';
    } else {
        linkedHtml = '<div class="flex flex-col gap-1.5">' + sections.map(function (sec) {
            const testTitle = (sec.test && sec.test.title) ? sec.test.title : 'Test';
            return '<div>'
                + '<span class="status-chip status-chip-shared">'
                + icon('tag', 'w-4 h-4 mr-1.5') + ' ' + escapeHtml(testTitle) + ' &raquo; <span class="ml-1 opacity-90 text-slate-800 font-medium normal-case">' + escapeHtml(sec.name) + '</span>'
                + '</span>'
                + '</div>';
        }).join('') + '</div>';
    }

    const isOwner = mod.created_by === window.__currentUserId || window.__currentUserRole === 'admin';
    const creatorName = mod.created_by_name || (mod.creator ? (mod.creator.username || mod.creator.email) : 'Admin');

    const createdByHtml = '<span class="text-sm font-semibold text-slate-600 truncate max-w-[110px] block" title="' + escapeHtml(creatorName) + '">' + escapeHtml(creatorName) + '</span>';

    const publicHtml = isOwner
        ? '<div class="flex items-center justify-center"><input type="checkbox" data-id="' + escapeHtml(mod.id) + '" class="w-4 h-4 text-brand border-slate-300 bg-white rounded cursor-pointer module-public-toggle" ' + (mod.is_public ? 'checked' : '') + ' title="' + (mod.is_public ? 'Public (Click to make Private)' : 'Private (Click to make Public)') + '" aria-label="Toggle public visibility"></div>'
        : '<div class="flex items-center justify-center"><input type="checkbox" checked disabled class="w-4 h-4 text-slate-500 border-slate-200 bg-slate-100 rounded cursor-not-allowed opacity-60" title="Shared (View only)" aria-label="Shared resource"></div>';

    const selectHtml = isOwner
        ? '<div class="flex items-center justify-center"><input type="checkbox" data-id="' + escapeHtml(mod.id) + '" class="w-4 h-4 text-brand border-slate-300 bg-white rounded cursor-pointer module-select-cb" aria-label="Select module ' + escapeHtml(mod.id) + '"></div>'
        : '';

    const actionsHtml = isOwner
        ? '<div class="actions-dropdown">'
          + '<button type="button" class="px-2.5 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white text-slate-700 cursor-pointer hover:bg-slate-50 flex items-center gap-1" data-dropdown-trigger="true" aria-expanded="false" aria-label="Toggle actions menu">'
          + 'Actions ' + icon('chevron-down', 'w-2.5 h-2.5')
          + '</button>'
          + '<div class="dropdown-menu hidden">'
          + '<button type="button" class="dropdown-item edit-module-btn" data-id="' + escapeHtml(mod.id) + '" data-key="' + escapeHtml(mod.key || '') + '" data-module-number="' + escapeHtml(mod.module_number) + '" data-difficulty-level="' + escapeHtml(mod.difficulty_level || 'standard') + '" data-duration-minutes="' + escapeHtml(mod.duration_minutes) + '" data-total-questions="' + escapeHtml(mod.total_questions) + '" data-is-public="' + (mod.is_public ? '1' : '0') + '">' + icon('pencil', 'w-4 h-4 mr-2') + ' Edit</button>'
          + '<button type="button" class="dropdown-item reuse-module-btn" data-id="' + escapeHtml(mod.id) + '" data-section-id="' + escapeHtml((sections[0] && sections[0].id) || '') + '">' + icon('copy', 'w-4 h-4 mr-2') + 'Reuse in test</button>'
          + '<button type="button" class="dropdown-item clone-module-btn" data-id="' + escapeHtml(mod.id) + '">' + icon('copy', 'w-4 h-4 mr-2') + ' Clone</button>'
          + '<div class="border-t border-slate-100 my-1"></div>'
          + '<a class="dropdown-item" href="' + moduleExportUrl(mod.id, 'json') + '">' + icon('file-earmark-code', 'w-4 h-4 mr-2') + ' Export JSON</a>'
          + '<a class="dropdown-item" href="' + moduleExportUrl(mod.id, 'csv') + '">' + icon('file-earmark-spreadsheet', 'w-4 h-4 mr-2') + ' Export CSV</a>'
          + '<a class="dropdown-item" href="' + moduleExportUrl(mod.id, 'zip') + '">' + icon('file-earmark-zip', 'w-4 h-4 mr-2') + ' Export ZIP</a>'
          + '<div class="border-t border-slate-100 my-1"></div>'
          + '<button type="button" class="dropdown-item text-danger delete-module-btn" data-id="' + escapeHtml(mod.id) + '">' + icon('trash', 'w-4 h-4 mr-2') + ' Delete</button>'
          + '</div>'
          + '</div>'
        : '<button type="button" class="min-h-9 rounded-lg border border-slate-300 bg-white px-3 text-sm font-bold text-slate-700 hover:bg-slate-50 reuse-module-btn" data-id="' + escapeHtml(mod.id) + '" data-section-id="' + escapeHtml((sections[0] && sections[0].id) || '') + '">Reuse</button>';

    const rowClass = isOwner ? '' : 'row-shared';

    return '<tr class="' + rowClass + '">'
        + '<td class="text-center">' + selectHtml + '</td>'
        + '<td class="font-semibold text-slate-500 text-center">' + escapeHtml(mod.id) + '</td>'
        + '<td>' + linkedHtml + '</td>'
        + '<td class="text-center">'
        + '<span class="status-chip status-chip-readonly">Module ' + escapeHtml(mod.module_number) + '</span>'
        + '</td>'
        + '<td class="text-center">'
        + '<span class="status-chip border ' + diffClass + '">'
        + escapeHtml(capitalizeFirstLetter(mod.difficulty_level))
        + '</span>'
        + '</td>'
        + '<td>' + createdByHtml + '</td>'
        + '<td class="text-center">' + publicHtml + '</td>'
        + '<td class="font-bold text-slate-700 text-center">' + escapeHtml(mod.duration_minutes) + '<span class="text-sm ml-1 font-normal text-slate-500">min</span></td>'
        + '<td class="text-center font-bold text-sm">'
        + (() => {
            const qCount = Number(mod.questions_count !== undefined ? mod.questions_count : 0);
            const qLimit = Number(mod.total_questions ?? 0);
            const isOver = qLimit > 0 && qCount > qLimit;
            return '<span class="' + (isOver ? 'text-amber-700' : 'text-slate-900') + ' font-extrabold">' + qCount + '</span>'
                + '<span class="text-slate-500 font-normal"> / ' + escapeHtml(mod.total_questions) + '</span>'
                + (isOver ? '<span class="ml-1.5 inline-flex items-center px-2 py-0.5 rounded-full text-sm font-bold bg-amber-50 text-amber-700 border border-amber-200">Over (+' + (qCount - qLimit) + ')</span>' : '');
        })()
        + '</td>'
        + '<td class="text-center">' + actionsHtml + '</td>'
        + '</tr>';
}

let currentModulesData = null;
let currentModulesRenderId = 0;
let currentFilteredModules = [];

if (typeof window.__tdModulesPage === 'undefined') {
    window.__tdModulesPage = 1;
}
if (typeof window.__tdModulesPerPage === 'undefined') {
    window.__tdModulesPerPage = 30;
}

function _renderModulesChunked(tbody, items, emptyHtml) {
    currentModulesRenderId++;
    const renderId = currentModulesRenderId;

    if (!items.length) {
        tbody.innerHTML = emptyHtml;
        modulesSelection.syncDom();
        return;
    }

    tbody.innerHTML = '';
    let index = 0;
    const chunkSize = 20;

    function renderChunk() {
        if (renderId !== currentModulesRenderId) return; // Abort if a new render started

        const chunk = items.slice(index, index + chunkSize);
        if (!chunk.length) {
            modulesSelection.syncDom();
            return;
        }

        tbody.insertAdjacentHTML('beforeend', chunk.map(renderModuleRowHtml).join(''));
        index += chunkSize;

        if (index < items.length) {
            requestAnimationFrame(() => setTimeout(renderChunk, 0));
        } else {
            modulesSelection.syncDom();
        }
    }

    renderChunk();
}

function renderModulesPage() {
    const tbody = document.getElementById('modulesTableBody');
    if (!tbody) return;

    const page = window.__tdModulesPage || 1;
    const perPage = window.__tdModulesPerPage || 30;

    const start = (page - 1) * perPage;
    const end = page * perPage;
    const sliced = currentFilteredModules.slice(start, end);

    const emptyHtml = '<tr>'
        + '<td colspan="10" class="px-6 py-20 text-center">'
        + '<div class="flex flex-col items-center justify-center">'
        + '<div class="w-20 h-20 rounded-full bg-slate-50 border border-slate-200 flex items-center justify-center mb-6">'
        + icon('inbox', 'w-10 h-10 text-slate-500')
        + '</div>'
        + '<h4 class="text-lg font-bold text-slate-800">No modules found</h4>'
        + '<p class="text-sm text-slate-500 mt-1 max-w-xs mx-auto">Create one module, then link it to any section that should use it.</p>'
        + '<button class="mt-8 px-5 py-2.5 bg-brand hover:bg-brand-hover text-white font-semibold text-sm rounded-lg transition-colors shadow-sm" onclick="window.dispatchEvent(new CustomEvent(\'open-offcanvas\', { detail: \'createModuleOffcanvas\' }))">'
        + 'Create module'
        + '</button>'
        + '</div>'
        + '</td>'
        + '</tr>';

    _renderModulesChunked(tbody, sliced, emptyHtml);
    renderModulesPagination(currentFilteredModules.length);
}

export function renderModulesPagination(total) {
    const wrap = document.getElementById('modulesPoolPagination');
    if (!wrap) return;

    if (total === 0) {
        wrap.innerHTML = '';
        return;
    }

    const cur = window.__tdModulesPage || 1;
    const perPage = window.__tdModulesPerPage || 30;
    const last = Math.ceil(total / perPage) || 1;

    let html = '<div class="flex flex-wrap justify-between items-center w-full gap-3 px-2">';
    html += '<span class="text-sm font-semibold text-slate-600">Page ' + cur + ' of ' + last + ' <span class="mx-1 text-slate-300">•</span> ' + total + ' modules</span>';
    html += '<div class="flex gap-2">';
    html += '<button type="button" class="min-h-9 px-3 py-1.5 text-sm font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 hover:border-slate-300 transition-colors duration-150 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer" data-m-page="prev"' + (cur <= 1 ? ' disabled' : '') + '>Previous</button>';
    html += '<button type="button" class="min-h-9 px-3 py-1.5 text-sm font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 hover:border-slate-300 transition-colors duration-150 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer" data-m-page="next"' + (cur >= last ? ' disabled' : '') + '>Next</button>';
    html += '</div></div>';
    wrap.innerHTML = html;

    if (wrap.dataset.bound !== '1') {
        wrap.dataset.bound = '1';
        wrap.addEventListener('click', function (e) {
            const btn = e.target.closest('[data-m-page]');
            if (!btn || btn.disabled) return;

            const dir = btn.getAttribute('data-m-page');
            const curPage = window.__tdModulesPage || 1;

            showTableLoader('modulesTableContainer');

            setTimeout(() => {
                if (dir === 'prev') {
                    window.__tdModulesPage = Math.max(1, curPage - 1);
                } else if (dir === 'next') {
                    window.__tdModulesPage = curPage + 1;
                }
                renderModulesPage();
                hideTableLoader('modulesTableContainer');
            }, 400);
        });
    }
}

function applyModulesFilterAndSearch() {
    const searchInput = document.getElementById('modulesTableSearch');
    const query = searchInput ? searchInput.value.toLowerCase().trim() : '';
    const showShared = document.getElementById('modulesShowSharedToggle')?.checked;

    let filtered = localAllModules;
    if (window.__currentUserRole === 'teacher' && !showShared) {
        filtered = localAllModules.filter(mod => mod.created_by === window.__currentUserId);
    }

    if (query) {
        filtered = filtered.filter(mod => {
            const key = (mod.key || '').toLowerCase();
            const id = String(mod.id);
            const type = ('module ' + mod.module_number).toLowerCase();
            const diff = (mod.difficulty_level || '').toLowerCase();

            const matchesBasic = key.includes(query) || id.includes(query) || type.includes(query) || diff.includes(query);
            if (matchesBasic) return true;

            const sections = mod.sections || [];
            return sections.some(sec => {
                const secName = (sec.name || '').toLowerCase();
                const secType = (sec.type || '').toLowerCase();
                const testTitle = (sec.test && sec.test.title) ? sec.test.title.toLowerCase() : '';
                const testName = (sec.test && sec.test.name) ? sec.test.name.toLowerCase() : '';

                return secName.includes(query) ||
                       secType.includes(query) ||
                       testTitle.includes(query) ||
                       testName.includes(query);
            });
        });
    }

    currentFilteredModules = filtered;
}

export function renderModulesTable(allModules) {
    if (currentModulesData === allModules) return;
    currentModulesData = allModules;
    localAllModules = allModules;

    const tbody = document.getElementById('modulesTableBody');
    if (!tbody) return;

    applyModulesFilterAndSearch();
    window.__tdModulesPage = 1;
    renderModulesPage();
}

export function initModulesSearch() {
    const searchInput = document.getElementById('modulesTableSearch');
    if (!searchInput) return;

    let modulesSearchTimeout = null;

    searchInput.addEventListener('input', function(e) {
        showTableLoader('modulesTableContainer');
        if (modulesSearchTimeout) clearTimeout(modulesSearchTimeout);
        modulesSearchTimeout = setTimeout(() => {
            applyModulesFilterAndSearch();
            window.__tdModulesPage = 1;
            renderModulesPage();
            setTimeout(() => {
                hideTableLoader('modulesTableContainer');
            }, 200);
        }, 400);
    });

    document.getElementById('modulesShowSharedToggle')?.addEventListener('change', function() {
        showTableLoader('modulesTableContainer');
        setTimeout(() => {
            applyModulesFilterAndSearch();
            window.__tdModulesPage = 1;
            renderModulesPage();
            hideTableLoader('modulesTableContainer');
        }, 300);
    });

    document.getElementById('modulesTableBody')?.addEventListener('change', function(e) {
        const checkbox = e.target.closest('.module-public-toggle');
        if (!checkbox) return;

        const moduleId = checkbox.dataset.id;
        const checked = checkbox.checked;

        fetch(moduleUpdateUrl(moduleId), {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin',
            body: JSON.stringify({ is_public: checked })
        }).then(res => dashboardJsonResponse(res, 'PUT')).then(res => {
            if (res.status === 'success') {
                showAlert('success', 'Module visibility updated!');
                const mod = localAllModules.find(m => String(m.id) === String(moduleId));
                if (mod) mod.is_public = checked;
            } else {
                showAlert('danger', res.message || 'Failed to update visibility');
                checkbox.checked = !checked;
            }
        }).catch(error => {
            showAlert('danger', error.message || 'Error updating module visibility');
            checkbox.checked = !checked;
        });
    });

    initModulesBatchAndEdit();
}

function initModulesBatchAndEdit() {
    modulesSelection.bind();
    modulesSelection.syncDom();
    const sel = modulesSelection;

    const container = document.getElementById('modulesTableContainer');
    if (!container || container.dataset.batchBound === '1') return;
    container.dataset.batchBound = '1';

    document.getElementById('modulesBatchClearBtn')?.addEventListener('click', () => sel.clear());

    const runBatchVisibility = async isPublic => {
        const ids = sel.getSelected().map(Number);
        if (!ids.length) return;
        try {
            const json = await dashboardJsonFetch(
                MODULES_BATCH_UPDATE_URL || `${BASE_URL}/modules/batch-update`,
                'POST',
                { module_ids: ids, is_public: isPublic }
            );
            showAlert('success', json.message || 'Modules updated.');
            sel.clear();
            if (window.refreshTestDashboardData) {
                await window.refreshTestDashboardData(captureTomSelectPreservation(null));
            }
        } catch (err) {
            showAlert('danger', err.message || 'Batch module update failed.');
        }
    };

    document.getElementById('modulesBatchPublicBtn')?.addEventListener('click', () => runBatchVisibility(true));
    document.getElementById('modulesBatchPrivateBtn')?.addEventListener('click', () => runBatchVisibility(false));

    document.getElementById('modulesBatchDeleteBtn')?.addEventListener('click', async () => {
        const ids = sel.getSelected().map(Number);
        if (!ids.length) return;
        if (!await showCustomConfirm(`Move ${ids.length} selected module(s) to the 7-day Recycle Bin?`, 'warning', 'Batch Delete Modules')) return;
        const deleteChildren = await showCustomConfirm('Also move questions used only by the selected modules to the Recycle Bin?', 'warning', 'Move Child Elements');

        try {
            const json = await dashboardJsonFetch(
                MODULES_BATCH_DELETE_URL || `${BASE_URL}/modules/batch-delete`,
                'POST',
                { module_ids: ids, delete_children: deleteChildren }
            );
            showAlert('success', json.message || 'Selected modules moved to Recycle Bin.');
            sel.clear();
            if (window.refreshTestDashboardData) {
                await window.refreshTestDashboardData(captureTomSelectPreservation(null));
            }
        } catch (err) {
            showAlert('danger', err.message || 'Batch module deletion failed.');
        }
    });

    document.getElementById('modulesTableBody')?.addEventListener('click', event => {
        const btn = event.target.closest('.edit-module-btn');
        if (!btn) return;
        const id = btn.dataset.id;
        const mod = localAllModules.find(m => String(m.id) === String(id));
        document.getElementById('editModuleId').value = String(id || '');
        document.getElementById('editModuleKey').value = mod?.key ?? btn.dataset.key ?? '';
        document.getElementById('editModuleNumber').value = String(mod?.module_number ?? btn.dataset.moduleNumber ?? '1');
        document.getElementById('editModuleDifficulty').value = mod?.difficulty_level ?? btn.dataset.difficultyLevel ?? 'standard';
        document.getElementById('editModuleDuration').value = String(mod?.duration_minutes ?? btn.dataset.durationMinutes ?? '32');
        document.getElementById('editModuleTotalQuestions').value = String(mod?.total_questions ?? btn.dataset.totalQuestions ?? '27');
        document.getElementById('editModuleIsPublic').checked = mod ? Boolean(mod.is_public) : btn.dataset.isPublic === '1';
        window.dispatchEvent(new CustomEvent('open-modal', { detail: 'editModuleModal' }));
    });

    document.getElementById('editModuleForm')?.addEventListener('submit', async event => {
        event.preventDefault();
        const id = document.getElementById('editModuleId')?.value;
        if (!id) return;

        const payload = {
            key: document.getElementById('editModuleKey')?.value?.trim() || '',
            module_number: Number(document.getElementById('editModuleNumber')?.value || 1),
            difficulty_level: document.getElementById('editModuleDifficulty')?.value || 'standard',
            duration_minutes: Number(document.getElementById('editModuleDuration')?.value || 1),
            total_questions: Number(document.getElementById('editModuleTotalQuestions')?.value || 1),
            is_public: Boolean(document.getElementById('editModuleIsPublic')?.checked),
        };

        try {
            const res = await dashboardJsonWithCapacityConfirm(moduleUpdateUrl(id), 'PUT', payload, showCustomConfirm);
            if (res.cancelled) return;
            showAlert('success', 'Module updated.');
            window.dispatchEvent(new CustomEvent('close-modal', { detail: 'editModuleModal' }));
            if (window.refreshTestDashboardData) {
                await window.refreshTestDashboardData(captureTomSelectPreservation(null));
            }
        } catch (err) {
            showAlert('danger', err.message || 'Module update failed.');
        }
    });
}
