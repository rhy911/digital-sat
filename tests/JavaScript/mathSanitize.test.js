import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import katex from 'katex';

test('question-renderer.js explicitly configures trust: false in defaultMathOptions and smartRenderMath', () => {
    const filePath = path.resolve('resources/js/question-renderer.js');
    const content = fs.readFileSync(filePath, 'utf8');

    assert.ok(content.includes('trust: false'), 'Expected trust: false in question-renderer.js');
    assert.ok(content.includes('render(target, { ...defaultMathOptions, ...options, trust: false });'), 'Expected trust: false override in render call');
});

test('untrusted KaTeX rendering rejects javascript href links', () => {
    const malicious = '\\href{javascript:alert(1)}{click me}';
    const rendered = katex.renderToString(malicious, {
        trust: false,
        throwOnError: false,
    });

    assert.ok(!rendered.includes('<a '), 'Expected no anchor tags in untrusted math rendering');
    assert.ok(!rendered.includes('href='), 'Expected no href attribute in untrusted math rendering');
});

test('ordinary math renders successfully with trust disabled', () => {
    const formula = 'x^2 + y^2 = r^2';
    const rendered = katex.renderToString(formula, {
        trust: false,
        throwOnError: false,
    });

    assert.ok(rendered.includes('katex'), 'Expected katex class in rendered output');
    assert.ok(rendered.includes('x^2 + y^2 = r^2'), 'Expected formula in rendered output');
});
