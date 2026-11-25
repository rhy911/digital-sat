import test from 'node:test';
import assert from 'node:assert/strict';

const { computeRangeSelection } = await import('../../resources/js/test/dashboard/utils/bulk-select.js');

test('computeRangeSelection selects forward range without mutating input set', () => {
    const keys = ['10', '20', '30', '40', '50'];
    const initial = new Set(['10']);

    const next = computeRangeSelection(keys, '20', '40', true, initial);

    assert.deepEqual([...next], ['10', '20', '30', '40']);
    assert.deepEqual([...initial], ['10']);
});

test('computeRangeSelection handles reverse ranges and range unchecking', () => {
    const keys = ['1', '2', '3', '4', '5'];
    const initial = new Set(['1', '2', '3', '4', '5']);

    const reversedCheck = computeRangeSelection(keys, '4', '2', true, new Set());
    assert.deepEqual([...reversedCheck].sort(), ['2', '3', '4']);

    const unchecked = computeRangeSelection(keys, '4', '2', false, initial);
    assert.deepEqual([...unchecked], ['1', '5']);
});

test('computeRangeSelection falls back to single toggle when anchor is missing', () => {
    const keys = ['a', 'b', 'c'];

    const added = computeRangeSelection(keys, null, 'b', true, new Set(['a']));
    assert.deepEqual([...added], ['a', 'b']);

    const removed = computeRangeSelection(keys, 'missing', 'a', false, added);
    assert.deepEqual([...removed], ['b']);
});
