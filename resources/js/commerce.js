export function formatTopupPreview(amountVnd, valid = true) {
    const value = Number(amountVnd);
    if (!valid || !Number.isFinite(value) || value <= 0) {
        return { tokens: '—', vnd: '—' };
    }
    return {
        tokens: (value / 1000).toLocaleString('en-US'),
        vnd: `${value.toLocaleString('en-US')} VND`,
    };
}

export function shouldRefreshOrder(initialStatus, status) {
    return initialStatus === 'pending' && typeof status === 'string' && status !== 'pending';
}

export function initCommerceErrors(root = document) {
    const container = root.querySelector('[data-commerce-errors]');
    if (!container || container.dataset.commerceErrorsReady) return;
    container.dataset.commerceErrorsReady = '1';
    const errors = JSON.parse(container.dataset.commerceErrors);
    const old = JSON.parse(container.dataset.commerceOld);
    const form = Array.from(container.querySelectorAll('form')).find((item) => item.elements.namedItem('_form')?.value === old._form);
    if (!form || !Object.keys(errors).length) return;
    const controls = Array.from(form.elements).filter((field) => ['INPUT', 'SELECT', 'TEXTAREA'].includes(field.tagName) && field.type !== 'hidden');
    for (const field of controls) {
        const value = old[field.name.replace(/\[\]$/, '')];
        if (field.type === 'checkbox' || field.type === 'radio') field.checked = (Array.isArray(value) ? value : [value]).map(String).includes(field.value);
        else if (value !== undefined) field.value = value;
    }
    let firstInvalid;
    for (const [name, messages] of Object.entries(errors)) {
        const matching = controls.filter((item) => item.name === name || item.name === `${name.split('.')[0]}[]`);
        const field = matching.find((item) => item.checked) || matching.find((item) => !item.disabled);
        if (!field) continue;
        const error = document.createElement('p');
        error.id = `commerce-error-${old._form}-${name.replace(/[^a-z0-9-]/gi, '-')}`;
        error.className = 'commerce-field-error';
        error.textContent = messages.join(' ');
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', `${field.getAttribute('aria-describedby') || ''} ${error.id}`.trim());
        (field.closest('label') || field.parentElement)?.append(error);
        firstInvalid ||= field;
    }
    for (let parent = form.parentElement; parent; parent = parent.parentElement) {
        if (parent.tagName === 'DETAILS') parent.open = true;
    }
    firstInvalid?.focus();
}

export function initCommerceForms(root = document) {
    for (const form of root.querySelectorAll('[data-commerce-topup], [data-commerce-submit]')) {
        if (form.dataset.commerceReady) continue;
        form.dataset.commerceReady = '1';
        const amount = form.elements.namedItem('amount_vnd');
        const preview = form.querySelector('[data-topup-tokens]');
        const vndPreview = form.querySelector('[data-topup-vnd]');
        if (amount && preview) {
            const update = () => {
                const formatted = formatTopupPreview(amount.value, amount.validity.valid);
                preview.textContent = formatted.tokens;
                if (vndPreview) vndPreview.textContent = formatted.vnd;
                form.querySelectorAll('[data-topup-amount]').forEach((button) => {
                    button.setAttribute('aria-pressed', String(Number(button.dataset.topupAmount) === Number(amount.value)));
                });
            };
            amount.addEventListener('input', update);
            form.addEventListener('click', (event) => {
                const button = event.target.closest('[data-topup-amount]');
                if (!button) return;
                amount.value = button.dataset.topupAmount;
                amount.dispatchEvent(new Event('input', { bubbles: true }));
            });
            update();
        }
        if (form.hasAttribute('data-commerce-submit')) {
            form.addEventListener('submit', (event) => {
                if (form.dataset.commerceSubmitting) {
                    event.preventDefault();
                    return;
                }
                form.dataset.commerceSubmitting = '1';
                form.setAttribute('aria-busy', 'true');
                form.querySelector('[type=submit]').disabled = true;
            });
        }
    }
    for (const fieldset of root.querySelectorAll('[data-commerce-replacements]')) {
        if (fieldset.dataset.commerceReady) continue;
        fieldset.dataset.commerceReady = '1';
        const update = () => {
            const items = Array.from(fieldset.querySelectorAll('[data-replacement-option]'));
            items.forEach((item, index) => {
                const selected = item.querySelector('input').checked;
                item.querySelector('[data-move-replacement=up]').disabled = !selected || index === 0;
                item.querySelector('[data-move-replacement=down]').disabled = !selected || !items[index + 1]?.querySelector('input').checked;
            });
            const count = items.filter((item) => item.querySelector('input').checked).length;
            fieldset.querySelector('[data-replacement-status]').textContent = count + ' replacement' + (count === 1 ? '' : 's') + ' selected.';
        };
        fieldset.addEventListener('change', (event) => {
            const item = event.target.closest('[data-replacement-option]');
            if (!item) return;
            if (event.target.checked) {
                const next = Array.from(item.parentElement.children).find((other) => other !== item && !other.querySelector('input').checked);
                next?.before(item);
            } else item.parentElement.append(item);
            update();
            event.target.focus();
        });
        fieldset.addEventListener('click', (event) => {
            const button = event.target.closest('[data-move-replacement]');
            if (!button) return;
            const item = button.closest('[data-replacement-option]');
            if (button.dataset.moveReplacement === 'up') item.previousElementSibling?.before(item);
            else item.nextElementSibling?.after(item);
            update();
            if (button.disabled) item.querySelector('input').focus();
            else button.focus();
            const position = Array.from(item.parentElement.children).indexOf(item) + 1;
            fieldset.querySelector('[data-replacement-status]').textContent = item.querySelector('label span').textContent.trim() + ' moved to position ' + position + '.';
        });
        update();
    }
}

export function initCommerceOrder(root = document) {
    const element = root.querySelector('[data-commerce-order-url]');
    if (!element || element.dataset.commercePolling || element.dataset.commerceOrderStatus !== 'pending') return;
    element.dataset.commercePolling = '1';
    let checks = 0;
    const poll = async () => {
        if (!element.isConnected || checks++ >= 40) return;
        if (!document.hidden) {
            try {
                const response = await fetch(element.dataset.commerceOrderUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                if (response.status === 401 || response.status === 403 || response.status === 404) return;
                if (response.ok) {
                    const data = await response.json();
                    if (shouldRefreshOrder(element.dataset.commerceOrderStatus, data.status)) {
                        window.location.reload();
                        return;
                    }
                }
            } catch {
                // The manual status check stays available after a network failure.
            }
        }
        window.setTimeout(poll, 5000);
    };
    window.setTimeout(poll, 5000);
}

if (typeof document !== 'undefined') {
    const init = () => { initCommerceOrder(); initCommerceErrors(); initCommerceForms(); };
    document.addEventListener('DOMContentLoaded', init);
    document.addEventListener('livewire:navigated', init);
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('[data-commerce-submitting]').forEach((form) => {
            delete form.dataset.commerceSubmitting;
            form.removeAttribute('aria-busy');
            form.querySelector('[type=submit]').disabled = false;
        });
    });
}
