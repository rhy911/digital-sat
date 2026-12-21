import test from 'node:test';
import assert from 'node:assert/strict';
import {
    buildCalendarGrid,
    computePopoverPosition,
    createDatePicker,
    formatDisplayDate,
    formatDisplayDateTime,
    parseIsoDate,
    parseIsoDateTime,
    shiftIsoDays,
    shiftIsoMonths,
} from '../../resources/js/ui/date-picker.js';

test('parseIsoDate validates real calendar dates and leap years', () => {
    assert.deepEqual(parseIsoDate('2027-03-06'), { year: 2027, month: 3, day: 6 });
    assert.deepEqual(parseIsoDate('2028-02-29'), { year: 2028, month: 2, day: 29 });
    assert.equal(parseIsoDate('2027-02-29'), null);
    assert.equal(parseIsoDate('2027-13-01'), null);
    assert.equal(parseIsoDate('not-a-date'), null);
    assert.equal(formatDisplayDate('2027-03-06'), 'Mar 6, 2027');
    assert.equal(formatDisplayDate(''), '');
});

test('shiftIsoDays and shiftIsoMonths handle month rollover and end-of-month clamping', () => {
    assert.equal(shiftIsoDays('2027-02-28', 1), '2027-03-01');
    assert.equal(shiftIsoMonths('2027-01-31', 1), '2027-02-28');
    assert.equal(shiftIsoMonths('2028-01-31', 1), '2028-02-29');
    assert.equal(shiftIsoMonths('2027-01-15', -1), '2026-12-15');
});

test('buildCalendarGrid produces 42 cells with SAT highlights and min/max disabling', () => {
    const grid = buildCalendarGrid(2027, 3, {
        selected: '2027-03-06',
        today: '2027-03-02',
        min: '2027-03-02',
        max: '2027-03-20',
        highlightSet: new Set(['2027-03-06']),
    });
    assert.equal(grid.length, 42);
    const mar6 = grid.find(c => c.iso === '2027-03-06');
    assert.equal(mar6.isSelected, true);
    assert.equal(mar6.isHighlighted, true);
    assert.equal(mar6.disabled, false);
    assert.equal(grid.find(c => c.iso === '2027-03-01').disabled, true);
    assert.equal(grid.find(c => c.iso === '2027-03-21').disabled, true);
});

test('createDatePicker syncs value, clamps months, selects dates, and handles keyboard', () => {
    const events = [];
    const picker = createDatePicker({
        value: '',
        min: '2027-03-01',
        max: '2027-06-30',
        highlightDates: ['2027-03-06', '2027-05-01'],
        todayIso: '2027-03-01',
    });
    picker.$dispatch = (name, detail) => events.push({ name, detail });

    assert.equal(picker.monthLabel, 'March 2027');
    assert.equal(picker.canPrevMonth, false);
    assert.equal(picker.canNextMonth, true);

    picker.toggle();
    assert.equal(picker.open, true);
    assert.equal(picker.focusedIso, '2027-03-01');

    picker.onGridKeydown({ key: 'ArrowRight', preventDefault() {}, stopPropagation() {} });
    assert.equal(picker.focusedIso, '2027-03-02');

    picker.onGridKeydown({ key: 'PageDown', preventDefault() {}, stopPropagation() {} });
    assert.equal(picker.focusedIso, '2027-04-02');
    assert.equal(picker.monthLabel, 'April 2027');

    picker.onGridKeydown({ key: 'Enter', preventDefault() {}, stopPropagation() {} });
    assert.equal(picker.value, '2027-04-02');
    assert.equal(picker.open, false);
    assert.deepEqual(events.at(-1), { name: 'date-selected', detail: { value: '2027-04-02' } });

    picker.syncValue('2027-05-01');
    assert.equal(picker.value, '2027-05-01');
    assert.equal(picker.monthLabel, 'May 2027');

    picker.selectDate('2026-12-01'); // disabled, ignored
    assert.equal(picker.value, '2027-05-01');

    picker.clear();
    assert.equal(picker.value, '');
    assert.deepEqual(events.at(-1), { name: 'date-selected', detail: { value: '' } });
});

test('parseIsoDateTime, formatDisplayDateTime, and enableTime mode keep popover open and sync min', () => {
    assert.deepEqual(parseIsoDateTime('2027-03-06T08:30'), {
        year: 2027, month: 3, day: 6, date: '2027-03-06', hour: '08', minute: '30',
    });
    assert.equal(parseIsoDateTime('2027-03-06T25:00'), null);
    assert.equal(formatDisplayDateTime('2027-03-06T08:30'), 'Mar 6, 2027 · 08:30');

    const events = [];
    const dt = createDatePicker({
        value: '',
        enableTime: true,
        defaultTime: '09:15',
        todayIso: '2027-03-01',
    });
    dt.$dispatch = (name, detail) => events.push({ name, detail });
    dt.toggle();
    assert.equal(dt.open, true);

    dt.selectDate('2027-03-06');
    assert.equal(dt.open, true);
    assert.equal(dt.value, '2027-03-06T09:15');
    assert.equal(dt.displayLabel, 'Mar 6, 2027 · 09:15');

    dt.hour = '14';
    dt.minute = '30';
    dt.updateTime();
    assert.equal(dt.value, '2027-03-06T14:30');
    assert.deepEqual(events.at(-1), { name: 'date-selected', detail: { value: '2027-03-06T14:30' } });

    dt.syncMin('2027-03-10');
    assert.equal(dt.isDisabled('2027-03-09'), true);
    assert.equal(dt.isDisabled('2027-03-10'), false);

    dt.clear();
    assert.equal(dt.value, '');
    assert.equal(dt.open, false);
});

test('computePopoverPosition places below, flips above near bottom, right-aligns, and clamps horizontally', () => {
    const below = computePopoverPosition(
        { top: 100, bottom: 144, left: 40, right: 240 },
        { width: 304, height: 340 },
        { width: 1280, height: 800 },
    );
    assert.deepEqual(below, { top: 150, left: 40, maxHeight: 784 });

    const flipped = computePopoverPosition(
        { top: 520, bottom: 564, left: 200, right: 420 },
        { width: 304, height: 340 },
        { width: 1280, height: 700 },
    );
    assert.equal(flipped.top, 174);
    assert.equal(flipped.left, 200);

    const alignedEnd = computePopoverPosition(
        { top: 80, bottom: 124, left: 700, right: 920 },
        { width: 304, height: 320 },
        { width: 1280, height: 800 },
        { align: 'end' },
    );
    assert.equal(alignedEnd.left, 616);

    const clamped = computePopoverPosition(
        { top: 80, bottom: 124, left: 300, right: 350 },
        { width: 304, height: 320 },
        { width: 360, height: 640 },
    );
    assert.equal(clamped.left, 48);
    assert.ok(clamped.top >= 8);
});
