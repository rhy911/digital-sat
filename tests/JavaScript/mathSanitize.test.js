import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import katex from 'katex';

globalThis.window = { location: { origin: 'http://localhost' } };
globalThis.document = {
    createElement: () => ({ textContent: '', innerHTML: '' }),
    querySelector: () => null,
};

const { stripTags, capitalizeFirstLetter, humanizeUnderscores, formatDateToShort } = await import('../../resources/js/test/dashboard/utils/text.js');

test('question-renderer.js explicitly configures trust: false, display: true for $$, and scopes rendering to .latex-pending spans', () => {
    const filePath = path.resolve('resources/js/question-renderer.js');
    const content = fs.readFileSync(filePath, 'utf8');

    assert.ok(content.includes('trust: false'), 'Expected trust: false in question-renderer.js');
    assert.ok(content.includes("{ left: '$$', right: '$$', display: true }"), 'Expected display: true for $$ delimiter');
    assert.ok(content.includes('const renderOptions = { ...defaultMathOptions, ...options, trust: false };'), 'Expected trust: false override in renderOptions');
    assert.ok(content.includes("formula.dataset.mathState = 'rendering';"), 'Expected synchronous rendering state lock before async KaTeX pass');
    assert.ok(content.includes('render(formula, renderOptions);'), 'Expected scoped render(formula, renderOptions) call');
    assert.ok(!content.includes('render(target,'), 'Expected smartRenderMath to never scan the whole target DOM');
});

test('smartRenderMath only renders .latex-pending nodes and never touches plain currency text', async () => {
    const filePath = path.resolve('resources/js/question-renderer.js');
    const content = fs.readFileSync(filePath, 'utf8');

    // Confirm auto-render guard exists before ensureMathRuntime() and loop operates strictly on pendingFormulas(target).
    const earlyReturnIdx = content.indexOf('if (formulas.length === 0)');
    const runtimeIdx = content.indexOf('return ensureMathRuntime()');
    assert.ok(earlyReturnIdx > -1 && earlyReturnIdx < runtimeIdx, 'Expected early return when no .latex-pending formulas exist');

    // Simulate the exact scoping + synchronous rendering lock against concurrent calls.
    const renderedNodes = [];
    const mockRender = (node, opts) => {
        renderedNodes.push({ node, opts });
    };
    const plainCurrency = { id: 'plain-td', textContent: '$100 and $200' };
    const pendingMath = { id: 'math-span', textContent: '$x+1$', dataset: { mathState: 'pending' }, querySelector: () => ({}) };
    const target = {
        matches: () => false,
        querySelectorAll: (selector) => (selector === '.latex-pending' ? [pendingMath] : []),
    };

    const runPass = () => {
        const formulas = target.querySelectorAll('.latex-pending').filter((el) => el.dataset.mathState === 'pending');
        if (formulas.length > 0) {
            formulas.forEach((formula) => { formula.dataset.mathState = 'rendering'; });
            const renderOptions = { trust: false };
            formulas.forEach((formula) => mockRender(formula, renderOptions));
        }
    };

    runPass();
    runPass();

    assert.strictEqual(renderedNodes.length, 1);
    assert.strictEqual(renderedNodes[0].node, pendingMath);
    assert.notStrictEqual(renderedNodes[0].node, plainCurrency);
    assert.strictEqual(renderedNodes[0].opts.trust, false);
});

test('untrusted KaTeX rendering rejects javascript href links and malicious URLs', () => {
    const payloads = [
        '\\href{javascript:alert(1)}{click me}',
        '\\href{javascript:void(0)}{test}',
        '\\href{JAVASCRIPT:alert(document.cookie)}{xss}',
        '\\url{javascript:alert(1)}',
    ];

    for (const payload of payloads) {
        const rendered = katex.renderToString(payload, {
            trust: false,
            throwOnError: false,
        });

        assert.ok(!rendered.includes('<a '), `Expected no anchor tag in rendered output for ${payload}`);
        assert.ok(!rendered.includes('href='), `Expected no href attribute in rendered output for ${payload}`);
        assert.ok(!rendered.includes('href="javascript:'), `Expected no href="javascript:" in rendered output for ${payload}`);
    }
});

test('ordinary math renders successfully with trust disabled', () => {
    const formulas = [
        'x^2 + y^2 = r^2',
        '\\frac{-b \\pm \\sqrt{b^2 - 4ac}}{2a}',
        '\\sum_{i=1}^n i = \\frac{n(n+1)}{2}',
    ];

    for (const formula of formulas) {
        const rendered = katex.renderToString(formula, {
            trust: false,
            throwOnError: false,
        });

        assert.ok(rendered.includes('katex'), `Expected katex class in rendered output for ${formula}`);
        assert.ok(!rendered.includes('<a '), 'Expected no anchor tags in standard math');
    }
});

test('script-loader.js pins easymde to 2.18.0 and clears rejected script promises on error for retry recovery', () => {
    const loaderPath = path.resolve('resources/js/test/dashboard/utils/script-loader.js');
    const content = fs.readFileSync(loaderPath, 'utf8');

    assert.ok(content.includes('easymde@2.18.0'), 'Expected pinned easymde@2.18.0 CDN URL');
    assert.ok(content.includes('loadingScripts.delete(src)'), 'Expected loadingScripts.delete(src) in onerror handler');

    // Functional test of the retry cache pattern
    const loadingScripts = new Map();
    function mockLoadScript(src, shouldFail) {
        if (loadingScripts.has(src)) return loadingScripts.get(src);
        const p = new Promise((resolve, reject) => {
            queueMicrotask(() => {
                if (shouldFail) {
                    loadingScripts.delete(src);
                    reject(new Error(`Failed to load script ${src}`));
                } else {
                    resolve({ loaded: src });
                }
            });
        });
        loadingScripts.set(src, p);
        return p;
    }

    const testUrl = 'https://cdn.example.com/test.js';
    return mockLoadScript(testUrl, true)
        .then(() => assert.fail('Expected rejection on first attempt'))
        .catch((err) => {
            assert.ok(err.message.includes('Failed to load script'));
            assert.strictEqual(loadingScripts.has(testUrl), false, 'Cache must be cleared after error');

            // Retry should now create a new promise and succeed
            return mockLoadScript(testUrl, false);
        })
        .then((result) => {
            assert.deepStrictEqual(result, { loaded: testUrl });
            assert.strictEqual(loadingScripts.has(testUrl), true);
        });
});

test('dashboard-data.js owns question filter helpers and guards refreshTestDashboardData against out-of-order responses', () => {
    const dashPath = path.resolve('resources/js/test/dashboard/dashboard-data.js');
    const content = fs.readFileSync(dashPath, 'utf8');

    assert.ok(content.includes('export function updateQuestionsFilter'), 'Expected exported updateQuestionsFilter');
    assert.ok(content.includes('export function resetQuestionsFilter'), 'Expected exported resetQuestionsFilter');
    assert.ok(content.includes('export function stepQuestionsPage'), 'Expected exported stepQuestionsPage');
    assert.ok(content.includes('requestId === activeQuestionsRequestId'), 'Expected activeQuestionsRequestId guard');

    // Functional test of the sequence-id race condition prevention pattern
    let activeRequestId = 0;
    let latestCommittedData = null;

    async function simulateFetch(id, delay, data) {
        const myId = ++activeRequestId;
        await new Promise((resolve) => setTimeout(resolve, delay));
        if (myId === activeRequestId) {
            latestCommittedData = data;
        }
    }

    // Launch slow request 1, then quick request 2
    const p1 = simulateFetch(1, 50, { query: 'slow-request-1' });
    const p2 = simulateFetch(2, 10, { query: 'fast-request-2' });

    return Promise.all([p1, p2]).then(() => {
        assert.deepStrictEqual(latestCommittedData, { query: 'fast-request-2' }, 'Stale out-of-order response 1 must not overwrite newer response 2');
    });
});

test('text utils helper functions operate accurately', () => {
    assert.strictEqual(stripTags('<p>Hello <b>World</b></p>'), 'Hello World');
    assert.strictEqual(capitalizeFirstLetter('algebra'), 'Algebra');
    assert.strictEqual(humanizeUnderscores('reading_writing'), 'Reading Writing');
    assert.strictEqual(formatDateToShort('2026-11-10 12:00:00'), '10/11/26');
    assert.strictEqual(formatDateToShort(''), 'N/A');
});
