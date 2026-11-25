/**
 * Pure range-selection helper for Shift+Click table/list batch selection.
 *
 * @param {string[]} orderedKeys
 * @param {string|null} fromKey
 * @param {string} toKey
 * @param {boolean} targetChecked
 * @param {Set<string>} currentSet
 * @returns {Set<string>}
 */
export function computeRangeSelection(orderedKeys, fromKey, toKey, targetChecked, currentSet) {
    const next = new Set(currentSet);
    const list = orderedKeys.map(k => String(k));
    const target = String(toKey);
    const anchor = fromKey !== null && fromKey !== undefined ? String(fromKey) : null;

    const toIdx = list.indexOf(target);
    const fromIdx = anchor !== null ? list.indexOf(anchor) : -1;

    if (fromIdx === -1 || toIdx === -1) {
        if (targetChecked) next.add(target);
        else next.delete(target);
        return next;
    }

    const start = Math.min(fromIdx, toIdx);
    const end = Math.max(fromIdx, toIdx);
    for (let i = start; i <= end; i++) {
        if (targetChecked) next.add(list[i]);
        else next.delete(list[i]);
    }
    return next;
}

/**
 * Reusable batch checkbox controller supporting individual click, Shift+Click range,
 * page-level select-all + indeterminate state, and cross-render persistence.
 */
export function createBulkSelection({
    containerSelector,
    checkboxSelector = '.row-select-cb',
    selectAllSelector = null,
    barSelector = null,
    countSelector = null,
    keyAttr = 'data-id',
    onChange = null,
} = {}) {
    const selected = new Set();
    let lastAnchorKey = null;

    const keyOf = cb => String(cb.getAttribute(keyAttr) ?? cb.value ?? '');

    function rowCheckboxes() {
        const c = document.querySelector(containerSelector);
        return c ? Array.from(c.querySelectorAll(checkboxSelector)) : [];
    }

    function getOrderedKeys() {
        return rowCheckboxes().map(keyOf);
    }

    function syncBar() {
        const countEl = countSelector ? document.querySelector(countSelector) : null;
        if (countEl) countEl.textContent = String(selected.size);
        const barEl = barSelector ? document.querySelector(barSelector) : null;
        if (barEl) barEl.classList.toggle('hidden', selected.size === 0);
    }

    function notify() {
        syncDom();
        if (typeof onChange === 'function') {
            onChange(Array.from(selected), selected);
        }
    }

    function syncDom() {
        const cbs = rowCheckboxes();
        let checkedCount = 0;
        cbs.forEach(cb => {
            const key = keyOf(cb);
            const isChecked = key !== '' && selected.has(key);
            cb.checked = isChecked;
            if (isChecked) checkedCount++;
        });

        const allCb = selectAllSelector ? document.querySelector(selectAllSelector) : null;
        if (allCb) {
            allCb.checked = cbs.length > 0 && checkedCount === cbs.length;
            allCb.indeterminate = checkedCount > 0 && checkedCount < cbs.length;
        }
        syncBar();
    }

    function bind() {
        const c = document.querySelector(containerSelector);
        if (c && c.dataset.bulkSelectBound !== '1') {
            c.dataset.bulkSelectBound = '1';
            c.addEventListener('click', event => {
                const cb = event.target.closest(checkboxSelector);
                if (!cb) return;
                const key = keyOf(cb);
                if (!key) return;
                const targetChecked = cb.checked;
                if (event.shiftKey && lastAnchorKey !== null) {
                    const updated = computeRangeSelection(getOrderedKeys(), lastAnchorKey, key, targetChecked, selected);
                    selected.clear();
                    updated.forEach(k => selected.add(k));
                } else {
                    if (targetChecked) selected.add(key);
                    else selected.delete(key);
                }
                lastAnchorKey = key;
                notify();
            });
        }

        const allCb = selectAllSelector ? document.querySelector(selectAllSelector) : null;
        if (allCb && allCb.dataset.bulkSelectAllBound !== '1') {
            allCb.dataset.bulkSelectAllBound = '1';
            allCb.addEventListener('change', () => {
                getOrderedKeys().forEach(k => {
                    if (!k) return;
                    if (allCb.checked) selected.add(k);
                    else selected.delete(k);
                });
                notify();
            });
        }
    }

    bind();
    syncBar();

    return {
        bind,
        syncDom,
        getSelected: () => Array.from(selected),
        count: () => selected.size,
        has: key => selected.has(String(key)),
        clear: () => {
            selected.clear();
            lastAnchorKey = null;
            notify();
        },
        pruneMissing: validKeys => {
            const keep = new Set(validKeys.map(k => String(k)));
            for (const k of Array.from(selected)) {
                if (!keep.has(k)) selected.delete(k);
            }
            notify();
        },
    };
}
