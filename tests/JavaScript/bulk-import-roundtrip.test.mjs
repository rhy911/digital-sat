import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = {
    TestDashboardConfig: {}
};
globalThis.document = {
    getElementById: () => null,
    querySelector: () => null,
    querySelectorAll: () => []
};

const { structuredToFlat, flatToStructured } = await import('../../resources/js/test/dashboard/components/bulk-import.js');

test('preview-grid roundtrip preserves canonical fields and custom metadata losslessly', () => {
    const originalItem = {
        question_type: 'multiple_choice',
        stem: 'What is the value of x?',
        difficulty: 'hard',
        skill_domain: 'algebra',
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

    // Edit stem in the flat grid
    flat.stem = 'Edited stem for x';

    const roundtripped = flatToStructured(flat);

    assert.equal(roundtripped.stem, 'Edited stem for x');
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
