import test from 'node:test';
import assert from 'node:assert/strict';
import { formatTopupPreview, initCommerceErrors, shouldRefreshOrder } from '../../resources/js/commerce.js';

test('order polling reloads only when a pending order reaches a concrete new state', () => {
    for (const status of ['paid', 'review', 'failed', 'refunded']) assert.equal(shouldRefreshOrder('pending', status), true);
    for (const status of ['pending', undefined, null, 0]) assert.equal(shouldRefreshOrder('pending', status), false);
    assert.equal(shouldRefreshOrder('paid', 'paid'), false);
});

test('failed forms restore checkbox selections and payment radios without rewriting payment values', () => {
    const controls = [
        { tagName: 'INPUT', type: 'checkbox', name: 'offer_ids[]', value: '1', checked: true },
        { tagName: 'INPUT', type: 'checkbox', name: 'offer_ids[]', value: '2', checked: false },
        { tagName: 'INPUT', type: 'radio', name: 'method', value: 'tokens', checked: true },
        { tagName: 'INPUT', type: 'radio', name: 'method', value: 'payos', checked: false },
    ];
    controls.namedItem = () => ({ value: 'checkout' });
    const form = { elements: controls, parentElement: null };
    const container = {
        dataset: {
            commerceErrors: JSON.stringify({ purchase: ['Please review your purchase.'] }),
            commerceOld: JSON.stringify({ _form: 'checkout', offer_ids: ['2'], method: 'payos' }),
        },
        querySelectorAll: () => [form],
    };
    initCommerceErrors({ querySelector: () => container });
    assert.deepEqual(controls.map((field) => field.checked), [false, true, false, true]);
    assert.deepEqual(controls.slice(2).map((field) => field.value), ['tokens', 'payos']);
});

test('topup preview formats tokens and VND cleanly and handles invalid amounts', () => {
    assert.deepEqual(formatTopupPreview('100000', true), { tokens: '100', vnd: '100,000 VND' });
    assert.deepEqual(formatTopupPreview('25000', false), { tokens: '—', vnd: '—' });
    assert.deepEqual(formatTopupPreview('', true), { tokens: '—', vnd: '—' });
});
