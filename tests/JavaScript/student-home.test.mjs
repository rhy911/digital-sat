import { test, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';
import { progressGoal, studentHome } from '../../resources/js/student/home.js';

afterEach(() => mock.restoreAll());

function editor(goal = 1400) {
    const state = studentHome({ endpoint: '/goal', csrf: 'test-token', goal, latestScore: 1300 });
    state.$refs = { goalInput: { focus() {} }, goalEdit: { focus() {} } };
    state.$nextTick = callback => callback();
    return state;
}

test('save uses the normalized server value for the score gap and chart', async () => {
    const state = editor();
    state.target = '1456';
    const fetch = mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ success: true, target_score: 1460 }) }));
    await state.saveGoal();
    assert.deepEqual(JSON.parse(fetch.mock.calls[0].arguments[1].body), { target_score: 1456 });
    assert.equal(state.savedGoal, 1460);
    assert.equal(state.target, '1460');
    assert.equal(state.goalMessage, '160 points above your latest full-test score of 1300.');
    assert.equal(state.goalY, 15.5);
    assert.equal(state.goalStatus, 'Goal saved: 1460.');
});

test('HTTP and network failures keep the old goal and the edited input', async () => {
    for (const status of [422, 419, 500, 'network']) {
        const state = editor();
        state.target = '1500';
        const fetch = mock.method(globalThis, 'fetch', async () => {
            if (status === 'network') throw new TypeError('Failed to fetch');
            return { ok: false, status };
        });
        await state.saveGoal();
        assert.equal(state.savedGoal, 1400);
        assert.equal(state.target, '1500');
        assert.equal(state.saving, false);
        assert.equal(state.goalStatus, '');
        assert.match(state.goalError, /save|saving/);
        fetch.mock.restore();
    }
});

test('set later makes no request and clearing sends an explicit null', async () => {
    const state = editor(null);
    const fetch = mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ success: true, target_score: null }) }));
    state.setGoalLater();
    assert.equal(state.editingGoal, false);
    assert.equal(fetch.mock.callCount(), 0);
    state.savedGoal = 1400;
    await state.saveGoal(true);
    assert.deepEqual(JSON.parse(fetch.mock.calls[0].arguments[1].body), { target_score: null });
    assert.equal(state.savedGoal, null);
    assert.equal(state.target, '');
});

test('invalid input never sends a request or overwrites the saved value', async () => {
    const state = editor();
    const fetch = mock.method(globalThis, 'fetch');
    for (const value of ['', '399', '1601', '1450.5']) {
        state.target = value;
        await state.saveGoal();
        assert.equal(state.savedGoal, 1400);
        assert.match(state.goalError, /whole-number/);
    }
    assert.equal(fetch.mock.callCount(), 0);
});

test('an unexpected success body never announces a save', async () => {
    const state = editor();
    state.target = '1500';
    mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => { throw new SyntaxError('invalid JSON'); } }));
    await state.saveGoal();
    assert.equal(state.savedGoal, 1400);
    assert.equal(state.target, '1500');
    assert.equal(state.goalStatus, '');
    assert.equal(state.goalError, 'Unable to confirm your goal. Try saving again.');
});

test('guide preference changes only after confirmed persistence and can be retried', async () => {
    const state = editor();
    mock.method(globalThis, 'fetch', async () => ({ ok: false, status: 500 }));
    await state.setGuide(false);
    assert.equal(state.guideExpanded, true);
    assert.equal(state.guideRequested, false);
    assert.match(state.guideError, /Try again/);
    globalThis.fetch.mock.restore();
    mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ preference: 'hidden' }) }));
    await state.setGuide(state.guideRequested);
    assert.equal(state.guideExpanded, false);
    assert.equal(state.guideError, '');
});

test('chart range contains every score and target with at least a 300 point span', () => {
    const state = editor();
    for (const scores of [[400, 410], [1590, 1600], [1300, 1310], [400, 1600]]) {
        state.scores = scores;
        for (const goal of [null, 400, 1460, 1600]) {
            state.savedGoal = goal;
            const { min, max } = state.chartRange;
            assert.ok(min >= 400 && max <= 1600 && max - min >= 300);
            for (const score of [...scores, ...(goal === null ? [] : [goal])]) assert.ok(score >= min && score <= max);
            assert.equal(state.scoreY(min), 95);
            assert.equal(state.scoreY(max), 5);
        }
    }
});

test('guide errors retain visibility and give an actionable recovery', async () => {
    for (const kind of ['expired', 'network', 'malformed']) {
        const state = editor();
        const stub = mock.method(globalThis, 'fetch', async () => {
            if (kind === 'network') throw new TypeError('Failed to fetch');
            if (kind === 'expired') return { ok: false, status: 419 };
            return { ok: true, json: async () => { throw new SyntaxError('Unexpected token'); } };
        });
        await state.setGuide(false);
        assert.equal(state.guideExpanded, true);
        assert.equal(state.guideSaving, false);
        assert.match(state.guideError, /try again|retry/i);
        stub.mock.restore();
    }
});

test('studentHome syncs countdown chip when server returns updated countdown', async () => {
    const state = editor();
    state.countdown = { state: 'upcoming', days: 42, text: '42 days to Mar SAT · +100 pts to 1400', date: '2027-03-13' };
    state.target = '1500';
    mock.method(globalThis, 'fetch', async () => ({
        ok: true,
        json: async () => ({
            success: true,
            target_score: 1500,
            countdown: { state: 'upcoming', days: 42, text: '42 days to Mar SAT · +200 pts to 1500', date: '2027-03-13' },
        }),
    }));
    await state.saveGoal();
    assert.equal(state.countdown.text, '42 days to Mar SAT · +200 pts to 1500');
});

test('progressGoal saves score, picks and clears exam date, updates reactive metrics, and guards errors', async () => {
    const state = progressGoal({ endpoint: '/goal', csrf: 'tok', targetScore: 1400, latestScore: 1300, examDate: '', countdown: null });

    assert.equal(state.goalGapText, '100 pts to go');
    assert.equal(state.goalProgressPct, 93);

    // Invalid score never posts
    const invalidFetch = mock.method(globalThis, 'fetch');
    state.target = '350';
    await state.saveScore();
    assert.equal(invalidFetch.mock.callCount(), 0);
    assert.equal(state.scoreInvalid, true);
    assert.match(state.error, /400 to 1600/);
    invalidFetch.mock.restore();

    // Saving a score <= latestScore updates reactive gap and reached state
    const scoreFetch = mock.method(globalThis, 'fetch', async () => ({
        ok: true,
        json: async () => ({ success: true, target_score: 1300, countdown: null }),
    }));
    state.target = '1300';
    await state.saveScore();
    assert.equal(state.savedTarget, 1300);
    assert.equal(state.scoreInvalid, false);
    assert.equal(state.goalReached, true);
    assert.equal(state.goalGapText, 'Goal reached');
    assert.equal(state.goalProgressPct, 100);
    scoreFetch.mock.restore();

    // Saving exam date chip posts target_exam_date and updates countdownLabel
    const pickFetch = mock.method(globalThis, 'fetch', async () => ({
        ok: true,
        json: async () => ({
            success: true,
            target_score: 1300,
            target_exam_date: '2027-03-13',
            countdown: { state: 'upcoming', days: 82, text: '82 days to Mar SAT · Target 1300 reached' },
        }),
    }));
    await state.saveExamDate('2027-03-13');
    assert.deepEqual(JSON.parse(pickFetch.mock.calls[0].arguments[1].body), { target_exam_date: '2027-03-13' });
    assert.equal(state.savedExamDate, '2027-03-13');
    assert.equal(state.countdownLabel, '82 days to Mar SAT · Target 1300 reached');
    pickFetch.mock.restore();

    // 422 on invalid past date restores previous savedExamDate, sets dateInvalid, and surfaces server error
    const errFetch = mock.method(globalThis, 'fetch', async () => ({
        ok: false,
        status: 422,
        json: async () => ({ errors: { target_exam_date: ['The target exam date must be a date after or equal to today.'] } }),
    }));
    await state.saveExamDate('2020-01-01');
    assert.equal(state.examDate, '2027-03-13');
    assert.equal(state.dateInvalid, true);
    assert.match(state.error, /after or equal to today/);
    errFetch.mock.restore();

    // Clearing sends explicit null
    const clearFetch = mock.method(globalThis, 'fetch', async () => ({
        ok: true,
        json: async () => ({ success: true, target_score: 1300, target_exam_date: null, countdown: null }),
    }));
    await state.saveExamDate(null);
    assert.deepEqual(JSON.parse(clearFetch.mock.calls[0].arguments[1].body), { target_exam_date: null });
    assert.equal(state.savedExamDate, '');
    assert.equal(state.countdown, null);
    assert.equal(state.countdownLabel, '');
});
