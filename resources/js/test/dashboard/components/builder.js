import {
    SKILL_DOMAINS,
    skillSubdomainsFor,
    BULK_STORE_URL,
    BASE_URL,
    QUESTIONS_LIST_URL,
    QUESTION_UPDATE_URL_TEMPLATE,
    MODULE_REORDER_QUESTIONS_URL_TEMPLATE,
    QUESTIONS_BATCH_DETACH_URL,
    dashboardJsonResponse,
    dashboardJsonFetch,
    dashboardJsonWithCapacityConfirm,
    dashboardResourceUrl,
} from '../core/config.js';
import { republishTest } from './tests.js';
import { batchDeleteQuestions } from './questions.js';
import { getPremiumToolbar, PREMIUM_EDITOR_OPTIONS } from '../utils/editor-toolbar.js';
import { renderQuestionFields, stripTags, humanizeUnderscores, escapeHtml } from '../utils/text.js';
import { getTomSelectValue, captureTomSelectPreservation } from '../utils/tomselect.js';
import { createBulkSelection } from '../utils/bulk-select.js';
import { showAlert, showCustomConfirm } from '../utils/custom-alert.js';
import { debounce } from '../utils/debounce.js';
import { refreshTestDashboardData } from '../dashboard-data.js';
import { icon } from '../../../shared/icons.js';

let builderBlockCount = 0;
const builderEditors = {};
export let builderWorkspaceGeneration = 0;
let isSavingBuilder = false;
let builderSidebarSelection = null;
let hasPendingOrderChanges = false;

function readBlockMetadata(block) {
    const expTime = block.querySelector('.builder-expected-time')?.value?.trim() || '';
    const irtA = block.querySelector('.builder-irt-a')?.value?.trim() || '';
    const irtB = block.querySelector('.builder-irt-b')?.value?.trim() || '';
    const irtC = block.querySelector('.builder-irt-c')?.value?.trim() || '';
    return {
        skill_subdomain: block.querySelector('.builder-subdomain')?.value || '',
        is_pretest: Boolean(block.querySelector('.builder-is-pretest')?.checked),
        spr_hint: block.querySelector('.builder-spr-hint')?.value?.trim() || '',
        expected_time: expTime === '' ? '' : Number(expTime),
        external_id: block.querySelector('.builder-external-id')?.value?.trim() || '',
        calculator_allowed: block.querySelector('.builder-calculator-allowed')?.checked ?? true,
        irt_a: irtA === '' ? '' : Number(irtA),
        irt_b: irtB === '' ? '' : Number(irtB),
        irt_c: irtC === '' ? '' : Number(irtC),
        rationale_a: block.querySelector('.builder-rationale-a')?.value?.trim() || '',
        rationale_b: block.querySelector('.builder-rationale-b')?.value?.trim() || '',
        rationale_c: block.querySelector('.builder-rationale-c')?.value?.trim() || '',
        rationale_d: block.querySelector('.builder-rationale-d')?.value?.trim() || '',
    };
}

function writeBlockMetadata(block, src = {}) {
    const subSel = block.querySelector('.builder-subdomain');
    if (subSel && src.skill_subdomain) subSel.value = src.skill_subdomain;
    const preCb = block.querySelector('.builder-is-pretest');
    if (preCb) preCb.checked = Boolean(src.is_pretest);
    const calcCb = block.querySelector('.builder-calculator-allowed');
    if (calcCb) calcCb.checked = src.calculator_allowed !== undefined ? Boolean(src.calculator_allowed) : true;
    const setVal = (sel, val) => {
        const el = block.querySelector(sel);
        if (el) el.value = val ?? '';
    };
    setVal('.builder-spr-hint', src.spr_hint || '');
    setVal('.builder-expected-time', src.expected_time ?? '');
    setVal('.builder-external-id', src.external_id || '');
    setVal('.builder-irt-a', src.irt_a ?? '');
    setVal('.builder-irt-b', src.irt_b ?? '');
    setVal('.builder-irt-c', src.irt_c ?? '');
    const exp = src.explanation && typeof src.explanation === 'object' ? src.explanation : src;
    setVal('.builder-rationale-a', exp.rationale_a ?? src.rationale_a ?? '');
    setVal('.builder-rationale-b', exp.rationale_b ?? src.rationale_b ?? '');
    setVal('.builder-rationale-c', exp.rationale_c ?? src.rationale_c ?? '');
    setVal('.builder-rationale-d', exp.rationale_d ?? src.rationale_d ?? '');
}

function syncBuilderBlockSubdomains(block, selectedSubdomain = '') {
    const subSel = block.querySelector('.builder-subdomain');
    const domain = block.querySelector('.builder-domain')?.value || '';
    if (!subSel) return;
    subSel.innerHTML = '<option value="">Select subdomain...</option>';
    skillSubdomainsFor(domain).forEach(sub => {
        const opt = document.createElement('option');
        opt.value = sub.value;
        opt.textContent = sub.label;
        if (sub.value === selectedSubdomain) opt.selected = true;
        subSel.appendChild(opt);
    });
}

function removeLoadedBlockByQuestionId(qId) {
    const block = document.querySelector(`.builder-block[data-question-id="${qId}"]`);
    if (!block) return;
    const index = block.dataset.index;
    if (builderEditors[`stem_${index}`]) { builderEditors[`stem_${index}`].toTextArea(); delete builderEditors[`stem_${index}`]; }
    if (builderEditors[`passage_${index}`]) { builderEditors[`passage_${index}`].toTextArea(); delete builderEditors[`passage_${index}`]; }
    document.querySelector(`.live-preview-card[data-preview-index="${index}"]`)?.remove();
    block.remove();
}

function initBuilderSidebarToolbar() {
    const tabPane = document.getElementById('builder');
    if (!tabPane || tabPane.dataset.builderToolbarBound === '1') return;
    tabPane.dataset.builderToolbarBound = '1';

    document.getElementById('builderRepublishNowBtn')?.addEventListener('click', async () => {
        const selectedOpt = document.getElementById('builderModuleId')?.selectedOptions?.[0];
        const testId = selectedOpt?.getAttribute('data-test-id');
        if (!testId) return;
        if (!await showCustomConfirm('Republish a new student-facing version with these draft changes?', 'info', 'Republish Test')) return;
        await republishTest(testId, async () => {
            await refreshTestDashboardData(captureTomSelectPreservation(null));
            updateBuilderAdaptiveIrtBadge();
        });
    });

    document.getElementById('builderSaveOrderBtn')?.addEventListener('click', async () => {
        const moduleId = getTomSelectValue('builderModuleId');
        const list = window.__builderExistingQuestions || [];
        if (!moduleId || !list.length) return;
        try {
            const url = dashboardResourceUrl(MODULE_REORDER_QUESTIONS_URL_TEMPLATE, 'modules', moduleId);
            await dashboardJsonFetch(url, 'PUT', { question_ids: list.map(q => q.id) });
            hasPendingOrderChanges = false;
            document.getElementById('builderSaveOrderBtn')?.classList.add('hidden');
            showAlert('success', 'Question order saved.');
            await fetchModuleQuestions(moduleId);
            await refreshTestDashboardData(captureTomSelectPreservation(null));
        } catch (err) {
            showAlert('danger', err.message || 'Failed saving order.');
        }
    });

    document.getElementById('builderSidebarClearBtn')?.addEventListener('click', () => builderSidebarSelection?.clear());

    document.getElementById('builderSidebarLoadBtn')?.addEventListener('click', async () => {
        const ids = builderSidebarSelection?.getSelected() || [];
        for (const qId of ids) {
            if (!document.querySelector(`.builder-block[data-question-id="${qId}"]`)) {
                await loadExistingQuestionIntoWorkspace(qId, false);
            }
        }
        builderSidebarSelection?.clear();
    });

    document.getElementById('builderSidebarDetachBtn')?.addEventListener('click', async () => {
        const moduleId = getTomSelectValue('builderModuleId');
        const ids = (builderSidebarSelection?.getSelected() || []).map(Number);
        if (!moduleId || !ids.length) return;
        if (!await showCustomConfirm(`Detach ${ids.length} question(s) from this module?`, 'warning', 'Detach Selected')) return;
        try {
            const json = await dashboardJsonFetch(QUESTIONS_BATCH_DETACH_URL || `${BASE_URL}/questions/batch-detach`, 'POST', {
                module_id: Number(moduleId),
                question_ids: ids,
            });
            ids.forEach(removeLoadedBlockByQuestionId);
            builderSidebarSelection?.clear();
            showAlert('success', json.message || 'Detached selected questions.');
            await fetchModuleQuestions(moduleId);
            await refreshTestDashboardData(captureTomSelectPreservation(null));
        } catch (err) {
            showAlert('danger', err.message);
        }
    });

    document.getElementById('builderSidebarDeleteBtn')?.addEventListener('click', async () => {
        const moduleId = getTomSelectValue('builderModuleId');
        const ids = (builderSidebarSelection?.getSelected() || []).map(Number);
        if (!ids.length) return;
        if (!await showCustomConfirm(`Move ${ids.length} selected question(s) to Recycle Bin?`, 'warning', 'Delete Selected')) return;

        await batchDeleteQuestions(ids, {
            fallbackError: 'Delete failed.',
            onSuccess: async json => {
                ids.forEach(removeLoadedBlockByQuestionId);
                builderSidebarSelection?.clear();
                showAlert('success', json.message || 'Questions deleted.');
                if (moduleId) await fetchModuleQuestions(moduleId);
                await refreshTestDashboardData(captureTomSelectPreservation(null));
            },
        });
    });
}

export function hasUnsavedChanges() {
    const blocks = document.querySelectorAll('.builder-block');
    for (const block of blocks) {
        if (!block.dataset.questionId) return true; // Draft is unsaved
        if (!isBlockUnchanged(block)) return true; // Modified existing question is unsaved
    }
    return false;
}

window.builderHasUnsavedChanges = hasUnsavedChanges;

window.confirmBuilderNavigation = function() {
    if (hasUnsavedChanges()) {
        return confirm('You have unsaved question cards. Leave Easy Builder?');
    }
    return true;
};

window.addEventListener('beforeunload', (event) => {
    if (hasUnsavedChanges()) {
        event.preventDefault();
        event.returnValue = 'You have unsaved changes in the Question Builder. Are you sure you want to leave?';
        return event.returnValue;
    }
});

export function updateBuilderGridState() {
    const grid = document.getElementById('builderMainGrid');
    if (!grid) return;

    const blockCount = document.querySelectorAll('.builder-block').length;
    const existingCount = (window.__builderExistingQuestions || []).length;

    if (blockCount === 0 && existingCount === 0) {
        grid.classList.add('builder-grid-empty');
    } else {
        grid.classList.remove('builder-grid-empty');
    }

    const container = document.getElementById('builderBlocksContainer');
    if (container) {
        const placeholder = container.querySelector('.builder-workspace-placeholder');
        if (blockCount === 0 && existingCount > 0) {
            if (!placeholder) {
                const div = document.createElement('div');
                div.className = "text-slate-500 text-center py-12 px-4 border border-dashed border-slate-200 rounded-2xl bg-slate-50 builder-workspace-placeholder";
                div.innerHTML = `
                    ${icon('arrow-left-circle', 'w-9 h-9 block mb-3 text-brand')}
                    <p class="text-sm text-slate-500 font-medium leading-relaxed mb-0">
                        This module has <strong class="text-brand">${existingCount}</strong> existing question(s).<br>
                        Select a question from the <strong class="text-brand">Workspace Index</strong> on the left to edit it,<br>
                        or click <strong class="text-brand">Add Another Question</strong> below to create a new one.
                    </p>
                `;
                container.appendChild(div);
            }
        } else if (blockCount > 0 && placeholder) {
            placeholder.remove();
        }
    }

    const selectEl = document.getElementById('builderModuleId');
    const moduleId = getTomSelectValue('builderModuleId') || selectEl?.value || '';
    const selectedOpt = moduleId && selectEl
        ? Array.from(selectEl.options).find(opt => String(opt.value) === String(moduleId))
        : selectEl?.selectedOptions?.[0];

    const totalLimit = Number(selectedOpt?.getAttribute('data-total-questions') || 0);

    const unsavedNewCount = document.querySelectorAll('.builder-block:not([data-question-id])').length;
    const baseExistingCount = window.__builderExistingQuestions !== undefined
        ? existingCount
        : Number(selectedOpt?.getAttribute('data-questions-count') || 0);
    const projectedModuleTotal = baseExistingCount + unsavedNewCount;
    const isOverLimit = Boolean(moduleId) && totalLimit > 0 && projectedModuleTotal > totalLimit;

    // Update the counter badge
    const badge = document.getElementById('builderActiveCountBadge');
    if (badge) {
        if (moduleId && totalLimit > 0) {
            const label = `${projectedModuleTotal} / ${totalLimit} questions`;
            badge.textContent = isOverLimit ? `${label} (+${projectedModuleTotal - totalLimit} over)` : label;
            badge.className = isOverLimit
                ? 'bg-amber-50 border border-amber-300 text-amber-800 font-bold px-3 py-1 text-sm rounded-full'
                : 'bg-[var(--color-brand-soft)] border border-brand/20 text-brand font-bold px-3 py-1 text-sm rounded-full';
        } else {
            badge.textContent = blockCount === 1 ? '1 question' : `${blockCount} questions`;
            badge.className = blockCount === 0
                ? 'bg-slate-100 border border-slate-200 text-slate-500 font-bold px-3 py-1 text-sm rounded-full'
                : 'bg-[var(--color-brand-soft)] border border-brand/20 text-brand font-bold px-3 py-1 text-sm rounded-full';
        }
    }

    const capAlert = document.getElementById('builderCapacityWarningAlert');
    const capText = document.getElementById('builderCapacityWarningText');
    if (capAlert && capText) {
        if (isOverLimit) {
            const excess = projectedModuleTotal - totalLimit;
            const draftNote = unsavedNewCount > 0 ? ` (includes ${unsavedNewCount} unsaved new card(s))` : '';
            capText.textContent = `Module question limit exceeded: ${projectedModuleTotal} / ${totalLimit} questions (+${excess} over)${draftNote}.`;
            capAlert.classList.remove('hidden');
        } else {
            capAlert.classList.add('hidden');
        }
    }

    updateBuilderAdaptiveIrtBadge();
}

export function updateBuilderAdaptiveIrtBadge() {
    initBuilderSidebarToolbar();
    const selectEl = document.getElementById('builderModuleId');
    const selectedOpt = selectEl?.selectedOptions?.[0];

    const unpublishedAlert = document.getElementById('builderUnpublishedChangesAlert');
    if (unpublishedAlert) {
        const testId = selectedOpt?.getAttribute('data-test-id');
        const hasUnpublishedAttr = selectedOpt?.getAttribute('data-has-unpublished-changes') === 'true';
        const test = window.__tdLatestTests?.find(t => String(t.id) === String(testId));
        const hasUnpublished = test ? Boolean(test.has_unpublished_changes) : hasUnpublishedAttr;
        unpublishedAlert.classList.toggle('hidden', !hasUnpublished);
    }

    const badge = document.getElementById('builderAdaptiveIrtBadge');
    if (!badge) return;

    const sectionId = selectedOpt?.getAttribute('data-section-id');

    if (!sectionId || !Array.isArray(window.__tdSectionsData)) {
        badge.classList.add('hidden');
        return;
    }

    const section = window.__tdSectionsData.find(s => String(s.id) === String(sectionId));
    if (!section || !section.adaptive_irt) {
        badge.classList.add('hidden');
        return;
    }

    badge.classList.remove('hidden');
    if (section.adaptive_irt.has_data) {
        const diff = Number(section.adaptive_irt.diff);
        const prefix = diff >= 0 ? '+' : '';
        const tooltip = `Hard mean: ${section.adaptive_irt.hard_mean} | Easy mean: ${section.adaptive_irt.easy_mean} (Target ≥ +0.50b)`;
        badge.title = tooltip;

        if (section.adaptive_irt.meets_target) {
            badge.textContent = `M2 IRT Δb: ${prefix}${diff.toFixed(2)}b (Optimal)`;
            badge.className = 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20 font-bold px-3 py-1 text-sm rounded-full';
        } else {
            badge.textContent = `M2 IRT Δb: ${prefix}${diff.toFixed(2)}b (<0.50)`;
            badge.className = 'bg-amber-50 text-amber-700 ring-1 ring-inset ring-amber-600/20 font-bold px-3 py-1 text-sm rounded-full';
        }
    } else {
        const easyTxt = section.adaptive_irt.easy_mean !== null ? section.adaptive_irt.easy_mean : 'None';
        const hardTxt = section.adaptive_irt.hard_mean !== null ? section.adaptive_irt.hard_mean : 'None';
        badge.title = `Easy: ${easyTxt} | Hard: ${hardTxt}`;
        badge.textContent = 'M2 IRT Δb: Pending items';
        badge.className = 'bg-slate-100 text-slate-500 ring-1 ring-inset ring-slate-200 font-medium px-3 py-1 text-sm rounded-full';
    }
}

export function setupBlockBindings(block) {
    const mcqRadio = block.querySelector('.builder-format-mcq');
    const sprRadio = block.querySelector('.builder-format-spr');
    const mcqContainer = block.querySelector('.builder-mcq-container');
    const sprContainer = block.querySelector('.builder-spr-container');

    const updateFormatView = () => {
        if (mcqRadio.checked) {
            mcqContainer.classList.remove('hidden');
            sprContainer.classList.add('hidden');
            mcqRadio.setAttribute('aria-checked', 'true');
            sprRadio.setAttribute('aria-checked', 'false');
        } else {
            mcqContainer.classList.add('hidden');
            sprContainer.classList.remove('hidden');
            mcqRadio.setAttribute('aria-checked', 'false');
            sprRadio.setAttribute('aria-checked', 'true');
        }
        debouncedUpdateLivePreview(block);
        updateSidebarNavigator();
        updateBuilderGridState();
    };

    mcqRadio.addEventListener('change', updateFormatView);
    sprRadio.addEventListener('change', updateFormatView);

    // Bind other changes
    block.querySelectorAll('input, select, textarea').forEach(el => {
        if (el.classList.contains('builder-stem') || el.classList.contains('builder-passage')) return;

        const handleChange = () => {
            debouncedUpdateLivePreview(block);
            triggerBuilderAutoSave();
            if (el.classList.contains('builder-difficulty') || el.classList.contains('builder-domain')) {
                updateSidebarNavigator();
            }
        };

        el.addEventListener('input', handleChange);
        el.addEventListener('change', handleChange);
    });

    // Run once initially
    updateFormatView();
}

export function debouncedUpdateLivePreview(block) {
    const index = block.dataset.index;
    debounce(`builderLivePreview:${index}`, () => renderLivePreviewCard(block), 250);
}

// Preview rendering is a server round-trip now, so a slow response for an older
// keystroke must never overwrite a newer one.
const builderPreviewRenderSequence = new Map();

export async function renderLivePreviewCard(block) {
    const index = block.dataset.index;
    const drawer = document.getElementById('builderLivePreviewDrawer');
    if (!drawer) return;

    // Remove placeholder if it exists
    const placeholder = drawer.querySelector('.text-slate-500.text-center, .text-muted.text-center');
    if (placeholder) placeholder.remove();

    let previewCard = drawer.querySelector(`[data-preview-index="${index}"]`);
    if (!previewCard) {
        previewCard = document.createElement('div');
        previewCard.className = "mb-4 border border-slate-200 bg-slate-50/50 rounded-xl live-preview-card overflow-hidden transition-all duration-200 shadow-sm";
        previewCard.dataset.previewIndex = index;
        drawer.appendChild(previewCard);
    }

    const existingQs = window.__builderExistingQuestions || [];
    let qNum = 1;
    const qId = block.dataset.questionId;
    if (qId) {
        const qIndex = existingQs.findIndex(q => String(q.id) === String(qId));
        qNum = qIndex !== -1 ? (existingQs[qIndex].question_number || (qIndex + 1)) : 1;
    } else {
        const allBlocks = [...document.querySelectorAll('.builder-block')];
        const newBlocks = allBlocks.filter(b => !b.dataset.questionId);
        const draftIndex = newBlocks.indexOf(block);
        qNum = existingQs.length + draftIndex + 1;
    }

    const stemValue = builderEditors[`stem_${index}`] ? builderEditors[`stem_${index}`].value() : '';
    const passageValue = builderEditors[`passage_${index}`] ? builderEditors[`passage_${index}`].value() : '';
    const qType = block.querySelector('.builder-format-mcq').checked ? 'multiple_choice' : 'student_produced_response';
    const explanationValue = block.querySelector('.builder-explanation').value.trim();

    const type = document.getElementById('builderModuleId').selectedOptions[0]?.getAttribute('data-section-type');
    const showPassage = type === 'reading_writing' && passageValue.trim() !== '';

    const choiceInputs = [...block.querySelectorAll('.builder-choice-content')];
    const fields = {
        stem: stemValue,
        passage: showPassage ? passageValue : '',
        explanation: explanationValue,
    };
    choiceInputs.forEach(input => {
        fields[`choice_${input.getAttribute('data-label')}`] = input.value.trim();
    });

    const sequence = (builderPreviewRenderSequence.get(index) || 0) + 1;
    builderPreviewRenderSequence.set(index, sequence);
    const rendered = await renderQuestionFields(fields);
    if (builderPreviewRenderSequence.get(index) !== sequence) return;

    let passageHtml = '';
    if (showPassage) {
        passageHtml = `<div class="passage-preview question-content p-3.5 mb-3.5 bg-slate-50 rounded-lg border border-slate-200">${rendered.passage || ''}</div>`;
    }

    let questionBodyHtml = '';
    if (qType === 'multiple_choice') {
        const correctLabel = block.querySelector('.builder-correct-radio:checked')?.value || 'A';
        let choicesHtml = '';
        choiceInputs.forEach(input => {
            const label = input.getAttribute('data-label');
            const rawVal = input.value.trim();
            const content = rawVal ? (rendered[`choice_${label}`] || '') : `<span class="text-slate-500 italic">Option ${label} content...</span>`;
            const isCorrect = label === correctLabel;

            const choiceBorderClass = isCorrect ? 'border-emerald-250' : 'border-slate-200';
            const choiceBgClass = isCorrect ? 'bg-emerald-50/55' : 'bg-white';
            const choiceTextClass = isCorrect ? 'text-emerald-800 font-semibold' : 'text-slate-600';

            choicesHtml += `
                <div class="flex items-start gap-2.5 mb-2.5 p-3 rounded-lg border transition-colors duration-150 ${choiceBorderClass} ${choiceBgClass} ${choiceTextClass}">
                    <div class="rounded-full flex items-center justify-center font-bold text-white shrink-0 ${isCorrect ? 'bg-emerald-600' : 'bg-slate-400'}" style="width: 20px; height: 20px; font-size: 10px;">
                        ${label}
                    </div>
                    <div class="grow question-content choice-content">${content}</div>
                </div>
            `;
        });
        questionBodyHtml = `<div class="choices-preview mt-3.5">${choicesHtml}</div>`;
    } else {
        const sprVal = escapeHtml(block.querySelector('.builder-spr-answers').value.trim()) || '______';
        questionBodyHtml = `
            <div class="answer-input-container p-3.5 bg-amber-50/30 rounded-lg mt-3.5 border border-amber-200">
                <label class="block mb-2 font-bold text-amber-800 text-sm uppercase tracking-wider">${icon('pencil-fill', 'w-4 h-4')} Student Produced Response:</label>
                <div class="w-full max-w-[140px] px-3 py-1.5 rounded-lg border border-amber-200 bg-white font-mono text-center text-base text-amber-700 tracking-wider">
                    ${sprVal}
                </div>
            </div>
        `;
    }

    let explanationHtml = '';
    if (explanationValue) {
        explanationHtml = `
            <div class="explanation-preview p-3.5 mt-3 bg-slate-50 rounded-lg border border-slate-200">
                <strong class="text-slate-700 font-bold uppercase text-sm tracking-wider block mb-1">Explanation</strong>
                <div class="question-content">${rendered.explanation || ''}</div>
            </div>
        `;
    }

    previewCard.innerHTML = `
        <div class="bg-slate-50 px-4 py-2.5 border-b border-slate-200 flex justify-between items-center">
            <span class="font-bold text-sm text-brand">${icon('file-earmark-text', 'w-4 h-4')} Live Preview Q#${qNum}</span>
            <span class="bg-slate-200 text-slate-600 font-mono text-[9px] px-2 py-0.5 rounded-md uppercase tracking-wider">${qType === 'multiple_choice' ? 'MCQ' : 'SPR'}</span>
        </div>
        <div class="p-4 space-y-3.5">
            ${passageHtml}
            <div class="stem-preview question-content">${stemValue ? (rendered.stem || '') : '<span class="text-slate-500 italic">Enter question stem to view preview...</span>'}</div>
            ${questionBodyHtml}
            ${explanationHtml}
        </div>
    `;

    if (window.smartRenderMath) {
        window.smartRenderMath(previewCard);
    }
}

export function syncLivePreviewScroll(block) {
    if (!block) return;
    const index = block.dataset.index;
    const previewCard = document.querySelector(`[data-preview-index="${index}"]`);
    const drawer = document.getElementById('builderLivePreviewDrawer');
    if (previewCard && drawer) {
        const drawerRect = drawer.getBoundingClientRect();
        const cardRect = previewCard.getBoundingClientRect();
        const relativeTop = cardRect.top - drawerRect.top + drawer.scrollTop;
        drawer.scrollTo({
            top: relativeTop - 10,
            behavior: 'smooth'
        });
    }
}

export function highlightSidebarItem(block) {
    const navigator = document.getElementById('builderSidebarNavigator');
    if (!navigator) return;

    navigator.querySelectorAll('.list-group-item').forEach(el => {
        el.classList.remove('border-brand/50', 'bg-[var(--color-brand-soft)]');
    });

    const qId = block.dataset.questionId;
    const index = block.dataset.index;

    let targetItem = null;
    if (qId) {
        targetItem = navigator.querySelector(`[data-nav-question-id="${qId}"]`);
    } else {
        targetItem = navigator.querySelector(`[data-nav-index="${index}"]`);
    }

    if (targetItem) {
        targetItem.classList.add('border-brand/50', 'bg-[var(--color-brand-soft)]');
        targetItem.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
}

export function bindBlockInteractiveEvents(block) {
    const handleActive = () => {
        syncLivePreviewScroll(block);
        highlightSidebarItem(block);
    };

    block.addEventListener('focusin', handleActive);
    block.addEventListener('click', handleActive);
}

export function refreshQuestionBlockNumbers() {
    const existingQs = window.__builderExistingQuestions || [];
    const blocks = document.querySelectorAll('.builder-block');
    const drawer = document.getElementById('builderLivePreviewDrawer');
    const newBlocks = [...blocks].filter(b => !b.dataset.questionId);

    blocks.forEach((block) => {
        const index = block.dataset.index;
        let qNum = 1;
        const qId = block.dataset.questionId;

        if (qId) {
            const qIndex = existingQs.findIndex(q => String(q.id) === String(qId));
            qNum = qIndex !== -1 ? (existingQs[qIndex].question_number || (qIndex + 1)) : 1;
        } else {
            const draftIndex = newBlocks.indexOf(block);
            qNum = existingQs.length + draftIndex + 1;
        }

        const titleEl = block.querySelector('.text-sm.font-extrabold.text-white') || block.querySelector('.text-secondary') || block.querySelector('.text-sm.font-bold.text-slate-800');
        if (titleEl) {
            if (qId) {
                titleEl.innerHTML = `${icon('question-circle', 'w-4 h-4 text-brand')} Question #${qNum} <span class="bg-[var(--color-brand-soft)] border border-brand/20 text-brand font-bold px-1.5 py-0.5 text-sm rounded uppercase ml-2">Existing ID: ${qId}</span>`;
            } else {
                titleEl.innerHTML = `${icon('question-circle', 'w-4 h-4 text-brand')} Question #${qNum}`;
            }
        }

        if (drawer) {
            const previewCard = drawer.querySelector(`[data-preview-index="${index}"]`);
            if (previewCard) {
                const textEl = previewCard.querySelector('.card-header span.fw-bold');
                if (textEl) {
                    textEl.innerHTML = `${icon('file-earmark-text', 'w-4 h-4')} Live Preview Q#${qNum}`;
                }
            }
        }
    });
}

export function isBlockUnchanged(block) {
    const qId = block.dataset.questionId;
    if (!qId) return false; // Drafts are not considered loaded questions

    window.__builderLoadedQuestionsOriginal = window.__builderLoadedQuestionsOriginal || {};
    const original = window.__builderLoadedQuestionsOriginal[qId];
    if (!original) return true; // Safe fallback

    const index = block.dataset.index;
    const stem = builderEditors[`stem_${index}`] ? builderEditors[`stem_${index}`].value().trim() : '';
    const passageContent = builderEditors[`passage_${index}`] ? builderEditors[`passage_${index}`].value().trim() : '';
    const difficulty = block.querySelector('.builder-difficulty').value;
    const skillDomain = block.querySelector('.builder-domain').value;
    const questionType = block.querySelector('.builder-format-mcq').checked ? 'multiple_choice' : 'student_produced_response';
    const explanation = block.querySelector('.builder-explanation').value.trim();

    const meta = readBlockMetadata(block);
    if (stem !== original.stem) return false;
    if (passageContent !== original.passage_content) return false;
    if (difficulty !== original.difficulty) return false;
    if (skillDomain !== original.skill_domain) return false;
    if (questionType !== original.question_type) return false;
    if (explanation !== original.explanation) return false;
    for (const key of Object.keys(meta)) {
        if (String(meta[key] ?? '') !== String(original[key] ?? '')) return false;
    }

    if (questionType === 'multiple_choice') {
        const correctChoice = block.querySelector('.builder-correct-radio:checked')?.value || '';
        const originalCorrect = original.choices.find(c => c.is_correct)?.label || '';
        if (correctChoice !== originalCorrect) return false;

        for (const choice of original.choices) {
            const input = block.querySelector(`.builder-choice-content[data-label="${choice.label}"]`);
            if (input && input.value.trim() !== choice.content.trim()) return false;
        }
    } else {
        const sprAnswers = block.querySelector('.builder-spr-answers').value.trim();
        if (sprAnswers !== original.spr_answers) return false;
    }

    return true;
}

export function clearUnchangedQuestions() {
    const blocks = document.querySelectorAll('.builder-block');
    let clearedCount = 0;

    blocks.forEach(block => {
        if (isBlockUnchanged(block)) {
            const index = block.dataset.index;
            if (builderEditors[`stem_${index}`]) { builderEditors[`stem_${index}`].toTextArea(); delete builderEditors[`stem_${index}`]; }
            if (builderEditors[`passage_${index}`]) { builderEditors[`passage_${index}`].toTextArea(); delete builderEditors[`passage_${index}`]; }
            block.remove();

            const previewCard = document.querySelector(`[data-preview-index="${index}"]`);
            if (previewCard) previewCard.remove();

            clearedCount++;
        }
    });

    if (clearedCount > 0) {
        triggerBuilderAutoSave();
        refreshQuestionBlockNumbers();
        updateSidebarNavigator();
        updateBuilderGridState();

        const drawer = document.getElementById('builderLivePreviewDrawer');
        if (drawer && drawer.querySelectorAll('[data-preview-index]').length === 0) {
            drawer.innerHTML = `
                <div class="text-slate-500 text-center py-12 text-sm font-medium">
                    ${icon('file-earmark-richtext', 'w-9 h-9 block mb-2 text-slate-350')}
                    Live compilation of STEM and formulas will appear here in real-time
                </div>
            `;
        }
        showAlert('success', `Cleared ${clearedCount} unchanged opened question(s).`);
    } else {
        showAlert('info', 'No unchanged opened question cards found.');
    }
}

export function updateSidebarNavigator() {
    initBuilderSidebarToolbar();
    const navigator = document.getElementById('builderSidebarNavigator');
    if (!navigator) return;

    const existingQs = window.__builderExistingQuestions || [];
    const blocks = document.querySelectorAll('.builder-block');

    if (existingQs.length === 0 && blocks.length === 0) {
        navigator.innerHTML = `
            <div class="text-slate-500 text-center py-8 text-sm font-medium">
                ${icon('layers', 'w-6 h-6 block mb-2 text-slate-350')}
                No questions. Add a question to start.
            </div>
        `;
        builderSidebarSelection?.clear();
        updateBuilderGridState();
        return;
    }

    navigator.innerHTML = '';

    if (existingQs.length > 0) {
        const existingHeader = document.createElement('div');
        existingHeader.className = 'text-sm font-bold text-slate-500 uppercase tracking-wider px-2 py-1 mb-1.5 flex justify-between items-center';
        existingHeader.innerHTML = `<span>Module Questions (${existingQs.length})</span>`;
        navigator.appendChild(existingHeader);

        existingQs.forEach((q, i) => {
            navigator.appendChild(buildExistingQuestionNavItem(q, i, existingQs.length, navigator));
        });
    }

    const newBlocks = [...blocks].filter(b => !b.dataset.questionId);
    if (newBlocks.length > 0) {
        const draftHeader = document.createElement('div');
        draftHeader.className = 'text-sm font-bold text-slate-500 uppercase tracking-wider px-2 py-1 mt-3 mb-1.5';
        draftHeader.textContent = `New Drafts (${newBlocks.length})`;
        navigator.appendChild(draftHeader);

        newBlocks.forEach((block, i) => {
            navigator.appendChild(buildDraftNavItem(block, i, existingQs.length, navigator));
        });
    }

    if (!builderSidebarSelection) {
        builderSidebarSelection = createBulkSelection({
            containerSelector: '#builderSidebarNavigator',
            checkboxSelector: '.builder-sidebar-cb',
            selectAllSelector: '#builderSidebarSelectAll',
            barSelector: '#builderSidebarBatchBar',
            countSelector: '#builderSidebarSelectedCount',
            keyAttr: 'data-id',
        });
    } else {
        builderSidebarSelection.bind();
        builderSidebarSelection.syncDom();
    }
    document.getElementById('builderSaveOrderBtn')?.classList.toggle('hidden', !hasPendingOrderChanges);
    updateBuilderGridState();
}

function buildExistingQuestionNavItem(q, i, totalCount, navigator) {
    const qId = q.id;
    const loadedBlock = document.querySelector(`.builder-block[data-question-id="${qId}"]`);
    const isLoaded = !!loadedBlock;

    const item = document.createElement('div');
    item.dataset.navQuestionId = qId;
    item.className = isLoaded
        ? 'list-group-item border border-brand/30 bg-[var(--color-brand-soft)]/50 rounded-xl p-2.5 flex flex-col gap-1.5 mb-2 hover:bg-[var(--color-brand-soft)] transition-all duration-150 active-question-item'
        : 'list-group-item border border-slate-200 bg-white hover:bg-slate-50 rounded-xl p-2.5 flex flex-col gap-1.5 mb-2 transition-all duration-150';

    const stemText = stripTags(q.stem || '');
    const snippet = stemText.length <= 60 ? stemText : stemText.slice(0, 60) + '…';

    const difficultyBadge = q.difficulty
        ? `<span class="bg-slate-100 text-slate-600 text-sm px-1.5 py-0.5 rounded capitalize">${escapeHtml(q.difficulty)}</span>`
        : '';

    const badgeBg = isLoaded ? 'bg-[var(--color-brand-soft)] border border-brand/20' : 'bg-slate-100 border border-slate-200';
    const badgeText = isLoaded ? 'text-brand' : 'text-slate-600';
    const safeDomain = escapeHtml(humanizeUnderscores(q.skill_domain || 'No Domain'));
    const safeQId = escapeHtml(qId);
    const safeQNum = escapeHtml(q.question_number || (i + 1));

    item.innerHTML = `
        <div class="flex items-center justify-between gap-1.5">
            <div class="flex items-center gap-2 min-w-0">
                <input type="checkbox" class="builder-sidebar-cb w-4 h-4 rounded border-slate-300 text-brand cursor-pointer shrink-0 focus-visible:ring-2 focus-visible:ring-brand/30" data-id="${safeQId}" aria-label="Select question #${safeQNum}">
                <button type="button" class="builder-nav-load-btn flex items-center gap-1.5 min-w-0 text-left font-bold text-sm ${isLoaded ? 'text-brand' : 'text-slate-700'} cursor-pointer rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-brand/30">
                    <span>Q#${safeQNum}</span>
                    <span class="font-bold px-1.5 py-0.5 text-sm rounded ${badgeBg} ${badgeText}">
                        ${isLoaded ? 'Editing' : 'Stored'}
                    </span>
                </button>
            </div>
            <div class="flex items-center gap-1 shrink-0">
                <button type="button" class="builder-move-up-btn px-1.5 py-0.5 text-sm rounded border border-slate-200 text-slate-600 hover:bg-slate-100 disabled:opacity-30 cursor-pointer focus-visible:ring-2 focus-visible:ring-brand/30" title="Move up" aria-label="Move up" ${i === 0 ? 'disabled' : ''}>▲</button>
                <button type="button" class="builder-move-down-btn px-1.5 py-0.5 text-sm rounded border border-slate-200 text-slate-600 hover:bg-slate-100 disabled:opacity-30 cursor-pointer focus-visible:ring-2 focus-visible:ring-brand/30" title="Move down" aria-label="Move down" ${i >= totalCount - 1 ? 'disabled' : ''}>▼</button>
            </div>
        </div>
        <button type="button" class="builder-nav-load-btn text-left w-full rounded cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-brand/30">
            <div class="text-sm ${isLoaded ? 'text-brand/80' : 'text-slate-600'} truncate" title="${escapeHtml(stemText || '(Empty stem)')}">
                ${escapeHtml(snippet) || '(Empty stem)'}
            </div>
            <div class="flex items-center justify-between gap-1.5 mt-1">
                <span class="text-sm text-slate-500 truncate max-w-[130px]" title="${safeDomain}">${safeDomain}</span>
                <span class="text-sm font-mono text-slate-500">ID:${escapeHtml(q.id)}</span>
                ${difficultyBadge}
            </div>
        </button>
    `;

    const moveBy = delta => {
        const arr = window.__builderExistingQuestions;
        const nextIdx = i + delta;
        if (!Array.isArray(arr) || nextIdx < 0 || nextIdx >= arr.length) return;
        [arr[nextIdx], arr[i]] = [arr[i], arr[nextIdx]];
        arr.forEach((row, idx) => { row.question_number = idx + 1; });
        hasPendingOrderChanges = true;
        updateSidebarNavigator();
    };

    item.querySelector('.builder-move-up-btn')?.addEventListener('click', () => moveBy(-1));
    item.querySelector('.builder-move-down-btn')?.addEventListener('click', () => moveBy(1));

    item.querySelectorAll('.builder-nav-load-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            if (isSavingBuilder) return;
            if (isLoaded) {
                renderLivePreviewCard(loadedBlock);
                loadedBlock.scrollIntoView({ behavior: 'smooth', block: 'start' });
                syncLivePreviewScroll(loadedBlock);
                navigator.querySelectorAll('.list-group-item').forEach(el => el.classList.remove('border-brand/50', 'bg-[var(--color-brand-soft)]'));
                item.classList.add('border-brand/50', 'bg-[var(--color-brand-soft)]');
            } else {
                await loadExistingQuestionIntoWorkspace(qId);
            }
        });
    });

    return item;
}

/**
 * Build one "New Drafts" sidebar entry for an unsaved block in the workspace.
 */
function buildDraftNavItem(block, i, existingCount, navigator) {
    const index = block.dataset.index;
    const qType = block.querySelector('.builder-format-mcq').checked ? 'MCQ' : 'SPR';
    const difficulty = block.querySelector('.builder-difficulty').value || 'N/A';
    const domainVal = block.querySelector('.builder-domain').value || '';
    const stemVal = builderEditors[`stem_${index}`] ? builderEditors[`stem_${index}`].value() : '';
    const stemText = stripTags(stemVal || '');
    const snippet = stemText.length <= 60 ? stemText : stemText.slice(0, 60) + '…';

    let domainLabel = 'No Domain';
    if (domainVal) {
        domainLabel = domainVal.split('_').map(w => w.charAt(0).toUpperCase() + w.slice(1)).join(' ');
    }

    const item = document.createElement('a');
    item.href = "javascript:void(0)";
    item.dataset.navIndex = index;
    item.className = "list-group-item list-group-item-action border border-slate-200 bg-white hover:bg-slate-50 rounded-xl p-2.5 flex flex-col gap-1 mb-2 transition-all duration-150";

    item.innerHTML = `
        <div class="flex items-center justify-between gap-2">
            <span class="font-bold text-sm text-brand">
                Q#${existingCount + i + 1}
                <span class="bg-[var(--color-brand-soft)] border border-brand/20 text-brand font-bold px-1.5 py-0.5 text-sm rounded uppercase">Draft</span>
            </span>
            <span class="badge bg-slate-100 border border-slate-200 text-slate-600 font-mono text-sm uppercase">${qType}</span>
        </div>
        <div class="text-sm text-slate-500 truncate mt-0.5" title="${escapeHtml(stemText || '(Empty stem)')}">
            ${escapeHtml(snippet) || '(Empty stem)'}
        </div>
        <div class="flex items-center justify-between gap-1 mt-1">
            <span class="text-sm text-slate-500 truncate max-w-[120px]" title="${escapeHtml(domainLabel)}">${escapeHtml(domainLabel)}</span>
            <span class="bg-slate-100 border border-slate-200 text-slate-600 text-sm px-1.5 py-0.5 rounded capitalize">${escapeHtml(difficulty)}</span>
        </div>
    `;

    item.onclick = function () {
        if (isSavingBuilder) return;
        renderLivePreviewCard(block);
        block.scrollIntoView({ behavior: 'smooth', block: 'start' });
        syncLivePreviewScroll(block);
        navigator.querySelectorAll('.list-group-item').forEach(el => el.classList.remove('border-brand/50', 'bg-[var(--color-brand-soft)]'));
        item.classList.add('border-brand/50', 'bg-[var(--color-brand-soft)]');
    };

    return item;
}

export function addBuilderBlock() {
    if (isSavingBuilder) return;
    const moduleId = getTomSelectValue('builderModuleId');
    if (!moduleId) {
        const tsControl = document.querySelector('#builderModuleId + .ts-wrapper .ts-control');
        if (tsControl) {
            tsControl.classList.add('ring-2', 'ring-rose-500', 'border-rose-500', 'animate-shake');
            tsControl.style.borderColor = '#ef4444';
            tsControl.style.boxShadow = '0 0 0 2px rgba(239, 68, 68, 0.2)';

            setTimeout(() => {
                tsControl.classList.remove('animate-shake');
            }, 600);

            const selectEl = document.getElementById('builderModuleId');
            if (selectEl) {
                const clearHighlight = () => {
                    tsControl.classList.remove('ring-2', 'ring-rose-500', 'border-rose-500');
                    tsControl.style.borderColor = '';
                    tsControl.style.boxShadow = '';
                    selectEl.removeEventListener('change', clearHighlight);
                };
                selectEl.addEventListener('change', clearHighlight);
            }
        }
        showAlert('danger', 'Please select a target module first!');
        return;
    }

    builderBlockCount++;
    const template = document.getElementById('builderBlockTemplate').innerHTML;
    const html = template.replace(/{INDEX}/g, builderBlockCount).replace(/{DISPLAY_INDEX}/g, builderBlockCount);

    const container = document.getElementById('builderBlocksContainer');
    const div = document.createElement('div');
    div.innerHTML = html;
    const block = div.firstElementChild;
    container.appendChild(block);

    const stemTextarea = block.querySelector('.builder-stem');
    const passageTextarea = block.querySelector('.builder-passage');
    stemTextarea.id = `stem_${builderBlockCount}`;
    passageTextarea.id = `passage_${builderBlockCount}`;

    syncBuilderBlockDomain(block);

    builderEditors[`stem_${builderBlockCount}`] = new EasyMDE({
        element: stemTextarea,
        placeholder: "Enter question stem...",
        minHeight: "100px",
        toolbar: getPremiumToolbar('builderStem', () => debouncedUpdateLivePreview(block)),
        ...PREMIUM_EDITOR_OPTIONS,
        status: false
    });

    // Listen to change to update preview in real-time
    builderEditors[`stem_${builderBlockCount}`].codemirror.on('change', () => {
        debouncedUpdateLivePreview(block);
        if (window.triggerBuilderAutoSave) window.triggerBuilderAutoSave();
    });

    bindBlockInteractiveEvents(block);
    refreshQuestionBlockNumbers();

    renderLivePreviewCard(block);
    block.scrollIntoView({ behavior: 'smooth', block: 'start' });
    setTimeout(() => syncLivePreviewScroll(block), 100);

    // Bind all format toggles and inputs via setupBlockBindings helper
    setupBlockBindings(block);

    bindRemoveBlockButton(block);

    updateBuilderGridState();
}

export function syncBuilderBlockDomain(block) {
    const moduleId = getTomSelectValue('builderModuleId');
    if (!moduleId) return;
    const type = document.getElementById('builderModuleId').selectedOptions[0].getAttribute('data-section-type');
    const passageContainer = block.querySelector('.builder-passage-container');
    const index = block.dataset.index;

    if (type === 'reading_writing') {
        passageContainer.classList.remove('hidden');
        if (!builderEditors[`passage_${index}`]) {
            builderEditors[`passage_${index}`] = new EasyMDE({
                element: block.querySelector('.builder-passage'),
                placeholder: "Enter passage content...",
                minHeight: "150px",
                toolbar: getPremiumToolbar('builderPassage', () => debouncedUpdateLivePreview(block)),
                ...PREMIUM_EDITOR_OPTIONS,
                status: false
            });

            builderEditors[`passage_${index}`].codemirror.on('change', () => {
                debouncedUpdateLivePreview(block);
                if (window.triggerBuilderAutoSave) window.triggerBuilderAutoSave();
            });
        }
    } else passageContainer.classList.add('hidden');

    const domainSelect = block.querySelector('.builder-domain');
    const currentVal = domainSelect.value;
    const currentSubVal = block.querySelector('.builder-subdomain')?.value || '';
    domainSelect.innerHTML = '<option value="">Select domain...</option>';
    if (type && SKILL_DOMAINS[type]) {
        SKILL_DOMAINS[type].forEach(d => {
            const opt = document.createElement('option');
            opt.value = d.value; opt.textContent = d.label;
            if (d.value === currentVal) opt.selected = true;
            domainSelect.appendChild(opt);
        });
    }
    syncBuilderBlockSubdomains(block, currentSubVal);
    if (domainSelect.dataset.subBound !== '1') {
        domainSelect.dataset.subBound = '1';
        domainSelect.addEventListener('change', () => syncBuilderBlockSubdomains(block, ''));
    }
}

/**
 * Wires the block's remove button: tears down its EasyMDE editors, removes the
 * block and its live-preview card, and refreshes the surrounding UI state.
 * Shared by addBuilderBlock and loadExistingQuestionIntoWorkspace — both build a
 * block the same way and need the exact same teardown.
 */
function bindRemoveBlockButton(block) {
    block.querySelector('.remove-block-btn').onclick = function () {
        if (isSavingBuilder) return;
        const index = block.dataset.index;
        if (builderEditors[`stem_${index}`]) { builderEditors[`stem_${index}`].toTextArea(); delete builderEditors[`stem_${index}`]; }
        if (builderEditors[`passage_${index}`]) { builderEditors[`passage_${index}`].toTextArea(); delete builderEditors[`passage_${index}`]; }
        block.remove();
        triggerBuilderAutoSave();

        const previewCard = document.querySelector(`[data-preview-index="${index}"]`);
        if (previewCard) previewCard.remove();

        const drawer = document.getElementById('builderLivePreviewDrawer');
        if (drawer && drawer.querySelectorAll('[data-preview-index]').length === 0) {
            drawer.innerHTML = `
                <div class="text-slate-500 text-center py-12 text-sm font-medium">
                    ${icon('file-earmark-richtext', 'w-9 h-9 block mb-2 text-slate-350')}
                    Live compilation of STEM and formulas will appear here in real-time
                </div>
            `;
        }

        refreshQuestionBlockNumbers();
        updateSidebarNavigator();
        updateBuilderGridState();
    };
}

let autoSaveTimeout = null;

export function cancelBuilderAutoSave() {
    if (autoSaveTimeout) {
        clearTimeout(autoSaveTimeout);
        autoSaveTimeout = null;
    }
}

export function getBuilderEditors() { return builderEditors; }
export function resetBuilderBlockCount() { builderBlockCount = 0; }

export function clearBuilderWorkspace(clearDraft = false) {
    ++builderWorkspaceGeneration;
    // Invalidate any in-flight module/question detail requests
    ++fetchModuleQuestionsToken;
    if (fetchModuleQuestionsAbortController) {
        fetchModuleQuestionsAbortController.abort();
        fetchModuleQuestionsAbortController = null;
    }

    // Cancel pending auto-save timeout
    cancelBuilderAutoSave();

    // Destroy all EasyMDE editors to prevent memory leaks
    Object.keys(builderEditors).forEach(key => {
        if (builderEditors[key]) {
            builderEditors[key].toTextArea();
            delete builderEditors[key];
        }
    });

    // Clear containers
    const container = document.getElementById('builderBlocksContainer');
    if (container) container.innerHTML = '';

    const previewDrawer = document.getElementById('builderLivePreviewDrawer');
    if (previewDrawer) {
        previewDrawer.innerHTML = `
            <div class="text-slate-500 text-center py-12 text-sm font-medium">
                ${icon('file-earmark-richtext', 'w-9 h-9 block mb-2 text-slate-350')}
                Live compilation of STEM and formulas will appear here in real-time
            </div>
        `;
    }

    // Reset block count
    resetBuilderBlockCount();

    // Clear scoped and legacy localStorage draft only when deliberately requested
    if (clearDraft) {
        clearBuilderDraft();
    }

    // Clear existing questions list
    window.__builderExistingQuestions = [];
    window.__builderLoadedQuestionsOriginal = {};

    // Update navigator
    updateSidebarNavigator();
    updateBuilderGridState();
}

let fetchModuleQuestionsAbortController = null;
let fetchModuleQuestionsToken = 0;

export async function fetchModuleQuestions(moduleId) {
    if (fetchModuleQuestionsAbortController) {
        fetchModuleQuestionsAbortController.abort();
    }
    fetchModuleQuestionsAbortController = new AbortController();
    const token = ++fetchModuleQuestionsToken;

    const navigator = document.getElementById('builderSidebarNavigator');
    if (navigator) {
        navigator.innerHTML = `
            <div class="text-slate-500 text-center py-8 text-sm font-medium">
                <div class="animate-spin inline-block w-5 h-5 border-2 border-brand border-t-transparent rounded-full mb-2"></div>
                <div>Fetching existing questions...</div>
            </div>
        `;
    }

    try {
        let url;
        try {
            url = new URL(QUESTIONS_LIST_URL);
        } catch (e) {
            url = new URL(QUESTIONS_LIST_URL, window.location.origin);
        }
        url.searchParams.set('module_id', moduleId);
        url.searchParams.set('per_page', '100');

        const response = await fetch(url.toString(), {
            signal: fetchModuleQuestionsAbortController.signal,
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        });
        if (token !== fetchModuleQuestionsToken) return;
        if (!response.ok) throw new Error('Failed to fetch module questions');
        const json = await response.json();
        if (token !== fetchModuleQuestionsToken) return;
        window.__builderExistingQuestions = json.data || [];
        hasPendingOrderChanges = false;
        builderSidebarSelection?.clear();

        // Auto set Start Position to next number
        const startPosInput = document.getElementById('builderStartPosition');
        if (startPosInput) {
            startPosInput.value = (window.__builderExistingQuestions.length + 1);
        }

        updateSidebarNavigator();
    } catch (err) {
        if (err.name === 'AbortError') return;
        if (token !== fetchModuleQuestionsToken) return;
        console.error(err);
        showAlert('danger', 'Error loading module questions: ' + err.message);
        updateSidebarNavigator();
    }
}

export async function loadExistingQuestionIntoWorkspace(qId, autoScroll = true) {
    if (isSavingBuilder) return;
    const expectedModuleId = getTomSelectValue('builderModuleId');
    const currentToken = fetchModuleQuestionsToken;

    try {
        const response = await fetch(`${BASE_URL}/questions/${qId}`, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        });
        if (!response.ok) throw new Error('Failed to fetch question details');
        const result = await response.json();
        const question = result.data;

        if (!question) throw new Error('No question data found');

        // Drop response if active module or workspace changed while fetching, or if saving
        if (isSavingBuilder || currentToken !== fetchModuleQuestionsToken || getTomSelectValue('builderModuleId') !== expectedModuleId) {
            return;
        }

        // Store original question data for "Clear Unchanged" comparison
        window.__builderLoadedQuestionsOriginal = window.__builderLoadedQuestionsOriginal || {};
        const pContent = question.passage_content || (question.passage ? (typeof question.passage === 'string' ? question.passage : question.passage.content) : '') || '';
        window.__builderLoadedQuestionsOriginal[question.id] = {
            stem: question.stem || '',
            passage_content: pContent,
            difficulty: question.difficulty || '',
            skill_domain: question.skill_domain || '',
            skill_subdomain: question.skill_subdomain || '',
            is_pretest: Boolean(question.is_pretest),
            spr_hint: question.spr_hint || '',
            expected_time: question.expected_time ?? '',
            external_id: question.external_id || '',
            calculator_allowed: question.calculator_allowed !== undefined ? Boolean(question.calculator_allowed) : true,
            irt_a: question.irt_a ?? '',
            irt_b: question.irt_b ?? '',
            irt_c: question.irt_c ?? '',
            rationale_a: question.explanation?.rationale_a || '',
            rationale_b: question.explanation?.rationale_b || '',
            rationale_c: question.explanation?.rationale_c || '',
            rationale_d: question.explanation?.rationale_d || '',
            question_type: question.question_type || 'multiple_choice',
            explanation: question.explanation?.explanation || '',
            choices: (question.answer_choices || question.answerChoices || []).map(c => ({ label: c.label, content: c.content || '', is_correct: c.is_correct === 1 || c.is_correct === true })),
            spr_answers: (question.spr_correct_answers || question.sprCorrectAnswers || []).map(a => a.answer).join(', ')
        };

        // Add a block
        builderBlockCount++;
        const template = document.getElementById('builderBlockTemplate').innerHTML;
        const html = template.replace(/{INDEX}/g, builderBlockCount).replace(/{DISPLAY_INDEX}/g, builderBlockCount);

        const container = document.getElementById('builderBlocksContainer');
        const div = document.createElement('div');
        div.innerHTML = html;
        const block = div.firstElementChild;

        // Set the ID attribute so we know it's an existing question
        block.dataset.questionId = question.id;

        // Update the display title
        const titleEl = block.querySelector('.builder-block-title');
        if (titleEl) {
            titleEl.innerHTML = `${icon('question-circle', 'w-4 h-4 text-amber-500')} Question #${builderBlockCount} <span class="bg-brand/15 text-brand font-extrabold px-1.5 py-0.5 text-sm rounded uppercase ml-2">ID: ${question.id}</span>`;
        }

        container.appendChild(block);

        const stemTextarea = block.querySelector('.builder-stem');
        const passageTextarea = block.querySelector('.builder-passage');
        stemTextarea.id = `stem_${builderBlockCount}`;
        passageTextarea.id = `passage_${builderBlockCount}`;

        // Initialize Skill/Domain dropdown options based on section type
        syncBuilderBlockDomain(block);

        // Prepopulate basic & advanced values
        block.querySelector('.builder-domain').value = question.skill_domain || '';
        syncBuilderBlockSubdomains(block, question.skill_subdomain || '');
        block.querySelector('.builder-difficulty').value = question.difficulty || '';
        block.querySelector('.builder-explanation').value = question.explanation?.explanation || '';
        writeBlockMetadata(block, question);

        // Initialize EasyMDE for Stem
        builderEditors[`stem_${builderBlockCount}`] = new EasyMDE({
            element: stemTextarea,
            placeholder: "Enter question stem...",
            minHeight: "100px",
            toolbar: getPremiumToolbar('builderStem', () => debouncedUpdateLivePreview(block)),
            ...PREMIUM_EDITOR_OPTIONS,
            status: false
        });
        builderEditors[`stem_${builderBlockCount}`].value(question.stem || '');

        // Listen to change to update preview in real-time
        builderEditors[`stem_${builderBlockCount}`].codemirror.on('change', () => {
            debouncedUpdateLivePreview(block);
            if (window.triggerBuilderAutoSave) window.triggerBuilderAutoSave();
        });

        bindBlockInteractiveEvents(block);

        // Initialize Passage if it's Reading & Writing
        const type = document.getElementById('builderModuleId').selectedOptions[0]?.getAttribute('data-section-type');
        const passageContainer = block.querySelector('.builder-passage-container');
        if (type === 'reading_writing') {
            passageContainer.classList.remove('hidden');
            const pContent = question.passage_content || (question.passage ? (typeof question.passage === 'string' ? question.passage : question.passage.content) : '');

            if (builderEditors[`passage_${builderBlockCount}`]) {
                builderEditors[`passage_${builderBlockCount}`].value(pContent || '');
            } else {
                builderEditors[`passage_${builderBlockCount}`] = new EasyMDE({
                    element: passageTextarea,
                    placeholder: "Enter passage content...",
                    minHeight: "150px",
                    toolbar: getPremiumToolbar('builderPassage', () => debouncedUpdateLivePreview(block)),
                    ...PREMIUM_EDITOR_OPTIONS,
                    status: false
                });
                builderEditors[`passage_${builderBlockCount}`].value(pContent || '');

                builderEditors[`passage_${builderBlockCount}`].codemirror.on('change', () => {
                    debouncedUpdateLivePreview(block);
                    if (window.triggerBuilderAutoSave) window.triggerBuilderAutoSave();
                });
            }
        } else {
            passageContainer.classList.add('hidden');
        }

        // Prepopulate MCQ Choices or SPR answers
        const mcqRadio = block.querySelector('.builder-format-mcq');
        const sprRadio = block.querySelector('.builder-format-spr');

        if (question.question_type === 'multiple_choice') {
            mcqRadio.checked = true;
            sprRadio.checked = false;

            const rawChoices = question.answer_choices || question.answerChoices || [];
            rawChoices.forEach(choice => {
                const contentInput = block.querySelector(`.builder-choice-content[data-label="${choice.label}"]`);
                const correctRadio = block.querySelector(`.builder-correct-radio[value="${choice.label}"]`);
                if (contentInput) contentInput.value = choice.content || '';
                if (correctRadio && (choice.is_correct || choice.is_correct === 1)) {
                    correctRadio.checked = true;
                }
            });
        } else {
            mcqRadio.checked = false;
            sprRadio.checked = true;

            const answers = (question.spr_correct_answers || question.sprCorrectAnswers || []).map(a => a.answer).join(', ');
            block.querySelector('.builder-spr-answers').value = answers || '';
        }

        setupBlockBindings(block);

        // Bind remove button (just removes the block from editor workspace, doesn't delete it from database!)
        bindRemoveBlockButton(block);

        updateBuilderGridState();

        // Scroll to block and update active navigator selection
        renderLivePreviewCard(block);
        if (autoScroll) {
            block.scrollIntoView({ behavior: 'smooth', block: 'start' });
            syncLivePreviewScroll(block);
        }
        refreshQuestionBlockNumbers();
        updateSidebarNavigator();

    } catch (err) {
        console.error(err);
        showAlert('danger', 'Error loading question details: ' + err.message);
        updateSidebarNavigator();
    }
}

/**
 * Read one builder block's form fields into a question-data object, showing a
 * validation alert and scrolling to the block if something required is missing.
 * Returns null on validation failure.
 */
function extractAndValidateBlockData(block, sectionType) {
    const index = block.dataset.index;
    const qId = block.dataset.questionId; // present if existing question

    const stem = builderEditors[`stem_${index}`] ? builderEditors[`stem_${index}`].value().trim() : '';
    const passageContent = builderEditors[`passage_${index}`] ? builderEditors[`passage_${index}`].value().trim() : '';
    const difficulty = block.querySelector('.builder-difficulty').value;
    const skillDomain = block.querySelector('.builder-domain').value;
    const questionType = block.querySelector('.builder-format-mcq').checked ? 'multiple_choice' : 'student_produced_response';
    const explanation = block.querySelector('.builder-explanation').value.trim();

    const fail = (message) => {
        block.scrollIntoView({ behavior: 'smooth', block: 'center' });
        showAlert('danger', message);
        return null;
    };

    if (!stem) {
        return fail('Question stem is required.');
    }

    if (sectionType === 'reading_writing' && !passageContent) {
        return fail('Passage content is required for Reading & Writing questions.');
    }

    let choices = [];
    let correctChoice = '';
    let sprAnswers = '';

    if (questionType === 'multiple_choice') {
        correctChoice = block.querySelector('.builder-correct-radio:checked')?.value || '';
        if (!correctChoice) {
            return fail('Please select the correct choice for MCQ questions.');
        }

        let missingChoice = false;
        block.querySelectorAll('.builder-choice-content').forEach(input => {
            const label = input.getAttribute('data-label');
            const content = input.value.trim();
            if (!content) {
                missingChoice = true;
            }
            choices.push({
                label,
                content,
                is_correct: label === correctChoice
            });
        });

        if (missingChoice) {
            return fail('Please fill in all choice options (A, B, C, D) for MCQ questions.');
        }
    } else {
        sprAnswers = block.querySelector('.builder-spr-answers').value.trim();
        if (!sprAnswers) {
            return fail('Accepted answers are required for SPR questions.');
        }
    }

    const meta = readBlockMetadata(block);

    if (qId) {
        const updatePayload = {
            id: qId,
            stem,
            question_type: questionType,
            difficulty,
            skill_domain: skillDomain,
            skill_subdomain: meta.skill_subdomain || null,
            is_pretest: meta.is_pretest ? 1 : 0,
            calculator_allowed: meta.calculator_allowed ? 1 : 0,
            spr_hint: meta.spr_hint || null,
            expected_time: meta.expected_time === '' ? null : meta.expected_time,
            external_id: meta.external_id || null,
            passage_content: passageContent,
            explanation,
            rationale_a: meta.rationale_a || null,
            rationale_b: meta.rationale_b || null,
            rationale_c: meta.rationale_c || null,
            rationale_d: meta.rationale_d || null,
            choices,
            correct_choice: correctChoice,
            spr_answers: sprAnswers,
        };
        if (meta.irt_a !== '') updatePayload.irt_a = meta.irt_a;
        if (meta.irt_b !== '') updatePayload.irt_b = meta.irt_b;
        if (meta.irt_c !== '') updatePayload.irt_c = meta.irt_c;
        return updatePayload;
    }

    // For new questions, the bulk-store endpoint expects spr_correct_answers as array
    const newQItem = {
        stem,
        question_type: questionType,
        difficulty: difficulty || 'medium',
        skill_domain: skillDomain || (sectionType === 'math' ? 'algebra' : 'information_and_ideas'),
        skill_subdomain: meta.skill_subdomain || null,
        is_pretest: meta.is_pretest,
        calculator_allowed: meta.calculator_allowed,
        spr_hint: meta.spr_hint || null,
        external_id: meta.external_id || null,
        explanation,
        rationale_a: meta.rationale_a || null,
        rationale_b: meta.rationale_b || null,
        rationale_c: meta.rationale_c || null,
        rationale_d: meta.rationale_d || null,
    };
    if (meta.expected_time !== '') newQItem.expected_time = meta.expected_time;
    if (meta.irt_a !== '') newQItem.irt_a = meta.irt_a;
    if (meta.irt_b !== '') newQItem.irt_b = meta.irt_b;
    if (meta.irt_c !== '') newQItem.irt_c = meta.irt_c;

    if (sectionType === 'reading_writing' && passageContent) {
        newQItem.passage = {
            content: passageContent,
            passage_type: 'single',
            genre: 'humanities',
        };
    }

    if (questionType === 'multiple_choice') {
        newQItem.choices = choices;
    } else {
        newQItem.spr_correct_answers = sprAnswers.split(/[|,;]+/).map(a => a.trim()).filter(Boolean);
    }

    return newQItem;
}

async function submitExistingQuestionUpdates(existingQuestionsToUpdate, csrfToken) {
    for (const eq of existingQuestionsToUpdate) {
        const response = await fetch(dashboardResourceUrl(QUESTION_UPDATE_URL_TEMPLATE, 'questions', eq.id), {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken
            },
            credentials: 'same-origin',
            body: JSON.stringify(eq)
        });

        if (!response.ok) {
            const message = await dashboardJsonResponse(response, 'PUT').catch(error => error.message);
            throw new Error(`Failed to update existing question ID ${eq.id}: ${message}`);
        }
    }
}

async function submitNewQuestionsBulk(newQuestionsToCreate, moduleId) {
    if (newQuestionsToCreate.length === 0) return { cancelled: false };

    const startPosition = parseInt(document.getElementById('builderStartPosition').value) || 1;
    const bulkPayload = {
        module_id: moduleId,
        start_position: startPosition,
        items: newQuestionsToCreate,
    };

    try {
        return await dashboardJsonWithCapacityConfirm(
            BULK_STORE_URL,
            'POST',
            bulkPayload,
            showCustomConfirm,
            { mode: 'insert' }
        );
    } catch (err) {
        throw new Error(`Failed to save new questions: ${err.message}`);
    }
}

export function getBuilderDraftStorageKey(moduleId = null) {
    const userId = window.__currentUserId || 'user';
    const mId = moduleId || getTomSelectValue('builderModuleId') || 'general';
    return `sat_builder_draft_${userId}_${mId}`;
}

export function clearBuilderDraft(moduleId = null) {
    localStorage.removeItem(getBuilderDraftStorageKey(moduleId));
    localStorage.removeItem('sat_builder_draft');
}

export async function submitBuilderQuestions() {
    if (isSavingBuilder) return;

    const moduleId = getTomSelectValue('builderModuleId');
    if (!moduleId) {
        showAlert('danger', 'Please select a target module first.');
        return;
    }

    const blocks = document.querySelectorAll('.builder-block');
    if (blocks.length === 0) {
        showAlert('danger', 'Please add at least one question to save.');
        return;
    }

    const sectionType = document.getElementById('builderModuleId').selectedOptions[0]?.getAttribute('data-section-type');

    // Capture target module and payload once
    const targetModuleId = moduleId;
    const targetSectionType = sectionType;

    // Prepare save list
    const existingQuestionsToUpdate = [];
    const newQuestionsToCreate = [];
    let hasValidationErrors = false;

    blocks.forEach(block => {
        const questionData = extractAndValidateBlockData(block, targetSectionType);
        if (!questionData) {
            hasValidationErrors = true;
            return;
        }

        if (questionData.id) {
            if (!isBlockUnchanged(block)) {
                existingQuestionsToUpdate.push(questionData);
            }
        } else {
            newQuestionsToCreate.push(questionData);
        }
    });

    if (hasValidationErrors) return;

    if (existingQuestionsToUpdate.length === 0 && newQuestionsToCreate.length === 0) {
        showAlert('info', 'No changed or new questions to save.');
        return;
    }

    isSavingBuilder = true;

    // Set saving state and disable workspace controls
    const submitBtn = document.getElementById('submitBuilderBtn');
    const originalBtnHtml = submitBtn ? submitBtn.innerHTML : '';
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = `<span class="animate-spin inline-block w-4 h-4 border-2 border-white border-t-transparent rounded-full mr-2 text-white"></span> Saving...`;
    }

    const inputsToDisable = document.querySelectorAll('#builder input, #builder button, #builder select, #builder textarea');
    inputsToDisable.forEach(el => el.setAttribute('disabled', 'disabled'));

    const blocksContainer = document.getElementById('builderBlocksContainer');
    if (blocksContainer) {
        blocksContainer.style.pointerEvents = 'none';
    }

    Object.values(builderEditors).forEach(editor => {
        if (editor && editor.codemirror) {
            editor.codemirror.setOption('readOnly', true);
        }
    });

    try {
        const csrfToken = document.querySelector('meta[name="csrf-token"]').content;

        if (newQuestionsToCreate.length > 0) {
            const bulkRes = await submitNewQuestionsBulk(newQuestionsToCreate, targetModuleId);
            if (bulkRes?.cancelled) return;
        }
        if (existingQuestionsToUpdate.length > 0) {
            await submitExistingQuestionUpdates(existingQuestionsToUpdate, csrfToken);
        }

        // Persistence confirmed: clear recovery draft
        clearBuilderDraft(targetModuleId);

        showAlert('success', 'All questions saved successfully!');

        // Clear workspace
        clearBuilderWorkspace();

        // Refresh database and TomSelect elements without failing the save operation
        try {
            if (window.refreshTestDashboardData) {
                await window.refreshTestDashboardData();
            }
            await fetchModuleQuestions(targetModuleId);
        } catch (refreshErr) {
            console.warn('Post-save refresh warning:', refreshErr);
        }

    } catch (err) {
        console.error(err);
        showAlert('danger', err.message || 'Error occurred while saving questions.');
    } finally {
        isSavingBuilder = false;
        if (blocksContainer) {
            blocksContainer.style.pointerEvents = '';
        }
        inputsToDisable.forEach(el => el.removeAttribute('disabled'));
        Object.values(builderEditors).forEach(editor => {
            if (editor && editor.codemirror) {
                editor.codemirror.setOption('readOnly', false);
            }
        });
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalBtnHtml;
        }
    }
}

export async function handleClearBuilder() {
    if (isSavingBuilder) return;
    if (await showCustomConfirm('Are you sure you want to clear all questions from the workspace? Unsaved changes will be lost.', 'warning', 'Clear Workspace')) {
        clearBuilderWorkspace(true);
    }
}

export function triggerBuilderAutoSave() {
    if (isSavingBuilder) return;
    if (autoSaveTimeout) clearTimeout(autoSaveTimeout);
    autoSaveTimeout = setTimeout(() => {
        if (isSavingBuilder) return;
        saveBuilderDraft();
    }, 1500);
}

// Expose to window so builder.js's in-editor onchanges can call it
window.triggerBuilderAutoSave = triggerBuilderAutoSave;

export function saveBuilderDraft() {
    const moduleId = getTomSelectValue('builderModuleId');
    const startPos = document.getElementById('builderStartPosition')?.value || '1';
    const blocks = document.querySelectorAll('.builder-block');
    const storageKey = getBuilderDraftStorageKey(moduleId);

    // If no module is selected and no blocks, just remove draft
    if (!moduleId && blocks.length === 0) {
        localStorage.removeItem(storageKey);
        localStorage.removeItem('sat_builder_draft');
        return;
    }

    const blocksData = [];
    blocks.forEach(block => {
        const index = block.dataset.index;
        const qId = block.dataset.questionId;
        const stem = builderEditors[`stem_${index}`] ? builderEditors[`stem_${index}`].value() : '';
        const passageContent = builderEditors[`passage_${index}`] ? builderEditors[`passage_${index}`].value() : '';
        const difficulty = block.querySelector('.builder-difficulty').value;
        const skillDomain = block.querySelector('.builder-domain').value;
        const questionType = block.querySelector('.builder-format-mcq').checked ? 'multiple_choice' : 'student_produced_response';
        const explanation = block.querySelector('.builder-explanation').value;

        let choices = [];
        let correctChoice = '';
        let sprAnswers = '';

        if (questionType === 'multiple_choice') {
            correctChoice = block.querySelector('.builder-correct-radio:checked')?.value || '';
            block.querySelectorAll('.builder-choice-content').forEach(input => {
                choices.push({
                    label: input.getAttribute('data-label'),
                    content: input.value
                });
            });
        } else {
            sprAnswers = block.querySelector('.builder-spr-answers').value;
        }

        blocksData.push({
            id: qId || null,
            stem,
            passage_content: passageContent,
            difficulty,
            skill_domain: skillDomain,
            question_type: questionType,
            choices,
            correct_choice: correctChoice,
            spr_answers: sprAnswers,
            explanation,
            ...readBlockMetadata(block),
        });
    });

    const draft = {
        moduleId,
        startPosition: startPos,
        blocks: blocksData,
        originalQuestionsData: window.__builderLoadedQuestionsOriginal || {}
    };

    localStorage.setItem(storageKey, JSON.stringify(draft));

    // Show indicator
    const indicator = document.getElementById('builderAutoSaveIndicator');
    if (indicator) {
        const timeEl = indicator.querySelector('.time');
        if (timeEl) {
            const now = new Date();
            const timeStr = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            timeEl.textContent = timeStr;
        }
        indicator.classList.remove('opacity-0');

        // Fade out after 3 seconds
        if (window.__autoSaveFadeTimeout) clearTimeout(window.__autoSaveFadeTimeout);
        window.__autoSaveFadeTimeout = setTimeout(() => {
            indicator.classList.add('opacity-0');
        }, 3000);
    }
}

export async function restoreBuilderDraft(targetModuleId = null) {
    let sourceKey = targetModuleId ? getBuilderDraftStorageKey(targetModuleId) : null;
    let raw = sourceKey ? localStorage.getItem(sourceKey) : null;

    if (!raw && !targetModuleId) {
        const defaultKey = getBuilderDraftStorageKey();
        raw = localStorage.getItem(defaultKey);
        if (raw) {
            sourceKey = defaultKey;
        } else {
            const userId = window.__currentUserId || 'user';
            const prefix = `sat_builder_draft_${userId}_`;
            for (let i = 0; i < localStorage.length; i++) {
                const k = localStorage.key(i);
                if (k && k.startsWith(prefix)) {
                    const candidate = localStorage.getItem(k);
                    if (candidate) {
                        sourceKey = k;
                        raw = candidate;
                        break;
                    }
                }
            }
        }
        if (!raw) {
            sourceKey = 'sat_builder_draft';
            raw = localStorage.getItem('sat_builder_draft');
        }
    }
    if (!raw || !sourceKey) return false;

    try {
        const draft = JSON.parse(raw);
        if (!draft) return false;

        window.__builderLoadedQuestionsOriginal = draft.originalQuestionsData || {};

        const moduleId = draft.moduleId;
        if (!moduleId) return false;

        // 1. Set module select
        const moduleSelect = document.getElementById('builderModuleId');
        if (moduleSelect && moduleSelect.tomselect) {
            moduleSelect.tomselect.setValue(moduleId, true);
        } else if (moduleSelect) {
            moduleSelect.value = moduleId;
        }
        window.dispatchEvent(new CustomEvent('builder-module-synced', { detail: { moduleId } }));

        const currentGen = builderWorkspaceGeneration;

        // Fetch the module's questions list in background so the sidebar navigator is populated correctly!
        await fetchModuleQuestions(moduleId);

        // Recheck workspace identity & generation: if user switched module or cleared workspace while fetching, drop restoration!
        if (currentGen !== builderWorkspaceGeneration || getTomSelectValue('builderModuleId') !== String(moduleId)) {
            return false;
        }

        // Recheck that recovery draft still exists (in case clearBuilderDraft was called during the fetch)
        if (!localStorage.getItem(sourceKey)) {
            return false;
        }

        // 2. Set start position
        const startPosInput = document.getElementById('builderStartPosition');
        if (startPosInput && draft.startPosition) {
            startPosInput.value = draft.startPosition;
        }

        // 3. Reconstruct blocks
        const blocks = draft.blocks || [];
        if (blocks.length === 0) return false;

        // Clear initial blank placeholder if there is any
        const container = document.getElementById('builderBlocksContainer');
        if (container) container.innerHTML = '';
        resetBuilderBlockCount();

        for (const bData of blocks) {
            builderBlockCount++;
            const template = document.getElementById('builderBlockTemplate').innerHTML;
            const html = template.replace(/{INDEX}/g, builderBlockCount).replace(/{DISPLAY_INDEX}/g, builderBlockCount);

            const div = document.createElement('div');
            div.innerHTML = html;
            const block = div.firstElementChild;

            if (bData.id) {
                block.dataset.questionId = bData.id;
                const titleEl = block.querySelector('.builder-block-title');
                if (titleEl) {
                    titleEl.innerHTML = `${icon('question-circle', 'w-4 h-4 text-amber-500')} Question #${builderBlockCount} <span class="bg-brand/15 text-brand font-extrabold px-1.5 py-0.5 text-sm rounded uppercase ml-2">ID: ${bData.id}</span>`;
                }
            }

            container.appendChild(block);

            const stemTextarea = block.querySelector('.builder-stem');
            const passageTextarea = block.querySelector('.builder-passage');
            stemTextarea.id = `stem_${builderBlockCount}`;
            passageTextarea.id = `passage_${builderBlockCount}`;

            syncBuilderBlockDomain(block);

            // Populate values
            block.querySelector('.builder-domain').value = bData.skill_domain || '';
            syncBuilderBlockSubdomains(block, bData.skill_subdomain || '');
            block.querySelector('.builder-difficulty').value = bData.difficulty || '';
            block.querySelector('.builder-explanation').value = bData.explanation || '';
            writeBlockMetadata(block, bData);

            // EasyMDE Stem
            builderEditors[`stem_${builderBlockCount}`] = new EasyMDE({
                element: stemTextarea,
                placeholder: "Enter question stem...",
                minHeight: "100px",
                toolbar: getPremiumToolbar('builderStem', () => debouncedUpdateLivePreview(block)),
                ...PREMIUM_EDITOR_OPTIONS,
                status: false
            });
            builderEditors[`stem_${builderBlockCount}`].value(bData.stem || '');
            builderEditors[`stem_${builderBlockCount}`].codemirror.on('change', () => {
                debouncedUpdateLivePreview(block);
                triggerBuilderAutoSave();
            });

            bindBlockInteractiveEvents(block);

            // EasyMDE Passage
            const type = document.getElementById('builderModuleId').selectedOptions[0]?.getAttribute('data-section-type');
            const passageContainer = block.querySelector('.builder-passage-container');
            if (type === 'reading_writing') {
                passageContainer.classList.remove('hidden');
                if (builderEditors[`passage_${builderBlockCount}`]) {
                    builderEditors[`passage_${builderBlockCount}`].value(bData.passage_content || '');
                } else {
                    builderEditors[`passage_${builderBlockCount}`] = new EasyMDE({
                        element: passageTextarea,
                        placeholder: "Enter passage content...",
                        minHeight: "150px",
                        toolbar: getPremiumToolbar('builderPassage', () => debouncedUpdateLivePreview(block)),
                        ...PREMIUM_EDITOR_OPTIONS,
                        status: false
                    });
                    builderEditors[`passage_${builderBlockCount}`].value(bData.passage_content || '');
                    builderEditors[`passage_${builderBlockCount}`].codemirror.on('change', () => {
                        debouncedUpdateLivePreview(block);
                        triggerBuilderAutoSave();
                    });
                }
            } else {
                passageContainer.classList.add('hidden');
            }

            // Populate MCQ/SPR
            const mcqRadio = block.querySelector('.builder-format-mcq');
            const sprRadio = block.querySelector('.builder-format-spr');

            if (bData.question_type === 'multiple_choice') {
                mcqRadio.checked = true;
                sprRadio.checked = false;

                const rawChoices = bData.choices || [];
                rawChoices.forEach(choice => {
                    const contentInput = block.querySelector(`.builder-choice-content[data-label="${choice.label}"]`);
                    if (contentInput) contentInput.value = choice.content || '';
                });

                if (bData.correct_choice) {
                    const correctRadio = block.querySelector(`.builder-correct-radio[value="${bData.correct_choice}"]`);
                    if (correctRadio) correctRadio.checked = true;
                }
            } else {
                mcqRadio.checked = false;
                sprRadio.checked = true;
                block.querySelector('.builder-spr-answers').value = bData.spr_answers || '';
            }

            setupBlockBindings(block);
            bindRemoveBlockButton(block);
            debouncedUpdateLivePreview(block);
        }

        refreshQuestionBlockNumbers();
        updateSidebarNavigator();
        updateBuilderGridState();

        return true;
    } catch (e) {
        console.error("Failed to restore builder draft:", e);
        return false;
    }
}
