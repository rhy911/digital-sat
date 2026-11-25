import {
    BASE_URL,
    TEACHERS_SEARCH_URL,
    TEST_UPDATE_URL_TEMPLATE,
    TEST_EXPORT_URL_TEMPLATE,
    TESTS_BATCH_STATUS_URL,
    TESTS_BATCH_DELETE_URL,
    dashboardJsonResponse,
    dashboardJsonFetch,
    dashboardResourceUrl,
} from '../core/config.js';
import { showAlert, showCustomConfirm } from '../utils/custom-alert.js';
import { escapeHtml, humanizeUnderscores, formatDateToShort } from '../utils/text.js';
import { showTableLoader, hideTableLoader } from '../utils/table-loader.js';
import { createBulkSelection } from '../utils/bulk-select.js';
import { captureTomSelectPreservation } from '../utils/tomselect.js';
import { icon } from '../../../shared/icons.js';

let localAllTests = [];
let currentFilteredTests = [];
let currentTestsRenderId = 0;
let activeSharingTest = null;
let selectedShareTeacher = null;
let shareSearchTimeout = null;

const testsSelection = createBulkSelection({
    containerSelector: '#testsTableBody',
    checkboxSelector: '.test-select-cb',
    selectAllSelector: '#testsSelectAll',
    barSelector: '#testsBatchBar',
    countSelector: '#testsSelectedCount',
    keyAttr: 'data-id',
});

function testTypeLabel(type) {
    const labels = {
        full_length: 'Normal Full Test',
        adaptive_full_length: 'Adaptive Full Test',
        short_test: 'Short Test',
        module_only: 'Single Module',
        section_only: 'Section Only',
        custom_test: 'Custom Test'
    };

    return labels[type] || humanizeUnderscores(type);
}

if (typeof window.__tdTestsPage === 'undefined') {
    window.__tdTestsPage = 1;
}
if (typeof window.__tdTestsPerPage === 'undefined') {
    window.__tdTestsPerPage = 30;
}

function testUpdateUrl(testId) {
    return dashboardResourceUrl(TEST_UPDATE_URL_TEMPLATE, 'tests', testId);
}

function testExportUrl(testId, format) {
    return `${dashboardResourceUrl(TEST_EXPORT_URL_TEMPLATE, 'tests', testId)}?format=${encodeURIComponent(format)}`;
}

function renderTestRowHtml(t) {
    const isOwner = t.is_owner;
    const isShared = t.is_shared;
    const selectHtml = isOwner
        ? `<div class="flex items-center justify-center"><input type="checkbox" data-id="${t.id}" class="w-4 h-4 text-brand border-slate-300 bg-white rounded cursor-pointer test-select-cb" aria-label="Select test ${escapeHtml(t.id)}"></div>`
        : '';
    const creatorName = t.created_by_name || 'Admin';
    const createdByHtml = `<span class="text-sm font-medium text-slate-600 truncate max-w-[110px] block" title="${escapeHtml(creatorName)}">${escapeHtml(creatorName)}</span>`;
    const sharedBadge = t.shares_count > 0 && isOwner
        ? `<span class="ml-2 rounded-full bg-[var(--color-brand-soft)] px-2 py-0.5 text-sm font-bold text-brand ring-1 ring-inset ring-brand/20">${escapeHtml(t.shares_count)} shared</span>`
        : '';
    const accessBadge = isShared
        ? `<span class="ml-2 rounded-full bg-slate-100 px-2 py-0.5 text-sm font-bold text-slate-600 ring-1 ring-inset ring-slate-200">Shared with you</span>`
        : '';

    // Title input/span
    const titleHtml = isOwner
        ? `<input type="text" aria-label="Test title" class="test-title-input w-full bg-transparent border-0 hover:bg-slate-100 focus:bg-white focus:ring-2 focus:ring-brand/20 focus:outline-none rounded-lg px-2 py-1 font-semibold text-slate-800 transition-all" value="${escapeHtml(t.title)}" data-id="${t.id}">`
        : `<span class="px-2 py-1 font-semibold text-slate-800">${escapeHtml(t.title)}${accessBadge}</span>`;

    let adaptivePillsHtml = '';
    if (t.adaptive_sections && t.adaptive_sections.length > 0) {
        const pills = t.adaptive_sections.map(sec => {
            const shortName = sec.type === 'reading_writing' ? 'RW' : 'Math';
            if (sec.irt && sec.irt.has_data) {
                const cls = sec.irt.meets_target
                    ? 'text-emerald-700 bg-emerald-50 ring-emerald-600/20'
                    : 'text-amber-700 bg-amber-50 ring-amber-600/20';
                const prefix = sec.irt.diff >= 0 ? '+' : '';
                return `<span class="inline-flex items-center px-1.5 py-0.5 rounded text-sm font-bold ring-1 ring-inset ${cls}" title="${escapeHtml(sec.name)}: Hard (${sec.irt.hard_mean}) - Easy (${sec.irt.easy_mean})">
                    ${shortName} Δb: ${prefix}${sec.irt.diff.toFixed(2)}b
                </span>`;
            } else if (sec.irt) {
                return `<span class="inline-flex items-center px-1.5 py-0.5 rounded text-sm font-medium text-slate-500 bg-slate-100" title="${escapeHtml(sec.name)}: M2 items pending">
                    ${shortName} Δb: Pending
                </span>`;
            }
            return '';
        }).filter(Boolean).join(' ');

        if (pills) {
            adaptivePillsHtml = `<div class="flex items-center gap-1.5 mt-1">${pills}</div>`;
        }
    }

    // Public toggle checkbox
    const publicHtml = isOwner
        ? `<div class="flex items-center justify-center"><input type="checkbox" data-id="${t.id}" class="w-4 h-4 text-brand border-slate-300 bg-white rounded cursor-pointer test-public-checkbox" ${t.is_public ? 'checked' : ''} title="${t.is_public ? 'Public (Click to make Private)' : 'Private (Click to make Public)'}" aria-label="Toggle public visibility"></div>`
        : `<div class="flex items-center justify-center"><input type="checkbox" checked disabled class="w-4 h-4 text-slate-500 border-slate-200 bg-slate-100 rounded cursor-not-allowed opacity-60" title="Shared (View only)" aria-label="Shared resource"></div>`;

    let chipClass = 'status-chip status-chip-readonly';
    if (t.status === 'active') chipClass = 'status-chip status-chip-active';
    if (t.status === 'draft') chipClass = 'status-chip status-chip-draft';
    if (t.status === 'archived') chipClass = 'status-chip status-chip-archived';
    const statusHtml = `<div class="flex items-center justify-center w-full h-full"><span class="${chipClass}">${escapeHtml(humanizeUnderscores(t.status))}</span></div>`;

    // Actions dropdown
    const actionsHtml = isOwner
        ? `<div class="actions-dropdown">
            <button type="button" class="px-2.5 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white text-slate-700 cursor-pointer hover:bg-slate-50 flex items-center gap-1" data-dropdown-trigger="true" aria-expanded="false" aria-label="Toggle actions menu">
                Actions ${icon('chevron-down', 'w-2.5 h-2.5')}
            </button>
            <div class="dropdown-menu hidden">
                <a class="dropdown-item" href="/engine/session/${t.ulid}/teacher-preview" target="_blank">${icon('eye', 'w-4 h-4 mr-2')} Preview Test</a>
                ${t.status !== 'active' ? `<button type="button" class="dropdown-item change-test-status-btn" data-id="${t.id}" data-status="active">${icon('send-check', 'w-4 h-4 mr-2')} Publish</button>` : ''}
                ${t.status === 'active' && t.has_unpublished_changes ? `<button type="button" class="dropdown-item republish-test-btn" data-id="${t.id}">${icon('arrow-clockwise', 'w-4 h-4 mr-2')} Republish</button>` : ''}
                ${t.status !== 'draft' ? `<button type="button" class="dropdown-item change-test-status-btn" data-id="${t.id}" data-status="draft">${icon('pencil', 'w-4 h-4 mr-2')} Return to draft</button>` : ''}
                ${t.status !== 'archived' ? `<button type="button" class="dropdown-item change-test-status-btn" data-id="${t.id}" data-status="archived">${icon('archive', 'w-4 h-4 mr-2')} Archive</button>` : ''}
                ${t.raw_type === 'full_length' ? `<button type="button" class="dropdown-item score-conversion-btn" data-id="${t.id}" data-title="${escapeHtml(t.title)}">${icon('graph-up-arrow', 'w-4 h-4 mr-2')} Score conversion</button>` : ''}
                ${t.can_convert_to_normal ? `<button type="button" class="dropdown-item convert-to-normal-btn" data-id="${t.id}">${icon('arrow-left-right', 'w-4 h-4 mr-2')} Convert to Normal Full</button>` : ''}
                <button type="button" class="dropdown-item manage-test-sharing-btn" data-id="${t.id}">${icon('people', 'w-4 h-4 mr-2')} Manage sharing${sharedBadge}</button>
                <button type="button" class="dropdown-item clone-test-btn" data-id="${t.id}">${icon('copy', 'w-4 h-4 mr-2')} Clone</button>
                <div class="border-t border-slate-100 my-1"></div>
                <a class="dropdown-item" href="${testExportUrl(t.id, 'json')}">${icon('file-earmark-code', 'w-4 h-4 mr-2')} Export JSON</a>
                <a class="dropdown-item" href="${testExportUrl(t.id, 'csv')}">${icon('file-earmark-spreadsheet', 'w-4 h-4 mr-2')} Export CSV</a>
                <a class="dropdown-item" href="${testExportUrl(t.id, 'zip')}">${icon('file-earmark-zip', 'w-4 h-4 mr-2')} Export ZIP</a>
                <div class="border-t border-slate-100 my-1"></div>
                <button type="button" class="dropdown-item text-danger delete-test-btn" data-id="${t.id}">${icon('trash', 'w-4 h-4 mr-2')} Delete</button>
            </div>
          </div>`
        : isShared
            ? `<div class="actions-dropdown">
                <button type="button" class="px-2.5 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white text-slate-700 cursor-pointer hover:bg-slate-50 flex items-center gap-1" data-dropdown-trigger="true" aria-expanded="false" aria-label="Toggle actions menu">
                    Actions ${icon('chevron-down', 'w-2.5 h-2.5')}
                </button>
                <div class="dropdown-menu hidden">
                    <a class="dropdown-item" href="/engine/session/${t.ulid}/teacher-preview" target="_blank">${icon('eye', 'w-4 h-4 mr-2')} Preview Test</a>
                    <button type="button" class="dropdown-item clone-test-btn" data-id="${t.id}">${icon('copy', 'w-4 h-4 mr-2')} Clone</button>
                    ${t.status === 'active' ? `<a class="dropdown-item" href="/teacher/classes">${icon('send', 'w-4 h-4 mr-2')} Assign in class</a>` : ''}
                    <div class="border-t border-slate-100 my-1"></div>
                    <a class="dropdown-item" href="${testExportUrl(t.id, 'json')}">${icon('file-earmark-code', 'w-4 h-4 mr-2')} Export JSON</a>
                    <a class="dropdown-item" href="${testExportUrl(t.id, 'csv')}">${icon('file-earmark-spreadsheet', 'w-4 h-4 mr-2')} Export CSV</a>
                    <a class="dropdown-item" href="${testExportUrl(t.id, 'zip')}">${icon('file-earmark-zip', 'w-4 h-4 mr-2')} Export ZIP</a>
                </div>
              </div>`
            : `<span class="status-chip status-chip-readonly">Read-Only</span>`;

    const unpublishedHtml = t.has_unpublished_changes
        ? `<div class="mt-1"><span class="inline-flex items-center gap-1 rounded bg-amber-50 px-1.5 py-0.5 text-xs font-semibold text-amber-700 border border-amber-200" title="Questions were modified in the question bank since this test was published. Republish to update the published version."><span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span> Unpublished changes</span></div>`
        : '';

    const rowClass = isOwner ? '' : 'row-shared';

    return `<tr class="${rowClass}">
        <td class="text-center">${selectHtml}</td>
        <td class="font-semibold text-slate-500 text-center">${escapeHtml(t.id)}</td>
        <td>${titleHtml}${adaptivePillsHtml}${unpublishedHtml}</td>
        <td>${escapeHtml(t.type)}</td>
        <td class="text-center font-semibold text-slate-500">${escapeHtml(t.created_at || 'N/A')}</td>
        <td>${createdByHtml}</td>
        <td class="text-center">${publicHtml}</td>
        <td class="text-center">${statusHtml}</td>
        <td class="font-bold text-slate-700 text-center">${escapeHtml(t.duration)}<span class="text-sm ml-1 font-normal text-slate-500">min</span></td>
        <td class="text-center">${actionsHtml}</td>
    </tr>`;
}

function _renderTestsChunked(tbody, items, emptyHtml) {
    currentTestsRenderId++;
    const renderId = currentTestsRenderId;

    if (!items.length) {
        tbody.innerHTML = emptyHtml;
        testsSelection.syncDom();
        return;
    }

    tbody.innerHTML = '';
    let index = 0;
    const chunkSize = 20;

    function renderChunk() {
        if (renderId !== currentTestsRenderId) return;

        const chunk = items.slice(index, index + chunkSize);
        if (!chunk.length) {
            testsSelection.syncDom();
            return;
        }

        tbody.insertAdjacentHTML('beforeend', chunk.map(renderTestRowHtml).join(''));
        index += chunkSize;

        if (index < items.length) {
            requestAnimationFrame(() => setTimeout(renderChunk, 0));
        } else {
            testsSelection.syncDom();
        }
    }

    renderChunk();
}

function renderTestsPage() {
    const tbody = document.getElementById('testsTableBody');
    if (!tbody) return;

    const page = window.__tdTestsPage || 1;
    const perPage = window.__tdTestsPerPage || 30;

    const start = (page - 1) * perPage;
    const end = page * perPage;
    const sliced = currentFilteredTests.slice(start, end);

    const emptyHtml = '<tr>'
        + '<td colspan="10" class="px-6 py-20 text-center">'
        + '<div class="flex flex-col items-center justify-center">'
        + '<div class="w-20 h-20 rounded-full bg-slate-50 border border-slate-200 flex items-center justify-center mb-6">'
        + icon('inbox', 'w-10 h-10 text-slate-500')
        + '</div>'
        + '<h4 class="text-lg font-bold text-slate-800">No tests found</h4>'
        + '<p class="text-sm text-slate-500 mt-1 max-w-xs mx-auto">Create one practice test to get started.</p>'
        + '</div>'
        + '</td>'
        + '</tr>';

    _renderTestsChunked(tbody, sliced, emptyHtml);
    renderTestsPagination(currentFilteredTests.length);
}

export function renderTestsPagination(total) {
    const wrap = document.getElementById('testsPoolPagination');
    if (!wrap) return;

    if (total === 0) {
        wrap.innerHTML = '';
        return;
    }

    const cur = window.__tdTestsPage || 1;
    const perPage = window.__tdTestsPerPage || 30;
    const last = Math.ceil(total / perPage) || 1;

    let html = '<div class="flex flex-wrap justify-between items-center w-full gap-3 px-2">';
    html += '<span class="text-sm font-semibold text-slate-600">Page ' + cur + ' of ' + last + ' <span class="mx-1 text-slate-300">•</span> ' + total + ' tests</span>';
    html += '<div class="flex gap-2">';
    html += '<button type="button" class="min-h-9 px-3 py-1.5 text-sm font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 hover:border-slate-300 transition-colors duration-150 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer" data-t-page="prev"' + (cur <= 1 ? ' disabled' : '') + '>Previous</button>';
    html += '<button type="button" class="min-h-9 px-3 py-1.5 text-sm font-semibold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 hover:border-slate-300 transition-colors duration-150 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer" data-t-page="next"' + (cur >= last ? ' disabled' : '') + '>Next</button>';
    html += '</div></div>';
    wrap.innerHTML = html;

    if (wrap.dataset.bound !== '1') {
        wrap.dataset.bound = '1';
        wrap.addEventListener('click', function (e) {
            const btn = e.target.closest('[data-t-page]');
            if (!btn || btn.disabled) return;

            const dir = btn.getAttribute('data-t-page');
            const curPage = window.__tdTestsPage || 1;

            showTableLoader('testsTableContainer');

            setTimeout(() => {
                if (dir === 'prev') {
                    window.__tdTestsPage = Math.max(1, curPage - 1);
                } else if (dir === 'next') {
                    window.__tdTestsPage = curPage + 1;
                }
                renderTestsPage();
                hideTableLoader('testsTableContainer');
            }, 400);
        });
    }
}

function applyTestsFilterAndSearch() {
    const searchInput = document.getElementById('testsTableSearch');
    const query = searchInput ? searchInput.value.toLowerCase().trim() : '';
    const showShared = document.getElementById('testsShowSharedToggle')?.checked;

    let filtered = localAllTests;
    if (window.__currentUserRole === 'teacher' && !showShared) {
        filtered = localAllTests.filter(t => t.is_owner);
    }

    if (query) {
        filtered = filtered.filter(t => {
            const title = (t.title || '').toLowerCase();
            const type = (t.type || '').toLowerCase();
            const id = String(t.id);
            return title.includes(query) || type.includes(query) || id.includes(query);
        });
    }

    currentFilteredTests = filtered;
}

export function renderTestsTable(tests) {
    localAllTests = tests.map(function(t) {
        const rawType = t.raw_type || t.test_type || t.type;
        const sections = Array.isArray(t.sections) ? t.sections : [];
        const hasOnePathPerSection = sections.length === 2 && sections.every(section => {
            const modules = Array.isArray(section.modules) ? section.modules : [];
            return modules.filter(module => Number(module.module_number) === 1).length === 1
                && modules.filter(module => Number(module.module_number) === 2).length === 1;
        });
        const canConvertToNormal = t.can_convert_to_normal !== undefined
            ? Boolean(t.can_convert_to_normal)
            : rawType === 'adaptive_full_length'
                && t.status === 'draft'
                && Number(t.user_tests_count || 0) === 0
                && hasOnePathPerSection;

        return {
            id: t.id,
            ulid: t.ulid,
            title: t.title,
            raw_type: rawType,
            type: testTypeLabel(rawType),
            status: t.status,
            duration: t.total_duration_minutes || t.duration || 0,
            created_by: t.created_by,
            created_by_name: t.created_by_name || (t.creator ? (t.creator.username || t.creator.email) : 'Admin'),
            created_at: formatDateToShort(t.created_at),
            is_public: t.is_public,
            is_shared: t.is_shared !== undefined
                ? Boolean(t.is_shared)
                : (window.__currentUserRole === 'teacher'
                    && t.created_by !== window.__currentUserId
                    && Array.isArray(t.shares)
                    && t.shares.some(share => Number(share.user_id) === Number(window.__currentUserId))),
            shares_count: t.shares_count !== undefined ? Number(t.shares_count) : (Array.isArray(t.shares) ? t.shares.length : 0),
            user_tests_count: Number(t.user_tests_count || 0),
            can_convert_to_normal: canConvertToNormal,
            has_unpublished_changes: Boolean(t.has_unpublished_changes),
            is_owner: t.is_owner !== undefined ? t.is_owner : (t.created_by === window.__currentUserId || window.__currentUserRole === 'admin')
        };
    });

    const tableContainer = document.getElementById('testsTableContainer');
    const emptyState = document.getElementById('testsEmptyState');
    if (!tableContainer) return;

    applyTestsFilterAndSearch();

    if (!currentFilteredTests.length && !tests.length) {
        if (emptyState) emptyState.classList.remove('hidden');
        tableContainer.classList.add('hidden');
        return;
    }

    if (emptyState) emptyState.classList.add('hidden');
    tableContainer.classList.remove('hidden');

    window.__tdTestsPage = 1;
    renderTestsPage();
    initTestsEvents();
}

export function getLocalTestById(id) {
    return localAllTests.find(item => String(item.id) === String(id));
}

let eventsBound = false;
function initTestsEvents() {
    if (eventsBound) return;
    eventsBound = true;

    const searchInput = document.getElementById('testsTableSearch');
    if (searchInput) {
        let testsSearchTimeout = null;
        searchInput.addEventListener('input', function(e) {
            showTableLoader('testsTableContainer');
            if (testsSearchTimeout) clearTimeout(testsSearchTimeout);
            testsSearchTimeout = setTimeout(() => {
                applyTestsFilterAndSearch();
                window.__tdTestsPage = 1;
                renderTestsPage();
                setTimeout(() => {
                    hideTableLoader('testsTableContainer');
                }, 200);
            }, 400);
        });
    }

    document.getElementById('testsShowSharedToggle')?.addEventListener('change', function() {
        showTableLoader('testsTableContainer');
        setTimeout(() => {
            applyTestsFilterAndSearch();
            window.__tdTestsPage = 1;
            renderTestsPage();
            hideTableLoader('testsTableContainer');
        }, 300);
    });

    initTestSharingModal();

    const tbody = document.getElementById('testsTableBody');
    if (tbody) {
        tbody.addEventListener('click', function(e) {
            const button = e.target.closest('.score-conversion-btn');
            if (!button) return;
            const panel = document.getElementById('scoreConversionPanel');
            if (!panel) return;
            document.getElementById('scoreConversionTestId').value = button.dataset.id;
            document.getElementById('scoreConversionTitle').textContent = `Score conversion · ${button.dataset.title || `Test ${button.dataset.id}`}`;
            document.getElementById('scoreConversionApprove').disabled = true;
            document.getElementById('scoreConversionApprove').removeAttribute('data-set-id');
            document.getElementById('scoreConversionStatus').classList.add('hidden');
            panel.classList.remove('hidden');
            const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
            panel.scrollIntoView({ behavior, block: 'nearest' });
            document.getElementById('scoreConversionSource').focus({ preventScroll: true });
        });

        tbody.addEventListener('click', async function(e) {
            const button = e.target.closest('.manage-test-sharing-btn');
            if (!button) return;
            const test = localAllTests.find(item => String(item.id) === String(button.dataset.id));
            if (!test) return;
            await openTestSharingModal(test);
        });

        // Toggle Public visibility
        tbody.addEventListener('change', function(e) {
            const checkbox = e.target.closest('.test-public-checkbox');
            if (!checkbox) return;

            const testId = checkbox.dataset.id;
            const checked = checkbox.checked;

            fetch(testUpdateUrl(testId), {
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
                    showAlert('success', 'Test visibility updated!');
                    const t = localAllTests.find(item => String(item.id) === String(testId));
                    if (t) t.is_public = checked;
                } else {
                    showAlert('danger', res.message || 'Failed to update visibility');
                    checkbox.checked = !checked;
                }
            }).catch(error => {
                showAlert('danger', error.message || 'Error updating test visibility');
                checkbox.checked = !checked;
            });
        });

        // Edit Title on change/blur
        tbody.addEventListener('change', function(e) {
            const input = e.target.closest('.test-title-input');
            if (!input) return;

            const testId = input.dataset.id;
            const newTitle = input.value.trim();
            if (!newTitle) {
                showAlert('danger', 'Title cannot be empty');
                input.value = input.defaultValue || '';
                return;
            }

            fetch(testUpdateUrl(testId), {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                credentials: 'same-origin',
                body: JSON.stringify({ title: newTitle })
            }).then(res => dashboardJsonResponse(res, 'PUT')).then(res => {
                if (res.status === 'success') {
                    showAlert('success', 'Test title updated successfully!');
                    input.defaultValue = newTitle;
                    const t = localAllTests.find(item => String(item.id) === String(testId));
                    if (t) t.title = newTitle;
                } else {
                    showAlert('danger', res.message || 'Failed to update title');
                    input.value = input.defaultValue || '';
                }
            }).catch(error => {
                showAlert('danger', error.message || 'Error updating test title');
                input.value = input.defaultValue || '';
            });
        });
    }

    initScoreConversionPanel();
    initTestsBatchActions();
}

function initTestsBatchActions() {
    testsSelection.bind();
    testsSelection.syncDom();
    const sel = testsSelection;

    const container = document.getElementById('testsTableContainer');
    if (!container || container.dataset.batchBound === '1') return;
    container.dataset.batchBound = '1';

    document.getElementById('testsBatchClearBtn')?.addEventListener('click', () => sel.clear());

    const runBatchStatus = async (action, extraPayload = {}, confirmMsg = '') => {
        const ids = sel.getSelected().map(Number);
        if (!ids.length) return;
        if (confirmMsg && !await showCustomConfirm(confirmMsg, 'info', 'Batch Update Tests')) return;

        try {
            const json = await dashboardJsonFetch(
                TESTS_BATCH_STATUS_URL || `${BASE_URL}/tests/batch-status`,
                'POST',
                { test_ids: ids, action, ...extraPayload }
            );
            showAlert('success', json.message || 'Tests updated.');
            sel.clear();
            if (window.refreshTestDashboardData) {
                await window.refreshTestDashboardData(captureTomSelectPreservation(null));
            }
        } catch (err) {
            showAlert('danger', err.message || 'Batch update failed.');
        }
    };

    document.getElementById('testsBatchPublishBtn')?.addEventListener('click', () =>
        runBatchStatus('publish', {}, 'Publish / republish all selected tests for students?'));
    document.getElementById('testsBatchUnpublishBtn')?.addEventListener('click', () =>
        runBatchStatus('unpublish', {}, 'Return selected tests to draft / unpublished?'));
    document.getElementById('testsBatchArchiveBtn')?.addEventListener('click', () =>
        runBatchStatus('archive', {}, 'Archive selected tests?'));
    document.getElementById('testsBatchPublicBtn')?.addEventListener('click', () =>
        runBatchStatus('set_public', { is_public: true }));
    document.getElementById('testsBatchPrivateBtn')?.addEventListener('click', () =>
        runBatchStatus('set_public', { is_public: false }));

    document.getElementById('testsBatchDeleteBtn')?.addEventListener('click', async () => {
        const ids = sel.getSelected().map(Number);
        if (!ids.length) return;
        if (!await showCustomConfirm(`Move ${ids.length} selected test(s) to the 7-day Recycle Bin?`, 'warning', 'Batch Delete Tests')) return;
        const deleteChildren = await showCustomConfirm('Also move sections and modules inside the selected tests to the Recycle Bin?', 'warning', 'Move Child Elements');

        try {
            const json = await dashboardJsonFetch(
                TESTS_BATCH_DELETE_URL || `${BASE_URL}/tests/batch-delete`,
                'POST',
                { test_ids: ids, delete_children: deleteChildren }
            );
            showAlert('success', json.message || 'Selected tests moved to Recycle Bin.');
            sel.clear();
            if (window.refreshTestDashboardData) {
                await window.refreshTestDashboardData(captureTomSelectPreservation(null));
            }
        } catch (err) {
            showAlert('danger', err.message || 'Batch delete failed.');
        }
    });
}

function initTestSharingModal() {
    const modal = document.querySelector('[data-test-sharing-modal]');
    const search = document.getElementById('shareTeacherSearch');
    const addButton = document.getElementById('shareTeacherAdd');
    if (!modal || modal.dataset.bound === '1' || !search || !addButton) return;
    modal.dataset.bound = '1';

    search.addEventListener('input', () => {
        selectedShareTeacher = null;
        addButton.disabled = true;
        if (shareSearchTimeout) clearTimeout(shareSearchTimeout);
        shareSearchTimeout = setTimeout(() => searchShareTeachers(search.value), 250);
    });

    document.getElementById('shareTeacherResults')?.addEventListener('click', event => {
        const option = event.target.closest('[data-share-teacher-id]');
        if (!option) return;
        selectedShareTeacher = {
            id: option.dataset.shareTeacherId,
            name: option.dataset.shareTeacherName,
            email: option.dataset.shareTeacherEmail,
        };
        search.value = `${selectedShareTeacher.name} (${selectedShareTeacher.email})`;
        document.getElementById('shareTeacherResults').classList.add('hidden');
        addButton.disabled = false;
        search.focus();
    });

    addButton.addEventListener('click', addSharedTeacher);

    const classSelect = document.getElementById('shareClassSelect');
    const classAddButton = document.getElementById('shareClassAdd');
    if (classSelect && classAddButton) {
        classSelect.addEventListener('change', () => {
            classAddButton.disabled = !classSelect.value;
        });
        classAddButton.addEventListener('click', addSharedClassroom);
    }
}

async function openTestSharingModal(test) {
    activeSharingTest = test;
    selectedShareTeacher = null;
    document.getElementById('shareTestId').value = test.id;
    document.getElementById('testSharingSubtitle').textContent = `${test.title} can be shared with approved teachers for viewing, cloning, and assignment.`;
    document.getElementById('shareTeacherSearch').value = '';
    document.getElementById('shareTeacherAdd').disabled = true;
    document.getElementById('shareTeacherResults').classList.add('hidden');

    const classSelect = document.getElementById('shareClassSelect');
    const classAddButton = document.getElementById('shareClassAdd');
    if (classSelect) {
        classSelect.innerHTML = '<option value="">Loading classrooms...</option>';
        classSelect.disabled = true;
    }
    if (classAddButton) {
        classAddButton.disabled = true;
    }

    renderShareList([], true);
    window.dispatchEvent(new CustomEvent('open-modal', { detail: 'testSharingModal' }));
    await Promise.all([
        loadShares(test.id),
        loadShareableClassrooms(test.id)
    ]);
}

async function loadShares(testId) {
    try {
        const response = await fetch(`${BASE_URL}/tests/${testId}/shares`, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        });
        const data = await response.json();
        if (!response.ok) throw new Error(responseMessage(data));
        renderShareList(data.data || []);
        if (activeSharingTest) activeSharingTest.shares_count = (data.data || []).length;
    } catch (error) {
        renderShareList([]);
        showShareModalAlert('error', error.message || 'Could not load shared teachers.');
    }
}

async function searchShareTeachers(query) {
    const results = document.getElementById('shareTeacherResults');
    if (!results) return;
    if (!query || query.trim().length < 2) {
        results.classList.add('hidden');
        results.innerHTML = '';
        return;
    }

    try {
        const url = `${TEACHERS_SEARCH_URL}?q=${encodeURIComponent(query.trim())}`;
        const response = await fetch(url, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        });
        const data = await response.json();
        if (!response.ok) throw new Error(responseMessage(data));
        const teachers = data.data || [];
        results.innerHTML = teachers.length
            ? teachers.map(teacher => `<button type="button" class="test-sharing-result" data-share-teacher-id="${teacher.id}" data-share-teacher-name="${escapeAttr(teacher.name)}" data-share-teacher-email="${escapeAttr(teacher.email)}">
                <span>${escapeHtml(teacher.name)}</span>
                <small>${escapeHtml(teacher.email)}</small>
              </button>`).join('')
            : '<div class="px-3 py-3 text-sm font-semibold text-slate-600">No approved teachers found.</div>';
        results.classList.remove('hidden');
    } catch (error) {
        results.innerHTML = `<div class="px-3 py-3 text-sm font-semibold text-rose-700">${escapeHtml(error.message || 'Search failed.')}</div>`;
        results.classList.remove('hidden');
    }
}

async function addSharedTeacher() {
    if (!activeSharingTest || !selectedShareTeacher) return;
    const addButton = document.getElementById('shareTeacherAdd');
    addButton.disabled = true;

    try {
        const response = await fetch(`${BASE_URL}/tests/${activeSharingTest.id}/shares`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            credentials: 'same-origin',
            body: JSON.stringify({ teacher_id: selectedShareTeacher.id })
        });
        const data = await response.json();
        if (!response.ok) throw new Error(responseMessage(data));
        showShareModalAlert('success', data.message || 'Teacher shared.');
        document.getElementById('shareTeacherSearch').value = '';
        selectedShareTeacher = null;
        await loadShares(activeSharingTest.id);
    } catch (error) {
        showShareModalAlert('error', error.message || 'Could not share test.');
    } finally {
        addButton.disabled = true;
    }
}

async function loadShareableClassrooms(testId) {
    const classSelect = document.getElementById('shareClassSelect');
    if (!classSelect) return;
    try {
        const response = await fetch(`${BASE_URL}/tests/${testId}/shareable-classes`, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        });
        const data = await response.json();
        if (!response.ok) throw new Error(responseMessage(data));
        const classrooms = data.data || [];
        classSelect.innerHTML = '<option value="">Select a classroom...</option>' +
            classrooms.map(c => `<option value="${c.id}">${escapeHtml(c.name)}</option>`).join('');
        classSelect.disabled = false;
    } catch (error) {
        classSelect.innerHTML = '<option value="">Failed to load classrooms</option>';
        showShareModalAlert('error', error.message || 'Could not load classrooms.');
    }
}

async function addSharedClassroom() {
    if (!activeSharingTest) return;
    const classSelect = document.getElementById('shareClassSelect');
    const classAddButton = document.getElementById('shareClassAdd');
    if (!classSelect || !classAddButton || !classSelect.value) return;

    classAddButton.disabled = true;
    classSelect.disabled = true;

    try {
        const response = await fetch(`${BASE_URL}/tests/${activeSharingTest.id}/shares/class`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            credentials: 'same-origin',
            body: JSON.stringify({ classroom_id: classSelect.value })
        });
        const data = await response.json();
        if (!response.ok) throw new Error(responseMessage(data));
        showShareModalAlert('success', data.message || 'Shared with classroom.');
        classSelect.value = '';
        await loadShares(activeSharingTest.id);
    } catch (error) {
        showShareModalAlert('error', error.message || 'Could not share with classroom.');
    } finally {
        classAddButton.disabled = true;
        classSelect.disabled = false;
    }
}

function renderShareList(shares, loading = false) {
    const list = document.getElementById('shareList');
    const empty = document.getElementById('shareEmptyState');
    const badge = document.getElementById('shareCountBadge');
    if (!list || !empty || !badge) return;

    if (loading) {
        if (!list.children.length) {
            list.innerHTML = '<div class="p-4 text-sm font-semibold text-slate-600" id="shareLoadingState">Loading shared teachers...</div>';
            empty.classList.add('hidden');
        }
        badge.textContent = 'Loading';
        return;
    }

    const loadingEl = document.getElementById('shareLoadingState');
    if (loadingEl) loadingEl.remove();

    badge.textContent = `${shares.length} teacher${shares.length === 1 ? '' : 's'}`;

    // Animate empty state
    if (!shares.length) {
        if (empty.classList.contains('hidden')) {
            empty.classList.remove('hidden');
            empty.classList.add('opacity-0');
            empty.style.display = 'block';
            requestAnimationFrame(() => {
                empty.classList.remove('opacity-0');
                empty.classList.add('transition-opacity', 'duration-300', 'opacity-100');
            });
        }
    } else {
        if (!empty.classList.contains('hidden')) {
            empty.classList.remove('opacity-100');
            empty.classList.add('opacity-0');
            setTimeout(() => {
                empty.classList.add('hidden');
                empty.style.display = '';
            }, 300);
        }
    }

    // Diff the list
    const existingIds = new Set();
    Array.from(list.children).forEach(child => {
        const id = child.dataset.shareRowId;
        if (!id) return;
        if (!shares.find(s => String(s.user_id) === String(id))) {
            // Remove
            child.classList.remove('grid-rows-[1fr]');
            child.classList.add('grid-rows-[0fr]');
            const inner = child.firstElementChild;
            if (inner) inner.classList.add('opacity-0');
            setTimeout(() => child.remove(), 300);
        } else {
            existingIds.add(String(id));
        }
    });

    shares.forEach(share => {
        if (!existingIds.has(String(share.user_id))) {
            // Add
            const wrapper = document.createElement('div');
            wrapper.className = 'grid grid-rows-[0fr] transition-[grid-template-rows] duration-300 ease-[var(--ease-out-quart,cubic-bezier(0.25,1,0.5,1))]';
            wrapper.dataset.shareRowId = share.user_id;

            const inner = document.createElement('div');
            inner.className = 'overflow-hidden transition-opacity duration-300 opacity-0';

            inner.innerHTML = `
                <div class="test-sharing-row">
                    <div class="min-w-0">
                        <strong>${escapeHtml(share.name || share.email || 'Teacher')}</strong>
                        <span>${escapeHtml(share.email || '')}</span>
                    </div>
                    <button type="button" class="test-sharing-remove" data-share-remove-id="${share.user_id}">
                        ${icon('x-lg', 'w-4 h-4')}<span>Remove</span>
                    </button>
                </div>
            `;

            wrapper.appendChild(inner);
            list.appendChild(wrapper);

            // Setup remove handler
            const removeBtn = inner.querySelector('.test-sharing-remove');
            removeBtn.addEventListener('click', () => removeSharedTeacher(share.user_id));

            requestAnimationFrame(() => {
                wrapper.classList.remove('grid-rows-[0fr]');
                wrapper.classList.add('grid-rows-[1fr]');
                inner.classList.remove('opacity-0');
                inner.classList.add('opacity-100');
            });
        }
    });
}

async function removeSharedTeacher(teacherId) {
    if (!activeSharingTest || !teacherId) return;

    try {
        const response = await fetch(`${BASE_URL}/tests/${activeSharingTest.id}/shares/${teacherId}`, {
            method: 'DELETE',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            credentials: 'same-origin',
        });
        const data = await response.json();
        if (!response.ok) throw new Error(responseMessage(data));
        showShareModalAlert('success', data.message || 'Teacher removed from sharing.');
        await loadShares(activeSharingTest.id);
    } catch (error) {
        showShareModalAlert('error', error.message || 'Could not remove teacher.');
    }
}

function showShareModalAlert(type, message) {
    const alertWrapper = document.getElementById('shareAlertWrapper');
    const alertEl = document.getElementById('shareAlertContainer');
    if (!alertWrapper || !alertEl) return;

    alertEl.className = 'rounded-lg p-3 text-sm font-medium mb-3 opacity-0 transition-opacity duration-300';
    if (type === 'success') {
        alertEl.classList.add('bg-emerald-50', 'text-emerald-700', 'border', 'border-emerald-200');
        alertEl.innerHTML = `${icon('check-circle-fill', 'w-4 h-4 mr-2')}${escapeHtml(message)}`;
    } else {
        alertEl.classList.add('bg-rose-50', 'text-rose-700', 'border', 'border-rose-200');
        alertEl.innerHTML = `${icon('exclamation-circle-fill', 'w-4 h-4 mr-2')}${escapeHtml(message)}`;
    }

    // Expand height
    alertWrapper.classList.remove('grid-rows-[0fr]');
    alertWrapper.classList.add('grid-rows-[1fr]');

    // Fade in text slightly after height starts expanding
    requestAnimationFrame(() => {
        alertEl.classList.remove('opacity-0');
        alertEl.classList.add('opacity-100');
    });

    setTimeout(() => {
        // Fade out text
        alertEl.classList.remove('opacity-100');
        alertEl.classList.add('opacity-0');

        setTimeout(() => {
            // Collapse height
            alertWrapper.classList.remove('grid-rows-[1fr]');
            alertWrapper.classList.add('grid-rows-[0fr]');
        }, 300);
    }, 4000);
}

function responseMessage(data) {
    return data?.errors ? Object.values(data.errors).flat()[0] : (data?.message || 'Request failed.');
}

function escapeAttr(str) {
    return escapeHtml(str).replace(/"/g, '&quot;');
}

function initScoreConversionPanel() {
    const panel = document.getElementById('scoreConversionPanel');
    const form = document.getElementById('scoreConversionForm');
    if (!panel || !form || form.dataset.bound === '1') return;
    form.dataset.bound = '1';
    const status = document.getElementById('scoreConversionStatus');
    const importButton = document.getElementById('scoreConversionImport');
    const approveButton = document.getElementById('scoreConversionApprove');
    const setStatus = (message, error = false) => {
        status.textContent = message;
        status.classList.remove('hidden', 'bg-slate-100', 'text-slate-700', 'bg-rose-50', 'text-rose-800');
        status.classList.add(error ? 'bg-rose-50' : 'bg-slate-100', error ? 'text-rose-800' : 'text-slate-700');
    };
    const responseMessage = data => data.errors
        ? Object.values(data.errors).flat().join(' ')
        : (data.message || 'Request failed.');

    document.getElementById('scoreConversionClose')?.addEventListener('click', () => {
        panel.classList.add('hidden');
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        let rows;
        try {
            const parsed = JSON.parse(document.getElementById('scoreConversionRows').value);
            rows = Array.isArray(parsed) ? parsed : parsed.rows;
            if (!Array.isArray(rows)) throw new Error('Expected a JSON array of conversion rows.');
        } catch (error) {
            setStatus(error.message || 'Conversion rows must be valid JSON.', true);
            return;
        }

        importButton.disabled = true;
        approveButton.disabled = true;
        setStatus('Importing and validating draft...');
        try {
            const testId = document.getElementById('scoreConversionTestId').value;
            const response = await fetch(`${BASE_URL}/tests/${testId}/score-conversions`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                body: JSON.stringify({
                    source_name: document.getElementById('scoreConversionSource').value,
                    source_url: document.getElementById('scoreConversionSourceUrl').value || null,
                    rows,
                }),
            });
            const data = await response.json();
            if (!response.ok) throw new Error(responseMessage(data));
            approveButton.dataset.setId = data.data.id;
            approveButton.disabled = false;
            setStatus(`Draft conversion v${data.data.version} imported. Approve to run full scoring audit.`);
        } catch (error) {
            setStatus(error.message, true);
        } finally {
            importButton.disabled = false;
        }
    });

    approveButton.addEventListener('click', async () => {
        if (!approveButton.dataset.setId) return;
        approveButton.disabled = true;
        setStatus('Running form and conversion audit...');
        try {
            const response = await fetch(`${BASE_URL}/score-conversions/${approveButton.dataset.setId}/approve`, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
            });
            const data = await response.json();
            if (!response.ok) throw new Error(responseMessage(data));
            setStatus(`Conversion v${data.data.version} approved. Form is locked and eligible for estimated scores.`);
        } catch (error) {
            approveButton.disabled = false;
            setStatus(error.message, true);
        }
    });
}

export async function updateTestStatus(testId, status, refreshCallback) {
    try {
        const response = await fetch(testUpdateUrl(testId), {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            credentials: 'same-origin',
            body: JSON.stringify({ status: status })
        });

        const result = await dashboardJsonResponse(response, 'PUT');
        showAlert('success', 'Status updated!');
        // Advisory difficulty warnings surfaced at publish (non-blocking).
        if (result && Array.isArray(result.warnings) && result.warnings.length > 0) {
            const details = result.warnings.map(w => w.message).join(' ');
            showAlert('warning', `Published with advisory notice: ${details}`);
        }
        if (refreshCallback) await refreshCallback();
    } catch (error) {
        showAlert('danger', 'Error: ' + (error.message || 'Failed to update status'));
    }
}

export async function republishTest(testId, refreshCallback) {
    try {
        const result = await dashboardJsonFetch(testUpdateUrl(testId), 'PUT', { republish: true });
        showAlert('success', 'New version published.');
        if (result && Array.isArray(result.warnings) && result.warnings.length > 0) {
            const details = result.warnings.map(w => w.message).join(' ');
            showAlert('warning', `Published with advisory notice: ${details}`);
        }
        if (refreshCallback) await refreshCallback();
    } catch (error) {
        showAlert('danger', 'Error: ' + (error.message || 'Failed to republish test'));
    }
}
