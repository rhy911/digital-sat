import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

globalThis.window = {
    TestDashboardConfig: {}
};
const makeFakeEl = () => {
    let text = '';
    return {
        set textContent(v) {
            text = String(v ?? '');
        },
        get textContent() {
            return text;
        },
        get innerHTML() {
            return text
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        },
    };
};

globalThis.document = {
    createElement: makeFakeEl,
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll: () => [],
};

const {
    structuredToFlat,
    flatToStructured,
    parseImportResponse,
    createCellFormatter,
    attachTargetToPayload,
    detectImportFileKind,
} = await import('../../resources/js/test/dashboard/components/bulk-import.js');
const { formatModuleOptionLabel } = await import('../../resources/js/test/dashboard/utils/tomselect.js');
const { createBulkSelection } = await import('../../resources/js/test/dashboard/utils/bulk-select.js');
const { formatCapacityWarnings } = await import('../../resources/js/test/dashboard/core/config.js');

test('preview-grid roundtrip preserves canonical fields, metadata, IRT, and routing losslessly', () => {
    const originalItem = {
        question_type: 'multiple_choice',
        section_type: 'math',
        module_number: 2,
        difficulty_level: 'hard',
        stem: 'What is the value of x?',
        difficulty: 'hard',
        skill_domain: 'algebra',
        skill_subdomain: 'linear_equations_in_one_variable',
        is_pretest: true,
        expected_time: 95,
        external_id: 'SAT_MATH_Q9',
        irt_b: 1.4,
        explanation: 'Detailed explanation',
        custom_audit_tag: 'AUDIT_2026_MATH',
        internal_bank_id: 12345,
        choices: [
            { label: 'A', content: '1', is_correct: false },
            { label: 'B', content: '2', is_correct: true },
            { label: 'C', content: '3', is_correct: false },
            { label: 'D', content: '4', is_correct: false },
        ]
    };

    const flat = structuredToFlat(originalItem, 0);
    assert.equal(flat.row_index, 1);
    assert.equal(flat.stem, 'What is the value of x?');
    assert.equal(flat.choice_b, '2');
    assert.equal(flat.correct_choice, 'B');
    assert.equal(flat.external_id, 'SAT_MATH_Q9');
    assert.equal(flat.skill_subdomain, 'linear_equations_in_one_variable');
    assert.equal(flat.is_pretest, true);
    assert.equal(flat.expected_time, 95);
    assert.equal(flat.irt_b, 1.4);
    assert.equal(flat.section_type, 'math');
    assert.equal(flat.module_number, 2);
    assert.equal(flat.difficulty_level, 'hard');

    // Edit stem and metadata in the flat grid
    flat.stem = 'Edited stem for x';
    flat.is_pretest = false;
    flat.expected_time = '110';
    flat.irt_b = '1.85';
    flat.module_number = 1;
    flat.difficulty_level = 'standard';

    const roundtripped = flatToStructured(flat);

    assert.equal(roundtripped.stem, 'Edited stem for x');
    assert.equal(roundtripped.external_id, 'SAT_MATH_Q9');
    assert.equal(roundtripped.skill_subdomain, 'linear_equations_in_one_variable');
    assert.equal(roundtripped.is_pretest, false);
    assert.equal(roundtripped.expected_time, 110);
    assert.equal(roundtripped.irt_b, 1.85);
    assert.equal(roundtripped.section_type, 'math');
    assert.equal(roundtripped.module_number, 1);
    assert.equal(roundtripped.difficulty_level, 'standard');
    assert.equal(roundtripped.custom_audit_tag, 'AUDIT_2026_MATH');
    assert.equal(roundtripped.internal_bank_id, 12345);
    assert.equal(roundtripped.choices.find(c => c.label === 'B').is_correct, true);
});

test('SPR answer handling preserves "0" and parses multiple delimiters', () => {
    const flat = {
        question_type: 'student_produced_response',
        stem: 'What is 10 - 10?',
        spr_correct_answers: '0, 0.0; |0.00'
    };

    const structured = flatToStructured(flat);

    assert.deepEqual(structured.spr_correct_answers, ['0', '0.0', '0.00']);
    assert.ok(structured.spr_correct_answers.includes('0'), 'Must include 0');
});

test('parseImportResponse parses JSON and surfaces clean server text for HTML/PHP warnings', async () => {
    const valid = await parseImportResponse(new Response(JSON.stringify({ status: 'success', count: 3 }), { status: 200 }));
    assert.deepEqual(valid, { status: 'success', count: 3 });

    const phpWarningRes = new Response('<br />\n<b>Warning</b>:  POST Content-Length exceeds limit in <b>Unknown</b><br />', { status: 200 });
    await assert.rejects(
        () => parseImportResponse(phpWarningRes),
        err => err instanceof Error
            && err.message.includes('HTTP 200')
            && err.message.includes('Warning : POST Content-Length exceeds limit')
            && !err.message.includes('<br')
    );

    const emptyErrRes = new Response('', { status: 500, statusText: 'Internal Server Error' });
    await assert.rejects(
        () => parseImportResponse(emptyErrRes),
        err => err instanceof Error && err.message.includes('HTTP 500') && err.message.includes('Internal Server Error')
    );
});

test('formatCapacityWarnings formats module overage lines and insert mode tip', () => {
    const warnings = [{ label: 'Math - Mod 1 (Standard)', current_count: 22, projected_count: 44, limit: 22, excess: 22 }];
    const insertMsg = formatCapacityWarnings(warnings, 'insert');
    assert.ok(insertMsg.includes('Math - Mod 1 (Standard): 22 -> 44 / 22 (+22 over)'));
    assert.ok(insertMsg.includes('switch Import Mode to Upsert or Replace'));
    assert.ok(!formatCapacityWarnings(warnings, 'upsert').includes('switch Import Mode'));
    assert.equal(formatCapacityWarnings([], 'insert'), '');
});

test('createCellFormatter escapes HTML payloads and preserves cell styling', () => {
    const formatter = createCellFormatter('stem');
    const style = {};
    const attrs = new Map();
    const cellEl = {
        style,
        setAttribute: (k, v) => attrs.set(k, v),
        removeAttribute: (k) => attrs.delete(k),
    };
    const fakeCell = {
        getRow: () => ({
            getData: () => ({
                question_type: 'multiple_choice',
                section_type: 'math',
                stem: '<img src=x onerror=alert(1)>',
                choice_a: '1',
                choice_b: '2',
                choice_c: '3',
                choice_d: '4',
                correct_choice: 'A',
                skill_domain: 'algebra',
            }),
        }),
        getValue: () => '<img src=x onerror=alert(1)>',
        getElement: () => cellEl,
    };

    const output = formatter(fakeCell);
    assert.equal(output, '&lt;img src=x onerror=alert(1)&gt;');
    assert.ok(!output.includes('<img'));
});

test('attachTargetToPayload strips conflicting scope keys', () => {
    const modPayload = attachTargetToPayload(
        { test_id: 99, create_new_test: true, new_test_title: 'Hijack', items: [] },
        { scope: 'module', module_id: '12', mode: 'insert', start_position: 1 }
    );
    assert.equal(modPayload.module_id, '12');
    assert.equal('test_id' in modPayload, false);
    assert.equal('create_new_test' in modPayload, false);

    const testPayload = attachTargetToPayload(
        { module_id: 55, items: [] },
        { scope: 'test', test_id: '77', create_new_test: false, mode: 'upsert', start_position: 1 }
    );
    assert.equal(testPayload.test_id, '77');
    assert.equal('module_id' in testPayload, false);
});

test('formatModuleOptionLabel renders normal and OVER capacity suffixes', () => {
    assert.equal(
        formatModuleOptionLabel('SAT 1', '| Math', { module_number: 1, difficulty_level: 'standard', questions_count: 20, total_questions: 22 }, true),
        'SAT 1 | Math - Mod 1 (Standard) [20/22]'
    );
    assert.equal(
        formatModuleOptionLabel('SAT 1', '| R&W', { module_number: 2, difficulty_level: 'hard', questions_count: 29, total_questions: 27 }, true),
        'SAT 1 | R&W - Mod 2 (Hard) [29/27 OVER]'
    );
});

test('questions.js removes dead syncQuestionsBatchBar calls and guards shared rows via data-owner', () => {
    const src = fs.readFileSync(path.resolve('resources/js/test/dashboard/components/questions.js'), 'utf8');
    assert.equal(src.includes('syncQuestionsBatchBar'), false);
    assert.ok(src.includes('data-owner="'));
    assert.ok(src.includes('questionsBatchEditBtn'));
    assert.ok(src.includes('questionsBatchDeleteBtn'));
});

test('createBulkSelection fires onChange on checkbox click for ownership control syncing', () => {
    const prevDoc = globalThis.document;
    const listeners = {};
    const cbOwned = { checked: false, getAttribute: k => (k === 'data-id' ? '1' : null) };
    const cbShared = { checked: false, getAttribute: k => (k === 'data-id' ? '2' : null) };
    const container = {
        dataset: {},
        querySelectorAll: () => [cbOwned, cbShared],
        addEventListener: (ev, fn) => { listeners[ev] = fn; },
    };
    const bar = { classList: { toggle: () => {} } };
    const countEl = { textContent: '0' };

    globalThis.document = {
        createElement: makeFakeEl,
        querySelector: sel => (sel === '#qBody' ? container : sel === '#qBar' ? bar : sel === '#qCount' ? countEl : null),
        querySelectorAll: () => [],
    };

    try {
        let observed = [];
        const sel = createBulkSelection({
            containerSelector: '#qBody',
            checkboxSelector: '.q-cb',
            barSelector: '#qBar',
            countSelector: '#qCount',
            onChange: ids => { observed = ids; },
        });
        cbShared.checked = true;
        listeners.click({ target: { closest: () => cbShared }, shiftKey: false });
        assert.deepEqual(observed, ['2']);
        assert.deepEqual(sel.getSelected(), ['2']);
    } finally {
        globalThis.document = prevDoc;
    }
});

test('dashboard-crud-actions passes html:true for Force Delete Cascade and tomselect skips archived in module picker', () => {
    const crudSrc = fs.readFileSync(
        path.resolve('resources/js/test/dashboard/dashboard-crud-actions.js'),
        'utf8',
    );
    const forceDeleteIdx = crudSrc.indexOf('Force Delete Cascade');
    assert.ok(forceDeleteIdx !== -1, 'Expected Force Delete Cascade dialog');
    const forceDeleteSlice = crudSrc.slice(Math.max(0, forceDeleteIdx - 120), forceDeleteIdx + 360);
    assert.match(forceDeleteSlice, /html:\s*true/);

    const tomSrc = fs.readFileSync(
        path.resolve('resources/js/test/dashboard/utils/tomselect.js'),
        'utf8',
    );
    const fnStart = tomSrc.indexOf('export function rebuildQuestionModuleTomSelect');
    assert.ok(fnStart !== -1, 'Expected rebuildQuestionModuleTomSelect');
    const fnSlice = tomSrc.slice(fnStart, tomSrc.indexOf('\nexport ', fnStart + 1));
    assert.match(fnSlice, /test\.status\s*===\s*['"]archived['"]/);
});

test('detectImportFileKind detects json/zip, supports MIME fallback, and rejects csv/other', () => {
    assert.equal(detectImportFileKind(null), null);
    assert.equal(detectImportFileKind({ name: 'items.json', type: '' }), 'json');
    assert.equal(detectImportFileKind({ name: 'PACK.ZIP', type: '' }), 'zip');
    assert.equal(detectImportFileKind({ name: 'upload', type: 'application/json' }), 'json');
    assert.equal(detectImportFileKind({ name: 'archive', type: 'application/x-zip-compressed' }), 'zip');
    assert.equal(detectImportFileKind({ name: 'questions.csv', type: 'text/csv' }), 'unsupported');
    assert.equal(detectImportFileKind({ name: 'notes.txt', type: 'text/plain' }), 'unsupported');
});
