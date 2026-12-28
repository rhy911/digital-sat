import {
    QUESTIONS_LIST_URL,
    QUESTIONS_EXPORT_URL,
    QUESTIONS_BATCH_UPDATE_URL,
    QUESTIONS_BATCH_DELETE_URL,
    QUESTIONS_BATCH_ATTACH_URL,
    QUESTIONS_BATCH_DETACH_URL,
    BASE_URL,
    SKILL_DOMAINS,
    skillSubdomainsFor,
    dashboardJsonFetch,
    dashboardJsonWithCapacityConfirm,
} from '../core/config.js';
import { showAlert, showCustomConfirm } from '../utils/custom-alert.js';
import { escapeHtml, stripTags, capitalizeFirstLetter, humanizeUnderscores } from '../utils/text.js';
import { createBulkSelection } from '../utils/bulk-select.js';
import { captureTomSelectPreservation, formatModuleOptionLabel } from '../utils/tomselect.js';
import { icon } from '../../../shared/icons.js';
import { stepQuestionsPage, refreshTestDashboardData } from '../dashboard-data.js';

export function questionsListFetchUrl() {
    let u;
    try {
        u = new URL(QUESTIONS_LIST_URL);
    } catch (e) {
        u = new URL(QUESTIONS_LIST_URL, window.location.origin);
    }
    u.searchParams.set('page', String(window.__tdQuestionsPage || 1));
    u.searchParams.set('per_page', String(window.__tdQuestionsPerPage || 30));
    if (window.__tdQuestionsQuery) u.searchParams.set('q', window.__tdQuestionsQuery);
    if (window.__tdQuestionsSection) u.searchParams.set('section_type', window.__tdQuestionsSection);
    if (window.__tdQuestionsModule) u.searchParams.set('module_id', window.__tdQuestionsModule);
    if (window.__tdQuestionsDifficulty) u.searchParams.set('difficulty', window.__tdQuestionsDifficulty);
    if (window.__tdQuestionsDomain) u.searchParams.set('skill_domain', window.__tdQuestionsDomain);
    if (window.__tdQuestionsPretest !== undefined && window.__tdQuestionsPretest !== '') {
        u.searchParams.set('is_pretest', window.__tdQuestionsPretest);
    }
    if (window.__tdQuestionsStatus !== undefined && window.__tdQuestionsStatus !== '') {
        u.searchParams.set('is_complete', window.__tdQuestionsStatus);
    }
    const showSharedEl = document.getElementById('questionsShowSharedToggle');
    if (showSharedEl && showSharedEl.checked) {
        u.searchParams.set('show_shared', '1');
    }
    return u.toString();
}

let currentQuestionsData = null;
let currentQuestionsRenderId = 0;
const questionOwnership = new Map();

function syncQuestionBatchControls() {
    const detachBtn = document.getElementById('questionsBatchDetachBtn');
    if (detachBtn) detachBtn.classList.toggle('hidden', !window.__tdQuestionsModule);

    const selected = questionsSelection.getSelected();
    const hasNonOwned = selected.some(id => questionOwnership.get(String(id)) === false);
    const blockedTitle = 'Only your own questions can be batch-edited or deleted. Uncheck shared rows to continue.';

    ['questionsBatchEditBtn', 'questionsBatchDeleteBtn'].forEach(btnId => {
        const btn = document.getElementById(btnId);
        if (!btn) return;
        btn.disabled = hasNonOwned;
        btn.setAttribute('aria-disabled', hasNonOwned ? 'true' : 'false');
        btn.classList.toggle('opacity-50', hasNonOwned);
        btn.classList.toggle('cursor-not-allowed', hasNonOwned);
        btn.classList.toggle('cursor-pointer', !hasNonOwned);
        if (hasNonOwned) {
            btn.setAttribute('title', blockedTitle);
        } else {
            btn.removeAttribute('title');
        }
    });
}

const questionsSelection = createBulkSelection({
    containerSelector: '#questionsTableBody',
    checkboxSelector: '.question-select-cb',
    selectAllSelector: '#questionsSelectAll',
    barSelector: '#questionsBatchBar',
    countSelector: '#questionsSelectedCount',
    keyAttr: 'data-id',
    onChange: syncQuestionBatchControls,
});

function syncOwnershipFromRenderedCheckboxes() {
    document.querySelectorAll('#questionsTableBody .question-select-cb').forEach(cb => {
        const id = cb.getAttribute('data-id');
        const ownerAttr = cb.getAttribute('data-owner');
        if (id && ownerAttr !== null) {
            questionOwnership.set(String(id), ownerAttr === '1');
        }
    });
}

export async function batchDeleteQuestions(ids, { onSuccess, fallbackError = 'Batch delete failed.' } = {}) {
    const runDelete = async (force = false) => {
        const { response: res, json } = await dashboardJsonFetch(
            QUESTIONS_BATCH_DELETE_URL || `${BASE_URL}/questions/batch-delete`,
            'POST',
            { question_ids: ids, force },
            { raw: true }
        );
        if (res.ok) {
            if (typeof onSuccess === 'function') await onSuccess(json);
            return;
        }
        if (!force && json.can_force && await showCustomConfirm(json.message, 'warning', 'Force Delete Questions')) {
            await runDelete(true);
            return;
        }
        showAlert('danger', json.message || fallbackError);
    };

    try {
        await runDelete(false);
    } catch (err) {
        showAlert('danger', err.message || fallbackError);
    }
}

function triggerQuestionsExport(format, ids = []) {
    const urlObj = new URL(QUESTIONS_EXPORT_URL || `${BASE_URL}/questions/export`, window.location.origin);
    const listUrl = new URL(questionsListFetchUrl(), window.location.origin);
    listUrl.searchParams.forEach((v, k) => {
        if (!['page', 'per_page'].includes(k)) urlObj.searchParams.set(k, v);
    });
    urlObj.searchParams.set('format', format);
    if (ids.length > 0) {
        urlObj.searchParams.set('ids', ids.join(','));
    }
    window.location.assign(urlObj.toString());
}

export function initQuestionsBatchActions() {
    questionsSelection.bind();
    syncOwnershipFromRenderedCheckboxes();
    questionsSelection.syncDom();
    syncQuestionBatchControls();

    const container = document.getElementById('questionsTableContainer');
    if (!container || container.dataset.batchBound === '1') return;
    container.dataset.batchBound = '1';

    document.getElementById('questionsBatchClearBtn')?.addEventListener('click', () => questionsSelection.clear());

    document.getElementById('questionsExportFilteredJsonBtn')?.addEventListener('click', () => triggerQuestionsExport('json', []));
    document.getElementById('questionsExportFilteredCsvBtn')?.addEventListener('click', () => triggerQuestionsExport('csv', []));
    document.getElementById('questionsExportFilteredZipBtn')?.addEventListener('click', () => triggerQuestionsExport('zip', []));
    document.getElementById('questionsBatchExportJsonBtn')?.addEventListener('click', () => triggerQuestionsExport('json', questionsSelection.getSelected()));
    document.getElementById('questionsBatchExportCsvBtn')?.addEventListener('click', () => triggerQuestionsExport('csv', questionsSelection.getSelected()));
    document.getElementById('questionsBatchExportZipBtn')?.addEventListener('click', () => triggerQuestionsExport('zip', questionsSelection.getSelected()));

    // Domain -> Subdomain cascade in Batch Edit modal
    const batchDomainSel = document.getElementById('batchEditSkillDomain');
    const batchSubdomainSel = document.getElementById('batchEditSkillSubdomain');
    batchDomainSel?.addEventListener('change', () => {
        if (!batchSubdomainSel) return;
        batchSubdomainSel.innerHTML = '<option value="">— Keep existing —</option>';
        skillSubdomainsFor(batchDomainSel.value).forEach(sub => {
            const opt = document.createElement('option');
            opt.value = sub.value;
            opt.textContent = sub.label;
            batchSubdomainSel.appendChild(opt);
        });
    });

    document.getElementById('questionsBatchEditBtn')?.addEventListener('click', () => {
        if (!questionsSelection.count()) return;
        document.getElementById('batchEditQuestionsForm')?.reset();
        if (batchSubdomainSel) batchSubdomainSel.innerHTML = '<option value="">— Keep existing —</option>';
        window.dispatchEvent(new CustomEvent('open-modal', { detail: 'batchEditQuestionsModal' }));
    });

    document.getElementById('batchEditQuestionsForm')?.addEventListener('submit', async e => {
        e.preventDefault();
        const ids = questionsSelection.getSelected().map(Number);
        if (!ids.length) return;

        const fd = new FormData(e.target);
        const payload = { question_ids: ids };
        const boolFields = new Set(['is_pretest', 'calculator_allowed']);
        const numFields = new Set(['expected_time', 'irt_a', 'irt_b', 'irt_c']);
        for (const [key, raw] of fd.entries()) {
            const val = String(raw).trim();
            if (val === '') continue;
            if (boolFields.has(key)) payload[key] = val === '1';
            else if (numFields.has(key)) payload[key] = Number(val);
            else payload[key] = val;
        }

        try {
            const json = await dashboardJsonFetch(QUESTIONS_BATCH_UPDATE_URL || `${BASE_URL}/questions/batch-update`, 'POST', payload);
            showAlert('success', json.message || 'Updated selected questions.');
            window.dispatchEvent(new CustomEvent('close-modal', { detail: 'batchEditQuestionsModal' }));
            questionsSelection.clear();
            await refreshTestDashboardData(captureTomSelectPreservation(null));
        } catch (err) {
            showAlert('danger', err.message);
        }
    });

    document.getElementById('questionsBatchAttachBtn')?.addEventListener('click', () => {
        if (!questionsSelection.count()) return;
        const targetSelect = document.getElementById('batchAttachTargetModule');
        const testsList = Array.isArray(window.__tdLatestTests) ? window.__tdLatestTests : [];
        if (targetSelect && Array.isArray(window.__tdLatestTests) && (testsList.length === 0 || testsList.some(t => Array.isArray(t.sections)))) {
            const prevVal = targetSelect.value;
            targetSelect.innerHTML = '<option value="">Select destination module...</option>';
            testsList.forEach(t => {
                if ((t.version_number !== null && t.version_number !== undefined) || t.status === 'archived') return;
                (t.sections || []).forEach(sec => {
                    const secLabel = sec.type === 'reading_writing' ? 'R&W' : 'Math';
                    (sec.modules || []).forEach(mod => {
                        if (window.__currentUserRole === 'teacher' && mod.created_by !== window.__currentUserId) return;
                        const opt = document.createElement('option');
                        opt.value = String(mod.id);
                        opt.textContent = formatModuleOptionLabel(t.title, `| ${secLabel}`, mod, true);
                        if (String(mod.id) === String(prevVal)) opt.selected = true;
                        targetSelect.appendChild(opt);
                    });
                });
            });
        }
        const moveWrap = document.getElementById('batchMoveActionWrapper');
        const attachRadio = document.getElementById('batchAttachActionAttach');
        if (moveWrap) moveWrap.classList.toggle('hidden', !window.__tdQuestionsModule);
        if (attachRadio) attachRadio.checked = true;
        window.dispatchEvent(new CustomEvent('open-modal', { detail: 'batchAttachQuestionsModal' }));
    });

    document.getElementById('batchAttachQuestionsForm')?.addEventListener('submit', async e => {
        e.preventDefault();
        const ids = questionsSelection.getSelected().map(Number);
        const moduleId = document.getElementById('batchAttachTargetModule')?.value;
        const isMove = document.getElementById('batchAttachActionMove')?.checked && window.__tdQuestionsModule;
        if (!ids.length || !moduleId) return;

        try {
            const res = await dashboardJsonWithCapacityConfirm(
                QUESTIONS_BATCH_ATTACH_URL || `${BASE_URL}/questions/batch-attach`,
                'POST',
                {
                    question_ids: ids,
                    module_id: Number(moduleId),
                    action: isMove ? 'move' : 'attach',
                    source_module_id: isMove ? Number(window.__tdQuestionsModule) : null,
                },
                showCustomConfirm
            );
            if (res.cancelled) return;
            showAlert('success', res.json.message || 'Completed.');
            window.dispatchEvent(new CustomEvent('close-modal', { detail: 'batchAttachQuestionsModal' }));
            questionsSelection.clear();
            await refreshTestDashboardData(captureTomSelectPreservation(null));
        } catch (err) {
            showAlert('danger', err.message);
        }
    });

    document.getElementById('questionsBatchDetachBtn')?.addEventListener('click', async () => {
        const ids = questionsSelection.getSelected().map(Number);
        const moduleId = window.__tdQuestionsModule;
        if (!ids.length || !moduleId) return;
        if (!await showCustomConfirm(`Detach ${ids.length} question(s) from this module? Questions remain in the bank.`, 'warning', 'Batch Detach')) return;

        try {
            const json = await dashboardJsonFetch(QUESTIONS_BATCH_DETACH_URL || `${BASE_URL}/questions/batch-detach`, 'POST', {
                module_id: Number(moduleId),
                question_ids: ids,
            });
            showAlert('success', json.message || 'Questions detached.');
            questionsSelection.clear();
            await refreshTestDashboardData(captureTomSelectPreservation(null));
        } catch (err) {
            showAlert('danger', err.message);
        }
    });

    document.getElementById('questionsBatchDeleteBtn')?.addEventListener('click', async () => {
        const ids = questionsSelection.getSelected().map(Number);
        if (!ids.length) return;
        if (!await showCustomConfirm(`Move ${ids.length} question(s) to the 7-day Recycle Bin?`, 'warning', 'Batch Delete Questions')) return;

        await batchDeleteQuestions(ids, {
            onSuccess: async json => {
                showAlert('success', json.message || 'Deleted selected questions.');
                questionsSelection.clear();
                await refreshTestDashboardData(captureTomSelectPreservation(null));
            },
        });
    });
}

export function renderQuestionsTable(questions) {
    initQuestionsBatchActions();
    if (currentQuestionsData === questions) {
        questionsSelection.syncDom();
        syncQuestionBatchControls();
        return;
    }
    currentQuestionsData = questions;
    const tbody = document.getElementById('questionsTableBody');
    if (!tbody) return;

    currentQuestionsRenderId++;
    const renderId = currentQuestionsRenderId;

    if (!questions.length) {
        tbody.innerHTML = '<tr>'
            + '<td colspan="9" class="px-5 py-12 text-center text-slate-500">'
            + '<div class="flex flex-col items-center justify-center">'
            + '<div class="w-12 h-12 rounded-full bg-slate-50 border border-slate-200 flex items-center justify-center mb-3">'
            + icon('database-fill-x', 'w-6 h-6 text-slate-400')
            + '</div>'
            + '<p class="text-sm font-semibold text-slate-600">No questions found</p>'
            + '<p class="text-sm text-slate-400 mt-1">Populate your bank by importing items above!</p>'
            + '</div>'
            + '</td>'
            + '</tr>';
        questionsSelection.syncDom();
        syncQuestionBatchControls();
        return;
    }

    tbody.innerHTML = '';
    let index = 0;
    const chunkSize = 20;
    const activeModuleId = window.__tdQuestionsModule ? String(window.__tdQuestionsModule) : '';

    function renderChunk() {
        if (renderId !== currentQuestionsRenderId) return;

        const chunk = questions.slice(index, index + chunkSize);
        if (!chunk.length) {
            questionsSelection.syncDom();
            syncQuestionBatchControls();
            return;
        }

        const html = chunk.map(q => {
            const secBadge = q.section_type === 'reading_writing'
                ? '<span class="status-chip status-chip-shared">R&amp;W</span>'
                : '<span class="status-chip status-chip-active">Math</span>';

            const usageBadge = q.is_pretest
                ? '<span class="status-chip text-rose-700 bg-rose-50 border border-rose-100">Pretest</span>'
                : '<span class="status-chip status-chip-readonly">Active</span>';

            const status = q.is_complete
                ? ''
                : ' <span class="inline-flex items-center px-2 py-0.5 rounded-md text-sm font-bold bg-rose-50 text-rose-700 border border-rose-100 uppercase tracking-wide" title="Missing Domain or Difficulty">' + icon('exclamation-triangle-fill', 'w-2.5 h-2.5 mr-1') + ' Incomplete</span>';

            const stem = stripTags(q.stem || '');
            const snippet = stem.length <= 300 ? stem : stem.slice(0, 300) + '…';
            const qNum = q.question_number != null ? escapeHtml(q.question_number) : '-';

            let diffBadge = '';
            const diffLower = (q.difficulty || '').toLowerCase();
            if (diffLower === 'easy') {
                diffBadge = '<span class="status-chip text-emerald-700 bg-emerald-50 border border-emerald-100">Easy</span>';
            } else if (diffLower === 'medium') {
                diffBadge = '<span class="status-chip text-amber-700 bg-amber-50 border border-amber-100">Medium</span>';
            } else {
                diffBadge = '<span class="status-chip text-rose-700 bg-rose-50 border border-rose-100">' + escapeHtml(capitalizeFirstLetter(q.difficulty || '')) + '</span>';
            }

            const isOwner = q.created_by === window.__currentUserId || window.__currentUserRole === 'admin';
            questionOwnership.set(String(q.id), isOwner);
            let actionButtons = '';
            if (isOwner) {
                const detachItem = activeModuleId
                    ? '<button type="button" class="dropdown-item text-amber-700 detach-question-btn" data-id="' + escapeHtml(q.id) + '" data-module-id="' + escapeHtml(activeModuleId) + '">Detach</button>'
                    : '';
                actionButtons = '<div class="actions-dropdown">'
                    + '<button type="button" class="px-2.5 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white text-slate-700 cursor-pointer hover:bg-slate-50 flex items-center gap-1" data-dropdown-trigger="true" aria-expanded="false" aria-label="Toggle actions menu">'
                    + 'Actions ' + icon('chevron-down', 'w-2.5 h-2.5')
                    + '</button>'
                    + '<div class="dropdown-menu hidden">'
                    + '<button type="button" class="dropdown-item edit-question-btn" data-id="' + escapeHtml(q.id) + '">' + icon('pencil', 'w-4 h-4 mr-2') + ' Edit</button>'
                    + detachItem
                    + '<button type="button" class="dropdown-item text-danger delete-question-btn" data-id="' + escapeHtml(q.id) + '">' + icon('trash', 'w-4 h-4 mr-2') + ' Delete</button>'
                    + '</div>'
                    + '</div>';
            } else {
                actionButtons = '<button type="button" class="px-2.5 py-1.5 border border-slate-200 text-slate-600 bg-white hover:bg-slate-50 rounded-lg text-sm font-bold flex items-center gap-1 edit-question-btn cursor-pointer" data-id="' + escapeHtml(q.id) + '" aria-label="View question details">'
                    + icon('eye', 'w-3 h-3 leading-none') + ' View'
                    + '</button>';
            }

            const rowClass = isOwner ? '' : 'row-shared';
            const checkedAttr = questionsSelection.has(q.id) ? ' checked' : '';

            return '<tr class="' + rowClass + '">'
                + '<td class="px-3 py-3.5 text-center"><input type="checkbox" class="question-select-cb w-4 h-4 rounded border-slate-300 text-brand cursor-pointer" data-id="' + escapeHtml(q.id) + '" data-owner="' + (isOwner ? '1' : '0') + '" aria-label="Select question #' + escapeHtml(q.id) + '"' + checkedAttr + '></td>'
                + '<td class="px-5 py-3.5 font-mono font-bold text-slate-500 text-center">' + escapeHtml(q.id) + '</td>'
                + '<td class="px-5 py-3.5 text-center">'
                + '<div class="flex items-center justify-center gap-2">'
                + '<span class="font-bold text-slate-700">' + qNum + '</span>'
                + status
                + '</div>'
                + '</td>'
                + '<td class="px-5 py-3.5 text-center">' + secBadge + '</td>'
                + '<td class="px-5 py-3.5 text-slate-500 font-medium stem-column" title="' + escapeHtml(stem) + '">' + escapeHtml(snippet) + '</td>'
                + '<td class="px-5 py-3.5 text-center">' + usageBadge + '</td>'
                + '<td class="px-5 py-3.5"><span class="text-slate-600 font-semibold text-sm block truncate" title="' + escapeHtml(humanizeUnderscores(q.skill_domain || '')) + '">' + escapeHtml(humanizeUnderscores(q.skill_domain || '')) + '</span></td>'
                + '<td class="px-5 py-3.5 text-center">' + diffBadge + '</td>'
                + '<td class="px-5 py-3.5 text-center">'
                + '<div class="flex justify-center gap-1.5">'
                + actionButtons
                + '</div>'
                + '</td>'
                + '</tr>';
        }).join('');

        tbody.insertAdjacentHTML('beforeend', html);
        index += chunkSize;

        if (index < questions.length) {
            requestAnimationFrame(() => setTimeout(renderChunk, 0));
        } else {
            questionsSelection.syncDom();
            syncQuestionBatchControls();
        }
    }

    renderChunk();
}

export function renderQuestionsPagination(meta, refreshCallback) {
    const wrap = document.getElementById('questionsPoolPagination');
    if (!wrap) return;
    if (!meta || meta.total === 0) {
        wrap.innerHTML = '';
        return;
    }
    const cur = meta.current_page || 1;
    const last = meta.last_page || 1;
    const total = meta.total || 0;
    let html = '<div class="flex flex-wrap justify-between items-center w-full gap-3 px-2">';
    html += '<span class="text-sm font-bold text-slate-500">Page ' + cur + ' of ' + last + ' <span class="mx-1 text-slate-300">•</span> ' + total + ' questions</span>';
    html += '<div class="flex gap-2">';
    html += '<button type="button" class="px-3 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 transition-all duration-150 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer" data-q-page="prev"' + (cur <= 1 ? ' disabled' : '') + '>Previous</button>';
    html += '<button type="button" class="px-3 py-1.5 text-sm font-bold rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 transition-all duration-150 disabled:opacity-40 disabled:cursor-not-allowed cursor-pointer" data-q-page="next"' + (cur >= last ? ' disabled' : '') + '>Next</button>';
    html += '</div></div>';
    wrap.innerHTML = html;

    if (wrap.dataset.bound !== '1') {
        wrap.dataset.bound = '1';
        wrap.addEventListener('click', async e => {
            const btn = e.target.closest('[data-q-page]');
            if (!btn || btn.disabled) return;
            const dir = btn.getAttribute('data-q-page');
            if (dir === 'prev') stepQuestionsPage(-1);
            else if (dir === 'next') stepQuestionsPage(1);
            if (refreshCallback) await refreshCallback();
        });
    }
}

export async function openEditQuestionModal(id, focusTarget = null) {
    try {
        const response = await fetch(`${BASE_URL}/questions/${id}`);
        if (!response.ok) throw new Error('Failed to fetch question data');
        const result = await response.json();
        const question = result.data;

        window.__editingQuestion = question;

        document.getElementById('editQuestionId').value = question.id;
        document.getElementById('editQuestionIdDisplay').textContent = question.id;
        document.getElementById('editQuestionType').value = question.question_type;
        document.getElementById('editDifficulty').value = question.difficulty || '';
        document.getElementById('editSprHint').value = question.spr_hint || '';
        document.getElementById('editIsPretest').checked = !!question.is_pretest;
        document.getElementById('editCalculatorAllowed').checked = !!question.calculator_allowed;
        if (document.getElementById('editExpectedTime')) {
            document.getElementById('editExpectedTime').value = question.expected_time ?? '';
        }
        if (document.getElementById('editExternalId')) {
            document.getElementById('editExternalId').value = question.external_id || '';
        }
        if (document.getElementById('editIrtA')) document.getElementById('editIrtA').value = question.irt_a ?? '';
        if (document.getElementById('editIrtB')) document.getElementById('editIrtB').value = question.irt_b ?? '';
        if (document.getElementById('editIrtC')) document.getElementById('editIrtC').value = question.irt_c ?? '';

        const statusBadge = document.getElementById('editIrtStatusBadge');
        if (statusBadge) {
            const calibrated = question.irt_calibration_status === 'calibrated';
            statusBadge.textContent = calibrated ? 'Calibrated' : 'Provisional';
            statusBadge.className = calibrated
                ? 'inline-flex items-center px-2.5 py-1 rounded-full text-sm font-bold bg-emerald-50 text-emerald-700 border border-emerald-200 uppercase'
                : 'inline-flex items-center px-2.5 py-1 rounded-full text-sm font-bold bg-slate-100 text-slate-600 border border-slate-200 uppercase';
        }

        const sprHintContainer = document.getElementById('editSprHintContainer');
        const sectionType = question.section_type || question.section?.type || '';
        sprHintContainer?.classList.toggle('hidden', sectionType === 'reading_writing');

        const domainSelect = document.getElementById('editSkillDomain');
        const subdomainSelect = document.getElementById('editSkillSubdomain');

        const fillSubdomains = (domain, selected) => {
            subdomainSelect.innerHTML = '<option value="">Select subdomain...</option>';
            skillSubdomainsFor(domain).forEach(subdomain => {
                const opt = document.createElement('option');
                opt.value = subdomain.value;
                opt.textContent = subdomain.label;
                if (subdomain.value === selected) opt.selected = true;
                subdomainSelect.appendChild(opt);
            });
        };

        domainSelect.innerHTML = '<option value="">Select domain...</option>';
        if (SKILL_DOMAINS[sectionType]) {
            SKILL_DOMAINS[sectionType].forEach(domain => {
                const opt = document.createElement('option');
                opt.value = domain.value;
                opt.textContent = domain.label;
                if (domain.value === question.skill_domain) opt.selected = true;
                domainSelect.appendChild(opt);
            });
        }

        fillSubdomains(question.skill_domain, question.skill_subdomain);
        domainSelect.onchange = () => fillSubdomains(domainSelect.value, null);

        // Always allow R&W questions to edit or attach a passage (fixes missing-passage R&W items)
        const passageContainer = document.getElementById('editPassageContainer');
        if (passageContainer) {
            passageContainer.classList.toggle('hidden', sectionType !== 'reading_writing');
        }

        if (question.question_type === 'multiple_choice') {
            document.getElementById('editMcqChoicesContainer').classList.remove('hidden');
            document.getElementById('editSprAnswersContainer').classList.add('hidden');
            ['A', 'B', 'C', 'D'].forEach(lbl => {
                const ci = document.getElementById(`editChoice${lbl}Content`);
                const cr = document.getElementById(`editChoice${lbl}Correct`);
                if (ci) ci.value = '';
                if (cr) cr.checked = false;
            });
            const rawChoices = question.answer_choices || question.answerChoices || [];
            rawChoices.forEach(choice => {
                const contentInput = document.getElementById(`editChoice${choice.label}Content`);
                const correctRadio = document.getElementById(`editChoice${choice.label}Correct`);
                if (contentInput) contentInput.value = choice.content;
                if (correctRadio && (choice.is_correct || choice.is_correct === 1)) correctRadio.checked = true;
            });
        } else {
            document.getElementById('editMcqChoicesContainer').classList.add('hidden');
            document.getElementById('editSprAnswersContainer').classList.remove('hidden');
            const answers = (question.spr_correct_answers || []).map(a => a.answer).join(', ');
            document.getElementById('editSprAnswers').value = answers;
        }

        if (question.explanation) {
            document.getElementById('editRationaleA').value = question.explanation.rationale_a || '';
            document.getElementById('editRationaleB').value = question.explanation.rationale_b || '';
            document.getElementById('editRationaleC').value = question.explanation.rationale_c || '';
            document.getElementById('editRationaleD').value = question.explanation.rationale_d || '';
        } else {
            document.getElementById('editRationaleA').value = '';
            document.getElementById('editRationaleB').value = '';
            document.getElementById('editRationaleC').value = '';
            document.getElementById('editRationaleD').value = '';
        }

        window.__editQuestionFocusTarget = focusTarget || null;
        window.dispatchEvent(new CustomEvent('open-modal', { detail: 'editQuestionModal' }));
    } catch (error) {
        showAlert('danger', error.message);
    }
}
