import {
    BULK_PREVIEW_URL,
    ZIP_BULK_PREVIEW_URL,
    ZIP_BULK_URL,
    BULK_STORE_URL,
    BASE_URL,
    SKILL_TAXONOMY,
    SKILL_DOMAINS,
    skillSubdomainsFor,
    formatCapacityWarnings,
    dashboardJsonFetch,
} from '../core/config.js';
import { showAlert, showCustomConfirm } from '../utils/custom-alert.js';
import { getTomSelectValue, captureTomSelectPreservation } from '../utils/tomselect.js';
import { humanizeUnderscores, escapeHtml } from '../utils/text.js';
import { icon } from '../../../shared/icons.js';

export function setBulkQuestionsJson(obj) {
    const ta = document.getElementById('bulkQuestionsJson');
    if (ta) {
        ta.value = JSON.stringify(obj, null, 2);
    }
}

export function downloadJsonFile(filename, obj) {
    const blob = new Blob([JSON.stringify(obj, null, 2)], { type: 'application/json;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.rel = 'noopener';
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
}

export function detectImportFileKind(file) {
    if (!file) return null;
    const name = String(file.name || '').trim().toLowerCase();
    const type = String(file.type || '').trim().toLowerCase();
    if (name.endsWith('.zip') || ['application/zip', 'application/x-zip-compressed', 'multipart/x-zip'].includes(type)) {
        return 'zip';
    }
    if (name.endsWith('.json') || ['application/json', 'text/json'].includes(type)) {
        return 'json';
    }
    return 'unsupported';
}

function getSelectedImportScope() {
    return document.getElementById('bulkImportScopeTest')?.checked ? 'test' : 'module';
}

function getSelectedImportMode() {
    const mode = document.getElementById('bulkImportMode')?.value || 'upsert';
    return ['insert', 'upsert', 'replace'].includes(mode) ? mode : 'upsert';
}

function defaultModuleSectionType() {
    const moduleSelect = document.getElementById('bulkQuestionModule');
    if (moduleSelect?.selectedOptions?.[0]) {
        return moduleSelect.selectedOptions[0].getAttribute('data-section-type') || 'reading_writing';
    }
    return 'reading_writing';
}

function collectImportTargetConfig() {
    const scope = getSelectedImportScope();
    const mode = getSelectedImportMode();
    const startPosition = Number(document.getElementById('bulkStartPosition')?.value || 1);

    if (scope === 'test') {
        const testVal = getTomSelectValue('bulkQuestionTest');
        if (!testVal) {
            return { ok: false, message: 'Please select a Target Draft Test or "+ Create new draft test" in STEP 1.' };
        }
        if (testVal === '__new__') {
            const title = (document.getElementById('bulkNewTestTitle')?.value || '').trim();
            const testType = document.getElementById('bulkNewTestType')?.value || 'full_length';
            if (!title) {
                return { ok: false, message: 'Enter a title for the new draft test.' };
            }
            return {
                ok: true,
                scope: 'test',
                mode,
                start_position: startPosition,
                create_new_test: true,
                new_test_title: title,
                new_test_type: testType,
            };
        }
        return {
            ok: true,
            scope: 'test',
            mode,
            start_position: startPosition,
            test_id: testVal,
            create_new_test: false,
        };
    }

    const moduleId = getTomSelectValue('bulkQuestionModule');
    if (!moduleId) {
        return { ok: false, message: 'Please select a Target Module in STEP 1.' };
    }

    return {
        ok: true,
        scope: 'module',
        mode,
        start_position: startPosition,
        module_id: moduleId,
    };
}

export function validateItemLocal(item, sectionType) {
    const blockers = {};
    const warnings = {};
    const effSection = item.section_type || sectionType || 'reading_writing';

    if (!item.stem || String(item.stem).trim() === '') {
        blockers.stem = 'Question stem is required.';
    }

    const qType = item.question_type || '';
    if (qType !== 'multiple_choice' && qType !== 'student_produced_response') {
        blockers.question_type = 'Question type must be multiple_choice or student_produced_response.';
    }

    if (effSection === 'reading_writing') {
        if (qType === 'student_produced_response') {
            blockers.question_type = 'Reading & Writing section only allows multiple choice questions.';
        }
        const passageContent = item.passage_content
            || (item.passage ? (typeof item.passage === 'string' ? item.passage : item.passage.content) : '')
            || '';
        if (String(passageContent).trim() === '' && !item.passage_id) {
            blockers.passage_content = 'Passage content is required for Reading & Writing questions.';
        }
    }

    if (qType === 'multiple_choice') {
        const correctChoice = String(item.correct_choice || '').trim().toUpperCase();
        if (!['A', 'B', 'C', 'D'].includes(correctChoice)) {
            blockers.correct_choice = 'Correct choice is required and must be A, B, C, or D.';
        }
        if (!item.choices || item.choices.length < 4 || item.choices.some(c => !c.content || String(c.content).trim() === '')) {
            blockers.choices = 'Multiple choice questions require choices A, B, C, and D with text.';
        }
    } else if (qType === 'student_produced_response') {
        const sprAnswers = item.spr_correct_answers;
        if (!sprAnswers || sprAnswers.length === 0 || sprAnswers.every(ans => !ans || String(ans).trim() === '')) {
            blockers.spr_correct_answers = 'At least one accepted correct answer is required for SPR.';
        }
    }

    const difficulty = String(item.difficulty || '').trim().toLowerCase();
    if (!['easy', 'medium', 'hard'].includes(difficulty)) {
        warnings.difficulty = "Difficulty is missing or invalid. Will default to 'medium'.";
    }

    const domain = String(item.skill_domain || '').trim();
    const taxonomyLoaded = SKILL_TAXONOMY && Object.keys(SKILL_TAXONOMY).length > 0;
    if (!domain) {
        warnings.skill_domain = 'Domain is missing. Will default based on section type.';
    } else if (taxonomyLoaded) {
        const allowedDomains = (SKILL_DOMAINS[effSection] || []).map(d => d.value);
        if (allowedDomains.length > 0 && !allowedDomains.includes(domain)) {
            blockers.skill_domain = `Unknown domain "${domain}" for ${effSection}.`;
        } else if (item.skill_subdomain) {
            const subs = skillSubdomainsFor(domain).map(s => s.value);
            if (subs.length > 0 && !subs.includes(String(item.skill_subdomain).trim())) {
                blockers.skill_subdomain = `Subdomain "${item.skill_subdomain}" does not belong to domain "${domain}".`;
            }
        }
    }

    if (Array.isArray(item.original_errors) && item.original_errors.length > 0 && !item._editedAfterServer) {
        blockers.server = item.original_errors.join(' ');
    }

    return { blockers, warnings };
}

export function flatToStructured(flat) {
    const item = flat._canonicalItem ? JSON.parse(JSON.stringify(flat._canonicalItem)) : {};
    item.question_type = flat.question_type || item.question_type || 'multiple_choice';
    item.difficulty = flat.difficulty || item.difficulty || 'medium';
    item.skill_domain = flat.skill_domain !== undefined ? flat.skill_domain : (item.skill_domain || '');
    if (flat.skill_subdomain !== undefined) item.skill_subdomain = flat.skill_subdomain || null;
    if (flat.external_id !== undefined) item.external_id = flat.external_id || null;
    if (flat.is_pretest !== undefined) item.is_pretest = Boolean(flat.is_pretest);
    if (flat.expected_time !== undefined) {
        item.expected_time = flat.expected_time === '' || flat.expected_time === null ? null : Number(flat.expected_time);
    }
    if (flat.irt_b !== undefined) {
        item.irt_b = flat.irt_b === '' || flat.irt_b === null ? null : Number(flat.irt_b);
    }
    if (flat.section_type) item.section_type = flat.section_type;
    if (flat.module_number !== undefined && flat.module_number !== '') item.module_number = Number(flat.module_number);
    if (flat.difficulty_level) item.difficulty_level = flat.difficulty_level;
    if (flat.question_id !== undefined && flat.question_id !== '') item.question_id = Number(flat.question_id);
    if (flat.question_number !== undefined && flat.question_number !== '') item.question_number = Number(flat.question_number);
    if (flat.import_action) item.import_action = flat.import_action;
    if (flat.matched_question_id !== undefined) item.matched_question_id = flat.matched_question_id;
    if (Array.isArray(flat.original_errors)) item.original_errors = flat.original_errors;
    if (flat._editedAfterServer) item._editedAfterServer = true;

    item.stem = flat.stem !== undefined ? flat.stem : (item.stem || '');
    item.explanation = flat.explanation !== undefined ? flat.explanation : (item.explanation || '');

    if (flat.passage_content !== undefined) {
        if (flat.passage_content && String(flat.passage_content).trim() !== '') {
            item.passage = typeof item.passage === 'object' && item.passage !== null
                ? { ...item.passage, content: flat.passage_content }
                : { content: flat.passage_content, source_title: flat.passage_source_title || '' };
            item.passage_content = flat.passage_content;
        } else {
            delete item.passage;
            item.passage_content = '';
        }
    }

    if (item.question_type === 'multiple_choice') {
        const choiceMap = {};
        if (Array.isArray(item.choices)) {
            item.choices.forEach(c => {
                if (c && c.label) choiceMap[c.label.toUpperCase()] = c;
            });
        }
        item.choices = ['A', 'B', 'C', 'D'].map((label, idx) => {
            const existing = choiceMap[label] || {};
            const key = `choice_${label.toLowerCase()}`;
            const content = flat[key] !== undefined ? flat[key] : (existing.content || '');
            return {
                ...existing,
                label,
                content,
                is_correct: flat.correct_choice === label,
                order: idx + 1,
            };
        });
        item.correct_choice = flat.correct_choice;
    } else {
        let spr = flat.spr_correct_answers !== undefined ? flat.spr_correct_answers : (item.spr_correct_answers || '');
        if (Array.isArray(spr)) {
            item.spr_correct_answers = spr.map(a => String(a).trim()).filter(a => a !== '');
        } else {
            item.spr_correct_answers = String(spr).split(/[,;|]/).map(a => a.trim()).filter(a => a !== '');
        }
    }

    return item;
}

export function structuredToFlat(item, index) {
    const serverErrors = Array.isArray(item.original_errors)
        ? item.original_errors
        : (Array.isArray(item.errors) ? item.errors : []);

    const flat = {
        _canonicalItem: JSON.parse(JSON.stringify(item)),
        row_index: index + 1,
        question_id: item.question_id ?? '',
        question_number: item.question_number ?? item.position ?? '',
        matched_question_id: item.matched_question_id ?? null,
        import_action: item.import_action || 'create',
        section_type: item.section_type || '',
        module_number: item.module_number ?? 1,
        difficulty_level: item.difficulty_level || 'standard',
        question_type: item.question_type || 'multiple_choice',
        difficulty: item.difficulty || 'medium',
        skill_domain: item.skill_domain || '',
        skill_subdomain: item.skill_subdomain || '',
        is_pretest: Boolean(item.is_pretest),
        expected_time: item.expected_time ?? '',
        external_id: item.external_id || '',
        irt_b: item.irt_b ?? '',
        stem: item.stem || '',
        passage_content: item.passage_content || (item.passage ? (typeof item.passage === 'string' ? item.passage : item.passage.content) : '') || '',
        explanation: item.explanation || '',
        choice_a: '',
        choice_b: '',
        choice_c: '',
        choice_d: '',
        correct_choice: item.correct_choice || '',
        spr_correct_answers: '',
        original_errors: serverErrors,
        _editedAfterServer: false,
    };

    if (item.choices && Array.isArray(item.choices)) {
        item.choices.forEach(c => {
            const label = String(c.label || '').toUpperCase();
            if (label === 'A') flat.choice_a = c.content || '';
            if (label === 'B') flat.choice_b = c.content || '';
            if (label === 'C') flat.choice_c = c.content || '';
            if (label === 'D') flat.choice_d = c.content || '';
            if (c.is_correct) flat.correct_choice = label;
        });
    }

    if (item.spr_correct_answers) {
        if (Array.isArray(item.spr_correct_answers)) {
            flat.spr_correct_answers = item.spr_correct_answers.join('|');
        } else {
            flat.spr_correct_answers = item.spr_correct_answers;
        }
    }

    return flat;
}

let validationGridTable = null;
let editorDirtyAfterFileLoad = false;
let currentPreviewMeta = {
    target_scope: 'test',
    module_id: null,
    test_id: null,
    create_new_test: false,
    new_test_title: null,
    new_test_type: null,
    mode: 'upsert',
    start_position: 1,
    preview_token: null,
    summary: null,
};

export function createCellFormatter(fieldName) {
    return function (cell) {
        const rowData = cell.getRow().getData();
        const value = cell.getValue() ?? '';
        const sectionType = rowData.section_type || defaultModuleSectionType();

        const struct = flatToStructured(rowData);
        const { blockers, warnings } = validateItemLocal(struct, sectionType);

        const cellEl = cell.getElement();
        cellEl.style.position = 'relative';
        cellEl.removeAttribute('title');

        let errorMsg = null;
        let isBlocker = false;

        if (fieldName === 'stem' && blockers.stem) {
            errorMsg = blockers.stem;
            isBlocker = true;
        } else if (fieldName === 'question_type' && blockers.question_type) {
            errorMsg = blockers.question_type;
            isBlocker = true;
        } else if (fieldName === 'passage_content' && blockers.passage_content) {
            errorMsg = blockers.passage_content;
            isBlocker = true;
        } else if (fieldName === 'correct_choice' && blockers.correct_choice && rowData.question_type === 'multiple_choice') {
            errorMsg = blockers.correct_choice;
            isBlocker = true;
        } else if (fieldName === 'spr_correct_answers' && blockers.spr_correct_answers && rowData.question_type === 'student_produced_response') {
            errorMsg = blockers.spr_correct_answers;
            isBlocker = true;
        } else if (['choice_a', 'choice_b', 'choice_c', 'choice_d'].includes(fieldName) && blockers.choices && rowData.question_type === 'multiple_choice') {
            errorMsg = blockers.choices;
            isBlocker = true;
        } else if (fieldName === 'skill_domain' && blockers.skill_domain) {
            errorMsg = blockers.skill_domain;
            isBlocker = true;
        } else if (fieldName === 'skill_subdomain' && blockers.skill_subdomain) {
            errorMsg = blockers.skill_subdomain;
            isBlocker = true;
        } else if (fieldName === 'difficulty' && warnings.difficulty) {
            errorMsg = warnings.difficulty;
        } else if (fieldName === 'skill_domain' && warnings.skill_domain) {
            errorMsg = warnings.skill_domain;
        }

        if (errorMsg) {
            cellEl.style.backgroundColor = isBlocker ? '#f8d7da' : '#fff3cd';
            cellEl.style.color = isBlocker ? '#842029' : '#664d03';
            cellEl.style.fontWeight = 'bold';
            cellEl.setAttribute('title', errorMsg);
        } else {
            cellEl.style.backgroundColor = '';
            cellEl.style.color = '';
            cellEl.style.fontWeight = '';
        }

        return escapeHtml(String(value));
    };
}

function buildDomainOptionsMap(sectionType) {
    return Object.fromEntries((SKILL_DOMAINS[sectionType] || []).map(d => [d.value, d.label]));
}

function buildSubdomainOptionsMap(domain) {
    return { '': '—', ...Object.fromEntries(skillSubdomainsFor(domain).map(s => [s.value, s.label])) };
}

async function renderGridItemsModal(flatRows) {
    if (!flatRows.length) return;
    const renderUrl = `${BASE_URL}/questions/render-preview`;

    try {
        const renderedItems = await Promise.all(flatRows.slice(0, 10).map(async flat => {
            const struct = flatToStructured(flat);
            const fields = {
                stem: struct.stem || '',
                passage: struct.passage?.content || struct.passage_content || '',
                explanation: struct.explanation || '',
            };
            if (Array.isArray(struct.choices)) {
                struct.choices.forEach(c => {
                    fields[`choice_${String(c.label || '').toLowerCase()}`] = c.content || '';
                });
            }

            const { response: res, json } = await dashboardJsonFetch(renderUrl, 'POST', { fields }, { raw: true });
            if (res.ok) {
                const rf = json.data?.fields || {};
                struct.stem_html = rf.stem || '';
                struct.passage_html = rf.passage || '';
                struct.explanation_html = rf.explanation || '';
                if (Array.isArray(struct.choices)) {
                    struct.choices = struct.choices.map(c => ({
                        ...c,
                        content_html: rf[`choice_${String(c.label || '').toLowerCase()}`] || '',
                    }));
                }
            }
            return struct;
        }));

        renderPreview(renderedItems);
    } catch (err) {
        showAlert('danger', 'Failed rendering preview: ' + err.message);
    }
}

export function openValidationGrid(items, meta = {}) {
    const container = document.getElementById('validation-grid-container');
    if (!container) return;

    currentPreviewMeta = {
        target_scope: meta.target_scope || getSelectedImportScope(),
        module_id: meta.module_id ?? (getSelectedImportScope() === 'module' ? getTomSelectValue('bulkQuestionModule') : null),
        test_id: meta.test_id ?? null,
        create_new_test: Boolean(meta.create_new_test),
        new_test_title: meta.new_test_title ?? null,
        new_test_type: meta.new_test_type ?? null,
        mode: meta.mode || getSelectedImportMode(),
        start_position: Number(meta.start_position || document.getElementById('bulkStartPosition')?.value || 1),
        preview_token: meta.preview_token ?? null,
        summary: meta.summary ?? null,
    };

    container.classList.remove('hidden');
    container.scrollIntoView({ behavior: 'smooth' });

    const flatItems = (items || []).map((item, idx) => structuredToFlat(item, idx));

    if (validationGridTable) {
        validationGridTable.destroy();
    }

    const isTestScope = currentPreviewMeta.target_scope === 'test';
    const columns = [
        { title: '#', field: 'row_index', width: 48, headerSort: false, frozen: true },
        {
            title: 'Action',
            field: 'import_action',
            width: 118,
            headerSort: false,
            frozen: true,
            formatter: cell => {
                const d = cell.getRow().getData();
                if (d.import_action === 'update' && d.matched_question_id) {
                    return `<span class="inline-flex items-center px-2 py-0.5 rounded bg-sky-100 text-sky-800 text-sm font-bold">~ Update #${escapeHtml(d.matched_question_id)}</span>`;
                }
                return '<span class="inline-flex items-center px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 text-sm font-bold">+ Create</span>';
            },
        },
        {
            title: 'Issues',
            field: 'original_errors',
            width: 170,
            headerSort: false,
            formatter: cell => {
                const d = cell.getRow().getData();
                const errs = Array.isArray(d.original_errors) ? d.original_errors : [];
                if (errs.length === 0) return '<span class="text-sm text-emerald-700 font-semibold">OK</span>';
                const el = cell.getElement();
                el.setAttribute('title', errs.join('\n'));
                if (d._editedAfterServer) {
                    return `<span class="inline-flex items-center px-2 py-0.5 rounded bg-amber-100 text-amber-800 text-sm font-bold">Edited (re-validate)</span>`;
                }
                return `<span class="inline-flex items-center px-2 py-0.5 rounded bg-rose-100 text-rose-800 text-sm font-bold">${errs.length} issue(s)</span>`;
            },
        },
        {
            title: 'Preview',
            width: 82,
            headerSort: false,
            hozAlign: 'center',
            formatter: () => '<button type="button" class="px-2 py-1 text-sm font-bold rounded bg-slate-100 hover:bg-slate-200 text-slate-700 cursor-pointer">View</button>',
            cellClick: (_e, cell) => renderGridItemsModal([cell.getRow().getData()]),
        },
    ];

    if (isTestScope) {
        columns.push(
            {
                title: 'Section',
                field: 'section_type',
                width: 120,
                editor: 'list',
                editorParams: { values: { reading_writing: 'Reading & Writing', math: 'Math' } },
                headerSort: false,
            },
            { title: 'Mod #', field: 'module_number', width: 70, editor: 'number', headerSort: false },
            {
                title: 'Mod Tier',
                field: 'difficulty_level',
                width: 95,
                editor: 'list',
                editorParams: { values: { standard: 'Standard', easy: 'Easy', hard: 'Hard' } },
                headerSort: false,
            }
        );
    }

    columns.push(
        {
            title: 'Type',
            field: 'question_type',
            width: 130,
            editor: 'list',
            editorParams: { values: ['multiple_choice', 'student_produced_response'] },
            formatter: createCellFormatter('question_type'),
            headerSort: false,
        },
        { title: 'Stem', field: 'stem', editor: 'textarea', formatter: createCellFormatter('stem'), headerSort: false, width: 210 },
        { title: 'Passage', field: 'passage_content', editor: 'textarea', formatter: createCellFormatter('passage_content'), headerSort: false, width: 180 },
        { title: 'Choice A', field: 'choice_a', editor: 'input', formatter: createCellFormatter('choice_a'), headerSort: false, width: 110 },
        { title: 'Choice B', field: 'choice_b', editor: 'input', formatter: createCellFormatter('choice_b'), headerSort: false, width: 110 },
        { title: 'Choice C', field: 'choice_c', editor: 'input', formatter: createCellFormatter('choice_c'), headerSort: false, width: 110 },
        { title: 'Choice D', field: 'choice_d', editor: 'input', formatter: createCellFormatter('choice_d'), headerSort: false, width: 110 },
        {
            title: 'Correct',
            field: 'correct_choice',
            editor: 'list',
            editorParams: { values: ['A', 'B', 'C', 'D', ''] },
            formatter: createCellFormatter('correct_choice'),
            width: 85,
            headerSort: false,
        },
        { title: 'SPR Answers', field: 'spr_correct_answers', editor: 'input', formatter: createCellFormatter('spr_correct_answers'), width: 120, headerSort: false },
        {
            title: 'Difficulty',
            field: 'difficulty',
            width: 95,
            editor: 'list',
            editorParams: { values: ['easy', 'medium', 'hard'] },
            formatter: createCellFormatter('difficulty'),
            headerSort: false,
        },
        {
            title: 'Domain',
            field: 'skill_domain',
            editor: 'list',
            editorParams: cell => {
                const d = cell.getRow().getData();
                return { values: buildDomainOptionsMap(d.section_type || defaultModuleSectionType()) };
            },
            formatter: createCellFormatter('skill_domain'),
            headerSort: false,
            width: 155,
        },
        {
            title: 'Subdomain',
            field: 'skill_subdomain',
            editor: 'list',
            editorParams: cell => {
                const d = cell.getRow().getData();
                return { values: buildSubdomainOptionsMap(d.skill_domain || '') };
            },
            formatter: createCellFormatter('skill_subdomain'),
            headerSort: false,
            width: 165,
        },
        { title: 'Pretest', field: 'is_pretest', width: 78, editor: 'tickCross', formatter: 'tickCross', hozAlign: 'center', headerSort: false },
        { title: 'Time (s)', field: 'expected_time', width: 82, editor: 'number', headerSort: false },
        { title: 'IRT b', field: 'irt_b', width: 78, editor: 'number', headerSort: false },
        { title: 'Ext ID', field: 'external_id', width: 105, editor: 'input', headerSort: false },
        { title: 'Explanation', field: 'explanation', editor: 'textarea', headerSort: false, width: 160 }
    );

    validationGridTable = new Tabulator('#validation-grid', {
        data: flatItems,
        layout: 'fitDataFill',
        reactiveData: true,
        columns,
    });

    validationGridTable.on('cellEdited', cell => {
        const row = cell.getRow();
        const rowData = row.getData();
        if (cell.getField() === 'skill_domain') {
            const subs = skillSubdomainsFor(rowData.skill_domain || '').map(s => s.value);
            if (rowData.skill_subdomain && !subs.includes(rowData.skill_subdomain)) {
                row.update({ skill_subdomain: '' });
            }
        }
        row.update({ _editedAfterServer: true });
        row.reformat();
        updateGridStatusCounts();
    });

    updateGridStatusCounts();
}

export function updateGridStatusCounts() {
    if (!validationGridTable) return;
    const rows = validationGridTable.getData();
    const defaultSec = defaultModuleSectionType();

    let blockerCount = 0;
    let warningCount = 0;
    let createCount = 0;
    let updateCount = 0;

    rows.forEach(rowData => {
        if (rowData.import_action === 'update') updateCount++;
        else createCount++;

        const struct = flatToStructured(rowData);
        const { blockers, warnings } = validateItemLocal(struct, rowData.section_type || defaultSec);
        blockerCount += Object.keys(blockers).length;
        warningCount += Object.keys(warnings).length;
    });

    const removeCount = currentPreviewMeta.summary?.remove_count ?? 0;
    const actionBadge = document.getElementById('gridActionSummary');
    if (actionBadge) {
        actionBadge.textContent = `+${createCount} Create · ~${updateCount} Update · -${removeCount} Remove`;
    }

    const blockerBadge = document.getElementById('gridBlockerCount');
    const warningBadge = document.getElementById('gridWarningCount');
    const statusAlert = document.getElementById('gridStatusAlert');
    const statusTitle = document.getElementById('gridStatusTitle');
    const statusMsg = document.getElementById('gridStatusMsg');
    const importApprovedBtn = document.getElementById('gridImportApprovedBtn');

    if (blockerBadge) blockerBadge.textContent = `${blockerCount} Blocker(s)`;
    if (warningBadge) warningBadge.textContent = `${warningCount} Warning(s)`;

    const capBanner = document.getElementById('gridCapacityWarningBanner');
    const capWarnings = Array.isArray(currentPreviewMeta.summary?.capacity_warnings)
        ? currentPreviewMeta.summary.capacity_warnings
        : [];
    if (capBanner) {
        if (capWarnings.length > 0) {
            const itemsHtml = capWarnings.map(w => {
                const cur = Number(w.current_count ?? 0);
                const proj = Number(w.projected_count ?? 0);
                const limit = Number(w.limit ?? 0);
                const excess = Number(w.excess ?? Math.max(0, proj - limit));
                return `<li><strong>${escapeHtml(w.label || 'Module')}</strong>: ${cur} → ${proj} / ${limit} <span class="font-bold text-amber-800">(+${excess} over)</span></li>`;
            }).join('');
            const tipHtml = currentPreviewMeta.mode === 'insert'
                ? '<div class="mt-1.5 text-amber-800">Tip: Switch Import Mode to <strong>Upsert</strong> or <strong>Replace</strong> if you meant to update existing questions instead of appending.</div>'
                : '';
            capBanner.innerHTML = `<div class="font-extrabold uppercase tracking-wider text-amber-800 mb-1">Module Question Limit Warning</div><ul class="list-disc pl-5 space-y-0.5">${itemsHtml}</ul>${tipHtml}`;
            capBanner.classList.remove('hidden');
        } else {
            capBanner.classList.add('hidden');
            capBanner.innerHTML = '';
        }
    }

    if (blockerCount > 0) {
        statusAlert.className = 'p-4 rounded-xl mb-5 bg-rose-50 border border-rose-200 text-rose-800 flex items-center justify-between gap-4';
        statusTitle.textContent = 'Blocker Errors Found';
        statusMsg.textContent = 'Resolve blockers highlighted in red (or click Re-validate Grid after editing) before those rows can import.';
        importApprovedBtn.textContent = 'Import Approved Rows';
        importApprovedBtn.className = 'inline-flex items-center justify-center gap-1.5 px-6 py-3 bg-amber-700 hover:bg-amber-800 text-white font-extrabold text-sm uppercase tracking-wider rounded-xl cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed';
    } else if (warningCount > 0) {
        statusAlert.className = 'p-4 rounded-xl mb-5 bg-amber-50 border border-amber-200 text-amber-800 flex items-center justify-between gap-4';
        statusTitle.textContent = 'Warnings Present';
        statusMsg.textContent = 'Grid has minor warnings in yellow. You are ready to import all rows.';
        importApprovedBtn.textContent = 'Import All Rows';
        importApprovedBtn.className = 'inline-flex items-center justify-center gap-1.5 px-6 py-3 bg-emerald-700 hover:bg-emerald-800 text-white font-extrabold text-sm uppercase tracking-wider rounded-xl cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed';
    } else {
        statusAlert.className = 'p-4 rounded-xl mb-5 bg-emerald-50 border border-emerald-200 text-emerald-800 flex items-center justify-between gap-4';
        statusTitle.textContent = 'Validation Passed Successfully';
        statusMsg.textContent = `All rows validated (+${createCount} create, ~${updateCount} update, -${removeCount} remove).`;
        importApprovedBtn.textContent = 'Import All Rows';
        importApprovedBtn.className = 'inline-flex items-center justify-center gap-1.5 px-6 py-3 bg-emerald-700 hover:bg-emerald-800 text-white font-extrabold text-sm uppercase tracking-wider rounded-xl cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed';
    }
}

export function renderPreview(items) {
    const container = document.getElementById('previewContent');
    if (!container) return;

    if (!items || !items.length) {
        container.innerHTML = '<div class="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-sm font-semibold">No items found to preview.</div>';
        return;
    }

    let html = '';
    items.forEach((item, index) => {
        const stemProcessed = item.stem_html || '';
        let passageHtml = '';
        if (item.passage) {
            const content = item.passage_html || '';
            const title = (typeof item.passage === 'object' && item.passage?.source_title) || '';
            if (content.trim()) {
                passageHtml = `
                    <div class="p-3.5 mb-3 bg-slate-50 border border-slate-200 rounded-xl">
                        <h6 class="text-brand text-sm font-bold mb-1.5 flex items-center gap-1">${icon('justify-left', 'w-4 h-4')} Passage</h6>
                        <div class="passage-content question-content text-slate-700 text-sm leading-relaxed max-h-44 overflow-y-auto">
                            ${content}
                        </div>
                        ${title ? `<div class="mt-2 text-slate-500 text-sm">Source: ${escapeHtml(title)}</div>` : ''}
                    </div>
                `;
            }
        }

        const actionBadge = item.import_action === 'update' && item.matched_question_id
            ? `<span class="inline-flex items-center px-2 py-0.5 rounded bg-sky-50 text-sky-700 border border-sky-200 font-bold text-sm">~ Update #${escapeHtml(item.matched_question_id)}</span>`
            : '<span class="inline-flex items-center px-2 py-0.5 rounded bg-emerald-50 text-emerald-700 border border-emerald-200 font-bold text-sm">+ Create</span>';

        const sectionBadge = item.section_type
            ? `<span class="inline-flex items-center px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200 font-semibold text-sm">${item.section_type === 'reading_writing' ? 'Reading & Writing' : 'Math'}</span>`
            : '';

        let choicesHtml = '';
        if (item.choices && item.choices.length) {
            choicesHtml = `
                <h6 class="text-sm font-bold text-slate-500 uppercase tracking-wider mb-2">Choices</h6>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-2.5 mb-3">
                    ${item.choices.map(c => {
                        const content = c.content_html || '';
                        return `
                            <div class="p-3 border rounded-xl ${c.is_correct ? 'bg-emerald-50 border-emerald-300' : 'bg-white border-slate-200'}">
                                <div class="flex items-center gap-2">
                                    <strong class="flex items-center justify-center w-6 h-6 rounded-full bg-slate-100 border border-slate-200 text-sm text-slate-700">${escapeHtml(c.label)}</strong>
                                    <div class="grow question-content choice-content text-sm text-slate-800">${content}</div>
                                    ${c.is_correct ? icon('check-circle-fill', 'w-4 h-4 text-emerald-600 shrink-0') : ''}
                                </div>
                            </div>
                        `;
                    }).join('')}
                </div>
            `;
        }

        let sprHtml = '';
        if (item.spr_correct_answers && item.spr_correct_answers.length) {
            sprHtml = `
                <div class="mb-3">
                    <h6 class="text-sm font-bold text-slate-500 uppercase tracking-wider mb-2">Accepted Answers (SPR)</h6>
                    <div class="p-3 bg-emerald-50 border border-emerald-200 rounded-xl flex flex-wrap gap-2">
                        ${item.spr_correct_answers.map(ans => `<span class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-sm font-bold bg-white text-emerald-700 border border-emerald-200">${escapeHtml(ans)}</span>`).join('')}
                    </div>
                    ${item.spr_hint ? `<div class="mt-1.5 text-sm text-slate-500 italic">Hint: ${escapeHtml(item.spr_hint)}</div>` : ''}
                </div>
            `;
        }

        let expHtml = '';
        if (item.explanation_html || item.explanation) {
            expHtml = `
                <div class="mt-3 p-3 bg-slate-50 border border-slate-200 rounded-xl text-sm">
                    <h6 class="font-bold text-slate-700 mb-1 flex items-center gap-1">${icon('info-circle', 'w-4 h-4 text-brand')} Explanation</h6>
                    <div class="question-content text-slate-700 leading-relaxed">${item.explanation_html || escapeHtml(item.explanation)}</div>
                </div>
            `;
        }

        html += `
            <div class="bg-white border border-slate-200 rounded-xl p-5 mb-4 shadow-xs">
                <div class="flex justify-between items-center flex-wrap gap-2 border-b border-slate-100 pb-3 mb-3">
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded bg-[var(--color-brand-soft)] text-brand border border-brand/20 font-extrabold text-sm">Item ${index + 1}</span>
                        ${actionBadge}
                        ${sectionBadge}
                        ${item.skill_domain ? `<span class="inline-flex items-center px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-semibold text-sm uppercase">${escapeHtml(humanizeUnderscores(item.skill_domain))}</span>` : ''}
                        ${item.skill_subdomain ? `<span class="inline-flex items-center px-2 py-0.5 rounded bg-slate-50 text-slate-600 border border-slate-200 font-medium text-sm">${escapeHtml(humanizeUnderscores(item.skill_subdomain))}</span>` : ''}
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="inline-flex items-center px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-bold text-sm uppercase">${escapeHtml(humanizeUnderscores(item.difficulty || ''))}</span>
                        ${item.is_pretest ? '<span class="inline-flex items-center px-2 py-0.5 rounded bg-rose-50 text-rose-700 border border-rose-200 font-bold text-sm uppercase">Pretest</span>' : ''}
                        ${item.external_id ? `<small class="text-slate-500 text-sm">ID: ${escapeHtml(item.external_id)}</small>` : ''}
                    </div>
                </div>
                <div class="space-y-3">
                    ${passageHtml}
                    <div>
                        <h6 class="text-sm font-bold text-slate-500 uppercase tracking-wider mb-1.5">Question Stem</h6>
                        <div class="p-3.5 bg-slate-50 border border-slate-200 rounded-xl question-content text-slate-900 text-sm leading-relaxed">${stemProcessed}</div>
                    </div>
                    ${choicesHtml}
                    ${sprHtml}
                    ${expHtml}
                </div>
            </div>
        `;
    });

    container.innerHTML = html;
    window.dispatchEvent(new CustomEvent('open-modal', { detail: 'importPreviewModal' }));

    if (window.smartRenderMath) {
        window.smartRenderMath(container);
    }
}

export async function parseImportResponse(response) {
    const rawText = await response.text();
    try {
        return JSON.parse(rawText);
    } catch {
        const stripped = rawText
            .replace(/<(style|script)\b[^>]*>[\s\S]*?<\/\1>/gi, ' ')
            .replace(/<[^>]+>/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
        const detail = stripped ? stripped.slice(0, 400) : (response.statusText || 'Non-JSON response returned by server.');
        throw new Error(`Server error (HTTP ${response.status}): ${detail}`);
    }
}

export function importFailureMessage(result, fallback) {
    const lines = result?.errors && typeof result.errors === 'object'
        ? Object.values(result.errors).flat().filter(Boolean)
        : [];

    if (!lines.length) return result?.message || fallback;

    const shown = lines.slice(0, 8);
    if (lines.length > shown.length) {
        shown.push(`…and ${lines.length - shown.length} more.`);
    }

    return shown.join('\n');
}

function appendTargetToFormData(fd, target) {
    Object.entries(attachTargetToPayload({}, target)).forEach(([k, v]) => {
        if (v !== undefined && v !== null) {
            fd.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : String(v));
        }
    });
}

export function attachTargetToPayload(payload, target) {
    const merged = { ...payload, mode: target.mode, start_position: target.start_position || 1 };
    if (target.check_capacity) merged.check_capacity = true;
    if (target.confirm_over_limit) merged.confirm_over_limit = true;
    if (target.scope === 'test') {
        delete merged.module_id;
        if (target.create_new_test) {
            delete merged.test_id;
            merged.create_new_test = true;
            merged.new_test_title = target.new_test_title;
            merged.new_test_type = target.new_test_type || 'full_length';
        } else {
            delete merged.create_new_test;
            delete merged.new_test_title;
            delete merged.new_test_type;
            merged.test_id = target.test_id;
        }
    } else {
        delete merged.test_id;
        delete merged.create_new_test;
        delete merged.new_test_title;
        delete merged.new_test_type;
        merged.module_id = target.module_id;
    }
    return merged;
}

const SPINNER_SVG = '<svg class="w-4 h-4 animate-spin shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>';

async function withButtonSpinner(btn, busyLabel, task, { disableAlso = [], onFinish = null } = {}) {
    if (!btn || btn.dataset.busy === '1') return;
    const originalHtml = btn.innerHTML;
    const prevDisabled = btn.disabled;
    const siblings = disableAlso.filter(Boolean).map(el => ({ el, disabled: el.disabled }));

    btn.dataset.busy = '1';
    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');
    btn.innerHTML = `${SPINNER_SVG}<span>${escapeHtml(busyLabel)}</span>`;
    siblings.forEach(s => { s.el.disabled = true; });

    try {
        return await task();
    } finally {
        delete btn.dataset.busy;
        btn.disabled = prevDisabled;
        btn.removeAttribute('aria-busy');
        btn.innerHTML = originalHtml;
        siblings.forEach(s => { s.el.disabled = s.disabled; });
        if (typeof onFinish === 'function') onFinish();
    }
}

function resolveImportSource() {
    const fileInput = document.getElementById('bulkImportFile');
    const file = fileInput?.files?.[0] || null;
    const kind = detectImportFileKind(file);
    if (kind === 'zip') {
        return { kind: 'zip', file };
    }
    if (kind === 'json' && !editorDirtyAfterFileLoad) {
        return { kind: 'json_file', file };
    }
    const text = document.getElementById('bulkQuestionsJson')?.value.trim() || '';
    if (text) {
        return { kind: 'json_editor', text };
    }
    return { kind: 'empty' };
}

function buildImportRequest(source, target) {
    if (source.kind === 'zip' || source.kind === 'json_file') {
        const fd = new FormData();
        fd.append(source.kind === 'zip' ? 'zip_file' : 'json_file', source.file);
        appendTargetToFormData(fd, target);
        return { headers: {}, body: fd };
    }
    const parsed = JSON.parse(source.text);
    const base = Array.isArray(parsed) ? { items: parsed } : { ...parsed };
    return {
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(attachTargetToPayload(base, target)),
    };
}

function syncImportSourceUi() {
    const fileInput = document.getElementById('bulkImportFile');
    const file = fileInput?.files?.[0] || null;
    const kind = detectImportFileKind(file);
    const bar = document.getElementById('bulkDetectedFileBar');
    const badge = document.getElementById('bulkDetectedFormatBadge');
    const nameEl = document.getElementById('bulkDetectedFileName');
    const zipHint = document.getElementById('bulkZipHint');
    const isZip = kind === 'zip';

    if (bar && badge && nameEl) {
        if (file && (kind === 'json' || kind === 'zip')) {
            bar.classList.remove('hidden');
            badge.textContent = isZip ? 'ZIP + images' : 'JSON';
            badge.className = isZip
                ? 'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-bold uppercase tracking-wide shrink-0 bg-amber-100 text-amber-800'
                : 'inline-flex items-center rounded-full px-2 py-0.5 text-xs font-bold uppercase tracking-wide shrink-0 bg-[var(--color-brand-soft)] text-brand';
            nameEl.textContent = `${file.name} (${(file.size / 1024).toFixed(1)} KB)`;
        } else {
            bar.classList.add('hidden');
            nameEl.textContent = '';
        }
    }
    zipHint?.classList.toggle('hidden', !isZip);

    const previewBtn = document.getElementById('bulkPreviewBtn');
    const submitBtn = document.getElementById('bulkImportSubmitBtn');
    if (previewBtn && previewBtn.dataset.busy !== '1') {
        const span = previewBtn.querySelector('span');
        if (span) span.textContent = isZip ? 'Preview ZIP' : 'Preview';
    }
    if (submitBtn && submitBtn.dataset.busy !== '1') {
        const span = submitBtn.querySelector('span');
        if (span) span.textContent = isZip ? 'Import ZIP Package' : 'Import Questions';
    }
}

function clearSelectedImportFile() {
    const fileInput = document.getElementById('bulkImportFile');
    if (fileInput) {
        fileInput.value = '';
    }
    editorDirtyAfterFileLoad = false;
    syncImportSourceUi();
}

export async function handlePreview() {
    const target = collectImportTargetConfig();
    if (!target.ok) {
        showAlert('danger', target.message);
        return;
    }

    const source = resolveImportSource();
    if (source.kind === 'empty') {
        showAlert('danger', 'Upload a .json or .zip file, or paste JSON into the editor.');
        return;
    }

    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const url = source.kind === 'zip'
        ? (ZIP_BULK_PREVIEW_URL || `${BASE_URL}/questions/bulk-zip-preview`)
        : BULK_PREVIEW_URL;

    try {
        const req = buildImportRequest(source, target);
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', ...req.headers },
            body: req.body,
        });

        const result = await parseImportResponse(response);
        if (response.ok) {
            openValidationGrid(result.data.items, {
                target_scope: result.data.target_scope || target.scope,
                module_id: result.data.module_id ?? target.module_id ?? null,
                test_id: result.data.test_id ?? target.test_id ?? null,
                create_new_test: target.create_new_test,
                new_test_title: target.new_test_title,
                new_test_type: target.new_test_type,
                mode: result.data.mode || target.mode,
                start_position: target.start_position,
                preview_token: result.data.preview_token ?? null,
                summary: result.data.summary ?? null,
            });
        } else {
            showAlert('danger', importFailureMessage(result, 'Preview failed.'));
        }
    } catch (error) {
        showAlert('danger', 'Error: ' + error.message);
    }
}

export function initPremiumDropzones() {
    document.querySelectorAll('.file-dropzone').forEach(zone => {
        const input = zone.querySelector('input[type="file"]');
        if (!input) return;

        ['dragenter', 'dragover'].forEach(eventName => {
            zone.addEventListener(eventName, e => {
                e.preventDefault();
                zone.classList.add('border-brand', 'bg-brand/5', 'shadow-lg');
            }, false);
        });

        ['dragleave', 'drop'].forEach(eventName => {
            zone.addEventListener(eventName, e => {
                e.preventDefault();
                zone.classList.remove('border-brand', 'bg-brand/5', 'shadow-lg');
            }, false);
        });

        zone.addEventListener('drop', e => {
            const files = e.dataTransfer?.files;
            if (files?.length) {
                input.files = files;
                input.dispatchEvent(new Event('change'));
            }
        });
    });
}

function resetImportInputs() {
    const inp = document.getElementById('bulkImportFile');
    if (inp) inp.value = '';
    const ta = document.getElementById('bulkQuestionsJson');
    if (ta) ta.value = '';
    editorDirtyAfterFileLoad = false;
    syncImportSourceUi();
}

function syncImportControlVisibility() {
    const scope = getSelectedImportScope();
    const mode = getSelectedImportMode();
    const testVal = getTomSelectValue('bulkQuestionTest');

    document.getElementById('bulkQuestionModuleContainer')?.classList.toggle('hidden', scope === 'test');
    document.getElementById('bulkQuestionTestContainer')?.classList.toggle('hidden', scope !== 'test');
    document.getElementById('bulkNewTestFields')?.classList.toggle('hidden', scope !== 'test' || testVal !== '__new__');
    document.getElementById('bulkStartPositionContainer')?.classList.toggle('hidden', mode !== 'insert');

    const hintEl = document.getElementById('bulkModeHint');
    if (hintEl) {
        hintEl.textContent = mode === 'replace'
            ? 'Updates matched items, re-sequences 1..N to match the file, and recycles omitted orphans.'
            : (mode === 'upsert'
                ? 'Matches by question_id -> external_id -> position, patches provided fields, and appends new rows.'
                : 'Adds new questions starting at the chosen question number.');
    }
}

export function initBulkImport() {
    initPremiumDropzones();
    syncImportControlVisibility();
    syncImportSourceUi();

    document.getElementById('bulkImportScopeModule')?.addEventListener('change', syncImportControlVisibility);
    document.getElementById('bulkImportScopeTest')?.addEventListener('change', syncImportControlVisibility);
    document.getElementById('bulkImportMode')?.addEventListener('change', syncImportControlVisibility);
    document.getElementById('bulkQuestionTest')?.addEventListener('change', syncImportControlVisibility);

    document.getElementById('bulkQuestionsJson')?.addEventListener('input', () => {
        editorDirtyAfterFileLoad = true;
    });

    document.getElementById('bulkImportFile')?.addEventListener('change', e => {
        const f = e.target.files?.[0];
        if (!f) {
            syncImportSourceUi();
            return;
        }
        const kind = detectImportFileKind(f);
        if (kind === 'unsupported') {
            e.target.value = '';
            syncImportSourceUi();
            showAlert('danger', 'Unsupported file format. Please upload a .json file or a .zip package with images.');
            return;
        }
        editorDirtyAfterFileLoad = false;
        if (kind === 'json') {
            const ta = document.getElementById('bulkQuestionsJson');
            if (ta) {
                const reader = new FileReader();
                reader.onload = () => {
                    try {
                        ta.value = JSON.stringify(JSON.parse(reader.result), null, 2);
                        editorDirtyAfterFileLoad = false;
                    } catch (err) {
                        showAlert('warning', 'Could not parse file for preview: ' + err.message);
                    }
                };
                reader.onerror = () => showAlert('danger', 'Could not read the selected file.');
                reader.readAsText(f, 'UTF-8');
            }
        }
        syncImportSourceUi();
    });

    document.getElementById('bulkClearFileBtn')?.addEventListener('click', clearSelectedImportFile);

    document.getElementById('bulkLoadExampleRwBtn')?.addEventListener('click', () => {
        clearSelectedImportFile();
        setBulkQuestionsJson(window.TestDashboardExamples?.RW_JSON);
        syncImportSourceUi();
    });
    document.getElementById('bulkLoadExampleMathBtn')?.addEventListener('click', () => {
        clearSelectedImportFile();
        setBulkQuestionsJson(window.TestDashboardExamples?.MATH_JSON);
        syncImportSourceUi();
    });
    document.getElementById('bulkDownloadRwSampleBtn')?.addEventListener('click', () => downloadJsonFile('bulk-sample-reading-writing.json', window.TestDashboardExamples?.RW_JSON));
    document.getElementById('bulkDownloadMathSampleBtn')?.addEventListener('click', () => downloadJsonFile('bulk-sample-math.json', window.TestDashboardExamples?.MATH_JSON));

    const previewBtn = document.getElementById('bulkPreviewBtn');
    const submitBtn = document.getElementById('bulkImportSubmitBtn');

    previewBtn?.addEventListener('click', () => {
        withButtonSpinner(previewBtn, 'Previewing...', () => handlePreview(), {
            disableAlso: [submitBtn],
            onFinish: syncImportSourceUi,
        });
    });

    document.getElementById('bulkClearEditorBtn')?.addEventListener('click', () => {
        const ta = document.getElementById('bulkQuestionsJson');
        if (ta) ta.value = '';
        const f = document.getElementById('bulkImportFile')?.files?.[0];
        if (detectImportFileKind(f) === 'json') {
            clearSelectedImportFile();
        }
    });

    const submitImport = async ({
        url,
        buildRequest,
        fallbackError,
        gridNotice = '',
        openGridOnErrors = true,
        targetOverride = null,
        initialConfirmOverLimit = false,
        onSuccess = null,
    }) => {
        const target = targetOverride || collectImportTargetConfig();
        if (!target.ok) { showAlert('danger', target.message); return; }

        const runAttempt = async (confirmOverLimit) => {
            const req = await buildRequest({
                ...target,
                check_capacity: true,
                confirm_over_limit: confirmOverLimit,
            });
            if (!req) return;

            const csrf = document.querySelector('meta[name="csrf-token"]').content;
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, ...(req.headers || {}) },
                body: req.body,
            });
            const result = await parseImportResponse(response);
            if (response.ok) {
                showAlert('success', result.message || 'Import completed.');
                if (typeof onSuccess === 'function') await onSuccess(result);
                resetImportInputs();
                await window.refreshTestDashboardData?.(captureTomSelectPreservation(null));
                return;
            }
            if (!confirmOverLimit && response.status === 409 && result?.requires_confirmation) {
                const msg = result.message || formatCapacityWarnings(result.capacity_warnings, target.mode);
                if (await showCustomConfirm(msg, 'warning', 'Module Question Limit Warning')) {
                    await runAttempt(true);
                }
                return;
            }
            if (openGridOnErrors && result.data?.items) {
                showAlert('warning', gridNotice);
                openValidationGrid(result.data.items, target);
            } else {
                showAlert('danger', importFailureMessage(result, fallbackError));
            }
        };

        try {
            await runAttempt(initialConfirmOverLimit);
        } catch (error) {
            showAlert('danger', 'Error: ' + error.message);
        }
    };

    submitBtn?.addEventListener('click', () => {
        const source = resolveImportSource();
        if (source.kind === 'empty') {
            showAlert('danger', 'Upload a .json or .zip file, or paste JSON into the editor.');
            return;
        }
        const target = collectImportTargetConfig();
        if (!target.ok) {
            showAlert('danger', target.message);
            return;
        }

        const isZip = source.kind === 'zip';
        withButtonSpinner(submitBtn, isZip ? 'Importing ZIP...' : 'Importing...', () => submitImport({
            url: isZip ? (ZIP_BULK_URL || `${BASE_URL}/questions/bulk-zip`) : BULK_STORE_URL,
            fallbackError: isZip ? 'ZIP import failed.' : 'Bulk import failed.',
            gridNotice: 'Import failed validation. Loaded items into the grid for fixing.',
            openGridOnErrors: !isZip,
            targetOverride: target,
            buildRequest: t => buildImportRequest(source, t),
        }), {
            disableAlso: [previewBtn],
            onFinish: syncImportSourceUi,
        });
    });

    document.getElementById('gridCloseBtn')?.addEventListener('click', () => {
        document.getElementById('validation-grid-container')?.classList.add('hidden');
    });

    document.getElementById('gridCancelBtn')?.addEventListener('click', async () => {
        if (await showCustomConfirm('Discard import items and reset the validation grid?', 'warning', 'Discard Import')) {
            document.getElementById('validation-grid-container')?.classList.add('hidden');
            if (validationGridTable) validationGridTable.destroy();
            validationGridTable = null;
        }
    });

    document.getElementById('gridRenderPreviewBtn')?.addEventListener('click', async () => {
        if (!validationGridTable) return;
        const rows = validationGridTable.getData();
        await renderGridItemsModal(rows);
    });

    document.getElementById('gridRevalidateBtn')?.addEventListener('click', async function () {
        if (!validationGridTable) return;
        const btn = this;
        const items = validationGridTable.getData().map(flatToStructured);
        const payload = attachTargetToPayload({ items, preview_token: currentPreviewMeta.preview_token }, {
            ...currentPreviewMeta,
            scope: currentPreviewMeta.target_scope,
        });

        await withButtonSpinner(btn, 'Re-validating...', async () => {
            try {
                const { response, json: result } = await dashboardJsonFetch(BULK_PREVIEW_URL, 'POST', payload, { raw: true });
                if (response.ok && result.data?.items) {
                    openValidationGrid(result.data.items, {
                        ...currentPreviewMeta,
                        summary: result.data.summary ?? currentPreviewMeta.summary,
                    });
                    showAlert('success', 'Grid re-validated against server SAT rules.');
                    return;
                }
                if (!response.ok) {
                    showAlert('danger', importFailureMessage(result, 'Re-validation failed.'));
                }
            } catch (err) {
                showAlert('danger', err.message || 'Re-validation failed.');
            }
            validationGridTable?.redraw(true);
            updateGridStatusCounts();
        }, { disableAlso: [document.getElementById('gridImportApprovedBtn')] });
    });

    document.getElementById('gridImportApprovedBtn')?.addEventListener('click', async function () {
        if (!validationGridTable) return;
        const btn = this;

        const defaultSec = defaultModuleSectionType();
        const rows = validationGridTable.getData();
        const approvedItems = [];
        const blockedIndices = [];

        rows.forEach(rowData => {
            const struct = flatToStructured(rowData);
            const { blockers } = validateItemLocal(struct, rowData.section_type || defaultSec);
            if (Object.keys(blockers).length === 0) {
                approvedItems.push(struct);
            } else {
                blockedIndices.push(rowData.row_index);
            }
        });

        if (approvedItems.length === 0) {
            showAlert('danger', 'No approved rows found. Fix the blocker errors highlighted in red before importing.');
            return;
        }

        let confirmMsg = `Import ${approvedItems.length} approved question(s) (${currentPreviewMeta.mode} mode)?`;
        if (currentPreviewMeta.mode === 'replace' && (currentPreviewMeta.summary?.remove_count || 0) > 0) {
            confirmMsg = `Apply ${approvedItems.length} item(s) and replace/detach ${currentPreviewMeta.summary.remove_count} omitted module question(s)?`;
        }
        if (blockedIndices.length > 0) {
            const skipNote = `Skip ${blockedIndices.length} blocked row(s) (Q#${blockedIndices.join(', Q#')}).`;
            confirmMsg = (currentPreviewMeta.mode === 'replace' && (currentPreviewMeta.summary?.remove_count || 0) > 0)
                ? `${confirmMsg}\n\n${skipNote}`
                : `Import ${approvedItems.length} approved question(s) and skip ${blockedIndices.length} blocked row(s) (Q#${blockedIndices.join(', Q#')})?`;
        }
        const capWarnings = Array.isArray(currentPreviewMeta.summary?.capacity_warnings)
            ? currentPreviewMeta.summary.capacity_warnings
            : [];
        if (capWarnings.length > 0) {
            confirmMsg = `${confirmMsg}\n\n${formatCapacityWarnings(capWarnings, currentPreviewMeta.mode)}`;
        }

        if (await showCustomConfirm(confirmMsg, capWarnings.length > 0 ? 'warning' : 'info', capWarnings.length > 0 ? 'Module Question Limit Warning' : 'Confirm Import')) {
            await withButtonSpinner(btn, 'Importing...', () => submitImport({
                url: BULK_STORE_URL,
                fallbackError: 'Import submission failed.',
                openGridOnErrors: false,
                targetOverride: { ok: true, ...currentPreviewMeta, scope: currentPreviewMeta.target_scope },
                initialConfirmOverLimit: capWarnings.length > 0,
                buildRequest: target => ({
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(attachTargetToPayload({ items: approvedItems, preview_token: currentPreviewMeta.preview_token }, target)),
                }),
                onSuccess: () => {
                    document.getElementById('validation-grid-container')?.classList.add('hidden');
                    if (validationGridTable) validationGridTable.destroy();
                    validationGridTable = null;
                },
            }), {
                disableAlso: [
                    document.getElementById('gridRevalidateBtn'),
                    document.getElementById('gridCancelBtn'),
                ],
            });
        }
    });
}
