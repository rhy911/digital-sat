import {
    RECYCLE_BIN_CLEAR_URL,
    RECYCLE_BIN_DELETE_URL_TEMPLATE,
    RECYCLE_BIN_RESTORE_URL_TEMPLATE,
    RECYCLE_BIN_BATCH_RESTORE_URL,
    RECYCLE_BIN_BATCH_DELETE_URL,
    RECYCLE_BIN_URL,
    dashboardJsonFetch,
} from '../core/config.js';
import { showAlert, showCustomConfirm } from '../utils/custom-alert.js';
import { createBulkSelection } from '../utils/bulk-select.js';
import { escapeHtml, formatShortDate } from '../utils/text.js';
import { icon } from '../../../shared/icons.js';

const recycleBinSelection = createBulkSelection({
    containerSelector: '#recycleBinList',
    checkboxSelector: '.recycle-bin-select-cb',
    selectAllSelector: '#recycleBinSelectAll',
    barSelector: '#recycleBinBatchBar',
    countSelector: '#recycleBinSelectedCount',
    keyAttr: 'data-key',
});

function selectedRecycleBinItems() {
    return recycleBinSelection.getSelected().map(key => {
        const idx = String(key).indexOf(':');
        return {
            type: String(key).slice(0, idx),
            id: Number(String(key).slice(idx + 1)),
        };
    }).filter(it => it.type && Number.isFinite(it.id) && it.id > 0);
}

const typeLabels = {
    test: 'Practice test',
    section: 'Section',
    module: 'Module',
    question: 'Question bank item',
};

const typeIcons = {
    test: 'journal-text',
    section: 'folder2-open',
    module: 'box-seam',
    question: 'database',
};

function restoreUrl(type, id) {
    return (RECYCLE_BIN_RESTORE_URL_TEMPLATE || `/admin/recycle-bin/${encodeURIComponent(type)}/${encodeURIComponent(id)}/restore`)
        .replace('__TYPE__', encodeURIComponent(type))
        .replace('__ID__', encodeURIComponent(id));
}

function deleteUrl(type, id) {
    return (RECYCLE_BIN_DELETE_URL_TEMPLATE || `/admin/recycle-bin/${encodeURIComponent(type)}/${encodeURIComponent(id)}`)
        .replace('__TYPE__', encodeURIComponent(type))
        .replace('__ID__', encodeURIComponent(id));
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

async function responseData(response, fallbackMessage) {
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const error = new Error(data.message || fallbackMessage);
        error.payload = data;
        throw error;
    }
    return data;
}

const statusMeta = {
    unlink_required: { label: 'Unlink required', className: 'is-unlink' },
    action_required: { label: 'Action required', className: 'is-action' },
    protected: { label: 'Protected history', className: 'is-protected' },
};

const tabLabels = {
    sections: 'Open Sections tab',
    modules: 'Open Modules tab',
};

let lastUnlinkableBlockedItems = [];

function referenceSummary(references = []) {
    return references
        .map(reference => {
            const items = Array.isArray(reference.items) && reference.items.length
                ? ` — ${reference.items.join(', ')}`
                : '';
            return `${reference.type} (${reference.count})${items}`;
        })
        .join(' · ');
}

function showBlockerDetails(items = []) {
    const notice = document.getElementById('recycleBinBlockers');
    const list = document.getElementById('recycleBinBlockerList');
    const actions = document.getElementById('recycleBinBlockerActions');
    const unlinkBtn = document.getElementById('recycleBinForceUnlinkAllBtn');
    if (!notice || !list) return;

    const entries = Array.isArray(items) ? items : [];
    lastUnlinkableBlockedItems = entries
        .filter(item => item && item.can_force_unlink && item.type && Number(item.id) > 0)
        .map(item => ({ type: String(item.type), id: Number(item.id) }));

    if (!entries.length) {
        notice.classList.add('hidden');
        list.innerHTML = '';
        actions?.classList.add('hidden');
        return;
    }

    const visible = entries.slice(0, 6).map(item => {
        const title = item.title || `${item.type} #${item.id}`;
        const typeLabel = typeLabels[item.type] || item.type || 'Item';
        const refs = Array.isArray(item.references) ? item.references : [];
        const refText = refs.length
            ? refs.map(ref => {
                const names = Array.isArray(ref.items) && ref.items.length ? `: ${ref.items.join(', ')}` : '';
                return `<span class="recycle-bin-blocker-ref"><strong>${escapeHtml(ref.type)} (${escapeHtml(ref.count)})${escapeHtml(names)}</strong> — ${escapeHtml(ref.action)}</span>`;
            }).join('')
            : `<span class="recycle-bin-blocker-ref">${escapeHtml(item.message || 'Still referenced by active or historical records.')}</span>`;
        const tag = item.can_force_unlink
            ? '<span class="recycle-bin-status is-unlink">Unlinkable</span>'
            : '';

        return `<li>
            <div class="recycle-bin-blocker-item-head">
                <span class="recycle-bin-blocker-title">${escapeHtml(title)}</span>
                <span class="recycle-bin-type">${escapeHtml(typeLabel)}</span>
                ${tag}
            </div>
            <div class="recycle-bin-blocker-refs">${refText}</div>
        </li>`;
    });

    if (entries.length > 6) {
        visible.push(`<li class="recycle-bin-blocker-more">…and ${entries.length - 6} more kept item(s).</li>`);
    }

    list.innerHTML = visible.join('');
    if (actions && unlinkBtn) {
        const n = lastUnlinkableBlockedItems.length;
        actions.classList.toggle('hidden', n === 0);
        const span = unlinkBtn.querySelector('span');
        if (span) span.textContent = `Unlink & delete ${n} item${n === 1 ? '' : 's'}`;
    }
    notice.classList.remove('hidden');
}

function retentionLabel(daysLeft) {
    if (daysLeft <= 0) return 'Expires soon';
    if (daysLeft === 1) return '1 day left';
    return `${daysLeft} days left`;
}

function renderItem(item) {
    const blocked = Boolean(item.parent_deleted);
    const type = typeLabels[item.type] || 'Deleted item';
    const daysClass = item.days_left <= 1 ? 'is-urgent' : '';
    const blockers = Array.isArray(item.blockers) ? item.blockers : [];
    const deleteStatus = item.delete_status || 'ready';
    const meta = statusMeta[deleteStatus] || null;
    const badge = meta
        ? `<span class="recycle-bin-status ${meta.className}">${escapeHtml(meta.label)}</span>`
        : '';

    const linkedNames = blockers
        .flatMap(b => Array.isArray(b.items) ? b.items : [])
        .join(', ');

    let blockerNote = '';
    if (blockers.length > 0) {
        const summary = referenceSummary(blockers);
        const primary = blockers[0];
        const jumpBtn = deleteStatus === 'action_required' && primary.tab && tabLabels[primary.tab]
            ? `<button type="button" class="recycle-bin-jump-tab" data-tab="${escapeHtml(primary.tab)}">${escapeHtml(tabLabels[primary.tab])} ${icon('arrow-right', 'h-3 w-3')}</button>`
            : '';
        const guidance = deleteStatus === 'unlink_required'
            ? `Linked to ${escapeHtml(summary)}. Active sections/modules will remain intact.`
            : deleteStatus === 'protected'
                ? `Protected to preserve history (${escapeHtml(summary)}). Restore or leave archived.`
                : `${escapeHtml(summary)}. ${escapeHtml(primary.action || '')}`;

        blockerNote = `<div class="recycle-bin-row-blocker ${meta?.className || ''}">
            <span>${guidance}</span>
            ${jumpBtn}
        </div>`;
    }

    const restoreAction = blocked
        ? `<button type="button" class="recycle-bin-action is-disabled" disabled title="Restore the parent test first">Restore parent first</button>`
        : `<button type="button" class="recycle-bin-action recycle-bin-restore" data-type="${escapeHtml(item.type)}" data-id="${escapeHtml(item.id)}">${icon('arrow-clockwise', 'h-3.5 w-3.5')} Restore</button>`;

    let deleteAction;
    if (deleteStatus === 'unlink_required' && item.can_force_unlink) {
        deleteAction = `<button type="button" class="recycle-bin-action recycle-bin-delete is-unlink" data-type="${escapeHtml(item.type)}" data-id="${escapeHtml(item.id)}" data-title="${escapeHtml(item.title)}" data-force-detach="1" data-linked="${escapeHtml(linkedNames)}" title="Unlink from active section/module and delete permanently">${icon('trash', 'h-3.5 w-3.5')} Unlink &amp; delete</button>`;
    } else if (deleteStatus === 'protected') {
        deleteAction = `<button type="button" class="recycle-bin-action is-disabled" disabled title="Protected to preserve student history or store access">Protected</button>`;
    } else {
        deleteAction = `<button type="button" class="recycle-bin-action recycle-bin-delete" data-type="${escapeHtml(item.type)}" data-id="${escapeHtml(item.id)}" data-title="${escapeHtml(item.title)}" data-force-detach="0" title="Delete permanently">${icon('trash', 'h-3.5 w-3.5')} Delete forever</button>`;
    }

    return `<article class="recycle-bin-row">
        <label class="flex items-center self-center mr-1 cursor-pointer"><input type="checkbox" class="w-4 h-4 text-brand border-slate-300 bg-white rounded cursor-pointer recycle-bin-select-cb" data-key="${escapeHtml(item.type)}:${escapeHtml(item.id)}" aria-label="Select ${escapeHtml(item.title)}"></label>
        <div class="recycle-bin-item-icon recycle-bin-item-icon-${escapeHtml(item.type)}">${icon(typeIcons[item.type] || 'trash', 'h-5 w-5')}</div>
        <div class="recycle-bin-item-main">
            <div class="recycle-bin-item-heading">
                <h4 title="${escapeHtml(item.title)}">${escapeHtml(item.title)}</h4>
                <span class="recycle-bin-type">${escapeHtml(type)}</span>
                ${badge}
            </div>
            <p>${escapeHtml(item.subtitle || type)} · Deleted ${escapeHtml(formatShortDate(item.deleted_at, 'Unknown date'))}</p>
            ${blockerNote}
        </div>
        <div class="recycle-bin-expiry ${daysClass}">
            <span>${icon('clock', 'h-3.5 w-3.5')} ${escapeHtml(retentionLabel(item.days_left))}</span>
            <small>Until ${escapeHtml(formatShortDate(item.expires_at, 'Unknown date'))}</small>
        </div>
        <div class="recycle-bin-row-action"><div class="recycle-bin-row-actions">${restoreAction}${deleteAction}</div></div>
    </article>`;
}

function setVisibility({ loading = false, empty = false, error = false, list = false }) {
    document.getElementById('recycleBinLoading')?.classList.toggle('hidden', !loading);
    document.getElementById('recycleBinEmpty')?.classList.toggle('hidden', !empty);
    document.getElementById('recycleBinError')?.classList.toggle('hidden', !error);
    document.getElementById('recycleBinList')?.classList.toggle('hidden', !list);
}

function renderItems(items) {
    const list = document.getElementById('recycleBinList');
    const count = document.getElementById('recycleBinCount');
    const clearAll = document.getElementById('recycleBinClearAll');
    const selectAllWrap = document.getElementById('recycleBinSelectAllWrap');
    if (!list || !count) return;

    count.textContent = `${items.length} item${items.length === 1 ? '' : 's'} in recovery`;
    if (clearAll) clearAll.disabled = items.length === 0;
    if (selectAllWrap) selectAllWrap.classList.toggle('hidden', items.length === 0);
    if (!items.length) {
        list.innerHTML = '';
        recycleBinSelection.clear();
        showBlockerDetails([]);
        setVisibility({ empty: true });
        return;
    }

    list.innerHTML = items.map(renderItem).join('');
    recycleBinSelection.pruneMissing(items.map(it => `${it.type}:${it.id}`));
    setVisibility({ list: true });
}

export async function refreshRecycleBin() {
    const count = document.getElementById('recycleBinCount');
    const clearAll = document.getElementById('recycleBinClearAll');
    if (!count) return;
    count.textContent = 'Loading…';
    if (clearAll) clearAll.disabled = true;
    setVisibility({ loading: true });

    try {
        const response = await fetch(RECYCLE_BIN_URL, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        const data = await responseData(response, 'Recycle bin request failed.');
        renderItems(Array.isArray(data.data) ? data.data : []);
    } catch (error) {
        count.textContent = 'Could not load items';
        setVisibility({ error: true });
    }
}

export function initRecycleBin() {
    const refreshButton = document.getElementById('recycleBinRefresh');
    const clearAllButton = document.getElementById('recycleBinClearAll');
    recycleBinSelection.bind();
    recycleBinSelection.syncDom();
    const sel = recycleBinSelection;
    if (!refreshButton || refreshButton.dataset.bound === '1') return;
    refreshButton.dataset.bound = '1';
    refreshButton.addEventListener('click', refreshRecycleBin);

    document.getElementById('recycleBinBatchClearBtn')?.addEventListener('click', () => sel.clear());
    document.getElementById('recycleBinDismissBlockers')?.addEventListener('click', () => showBlockerDetails([]));

    async function runBatchDelete({ items, forceDetach = false, btn = null, clearSelection = false, successFallback, errorFallback }) {
        if (btn) btn.disabled = true;
        try {
            const payload = forceDetach ? { items, force_detach: true } : { items };
            const { response, json: data } = await dashboardJsonFetch(
                RECYCLE_BIN_BATCH_DELETE_URL || '/admin/recycle-bin/batch-delete',
                'POST',
                payload,
                { raw: true }
            );
            const blockedList = Array.isArray(data.blocked) ? data.blocked : [];
            showBlockerDetails(blockedList);
            if (!response.ok) {
                showAlert('danger', data.message || errorFallback);
                return;
            }
            showAlert(blockedList.length ? 'warning' : 'success', data.message || successFallback);
            if (clearSelection) sel.clear();
            await refreshRecycleBin();
        } catch (error) {
            showAlert('danger', error.message || errorFallback);
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    document.getElementById('recycleBinForceUnlinkAllBtn')?.addEventListener('click', async function () {
        if (!lastUnlinkableBlockedItems.length) return;
        const count = lastUnlinkableBlockedItems.length;
        const confirmed = await showCustomConfirm(
            `Detach ${count} deleted item(s) from their active draft sections/modules and permanently delete them? Active sections and tests will not be removed.`,
            'error',
            'Unlink & delete',
        );
        if (!confirmed) return;

        await runBatchDelete({
            items: lastUnlinkableBlockedItems,
            forceDetach: true,
            btn: this,
            successFallback: 'Items unlinked and permanently deleted.',
            errorFallback: 'Could not unlink and delete items.',
        });
    });

    document.getElementById('recycleBinBatchRestoreBtn')?.addEventListener('click', async () => {
        const items = selectedRecycleBinItems();
        if (!items.length) return;
        if (!await showCustomConfirm(`Restore ${items.length} selected item(s) to the active library?`, 'info', 'Batch Restore')) return;
        try {
            const data = await dashboardJsonFetch(
                RECYCLE_BIN_BATCH_RESTORE_URL || '/admin/recycle-bin/batch-restore',
                'POST',
                { items }
            );
            showAlert('success', data.message || 'Selected items restored.');
            sel.clear();
            if (window.refreshTestDashboardData) {
                await window.refreshTestDashboardData();
            } else {
                await refreshRecycleBin();
            }
        } catch (error) {
            showAlert('danger', error.message || 'Batch restore failed.');
        }
    });

    document.getElementById('recycleBinBatchDeleteBtn')?.addEventListener('click', async () => {
        const items = selectedRecycleBinItems();
        if (!items.length) return;
        if (!await showCustomConfirm(`Permanently delete ${items.length} selected item(s)? This cannot be undone. Shared questions and student history will be kept.`, 'error', 'Delete Forever')) return;
        await runBatchDelete({
            items,
            clearSelection: true,
            successFallback: 'Selected items permanently deleted.',
            errorFallback: 'Batch permanent delete failed.',
        });
    });

    clearAllButton?.addEventListener('click', async () => {
        if (clearAllButton.disabled) return;
        const confirmed = await showCustomConfirm(
            'Permanently delete every item currently in the recycle bin? This cannot be undone. Shared questions and student history will be kept.',
            'error',
            'Empty recycle bin',
        );
        if (!confirmed) return;

        clearAllButton.disabled = true;
        clearAllButton.classList.add('is-loading');
        try {
            const response = await fetch(RECYCLE_BIN_CLEAR_URL || '/admin/recycle-bin', {
                method: 'DELETE',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                credentials: 'same-origin',
            });
            const data = await responseData(response, 'Could not empty the recycle bin.');
            const skipped = Number(data.data?.skipped || 0);
            showBlockerDetails(skipped ? (data.data?.skipped_items || []) : []);
            showAlert(skipped ? 'warning' : 'success', data.message || 'Recycle bin emptied.');
            await refreshRecycleBin();
        } catch (error) {
            clearAllButton.disabled = false;
            showAlert('danger', error.message || 'Could not empty the recycle bin.');
        } finally {
            clearAllButton.classList.remove('is-loading');
        }
    });

    document.getElementById('recycleBinList')?.addEventListener('click', async event => {
        const jumpBtn = event.target.closest('.recycle-bin-jump-tab');
        if (jumpBtn?.dataset.tab) {
            document.getElementById(`${jumpBtn.dataset.tab}-tab`)?.click();
            return;
        }
        const button = event.target.closest('.recycle-bin-restore');
        const deleteButton = event.target.closest('.recycle-bin-delete');
        if (deleteButton && !deleteButton.disabled) {
            await permanentlyDelete(deleteButton);
            return;
        }
        if (!button || button.disabled) return;

        const type = button.dataset.type;
        const id = button.dataset.id;
        if (!await showCustomConfirm('Restore this item and return it to the active library?', 'info', 'Restore item')) return;

        button.disabled = true;
        button.classList.add('is-loading');
        try {
            const response = await fetch(restoreUrl(type, id), {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
                credentials: 'same-origin',
            });
            const data = await responseData(response, 'Restore failed.');
            showAlert('success', data.message || 'Item restored successfully.');
            if (window.refreshTestDashboardData) {
                await window.refreshTestDashboardData();
            } else {
                await refreshRecycleBin();
            }
        } catch (error) {
            button.disabled = false;
            button.classList.remove('is-loading');
            showAlert('danger', error.message || 'Restore failed.');
        }
    });

}

async function permanentlyDelete(button) {
    const type = button.dataset.type;
    const id = Number(button.dataset.id);
    const title = button.dataset.title || `${type} #${id}`;
    const forceDetach = button.dataset.forceDetach === '1';
    const linked = button.dataset.linked || '';
    const itemLabel = type === 'test' ? 'this test and its deleted child content' : 'this item';
    const message = forceDetach
        ? `Detach "${title}" from ${linked || 'its active section/module'} and permanently delete it? Active sections and tests will not be removed.`
        : `Permanently delete ${itemLabel}? This cannot be undone. Shared questions and student history will be kept.`;
    const heading = forceDetach ? 'Unlink & delete' : 'Delete forever';

    if (!await showCustomConfirm(message, 'error', heading)) return;

    button.disabled = true;
    button.classList.add('is-loading');
    try {
        const headers = {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        };
        const fetchOpts = { method: 'DELETE', headers, credentials: 'same-origin' };
        if (forceDetach) {
            headers['Content-Type'] = 'application/json';
            fetchOpts.body = JSON.stringify({ force_detach: true });
        }
        const response = await fetch(deleteUrl(type, id), fetchOpts);
        const data = await responseData(response, 'Permanent deletion failed.');
        showAlert('success', data.message || 'Item permanently deleted.');
        await refreshRecycleBin();
    } catch (error) {
        button.disabled = false;
        button.classList.remove('is-loading');
        const references = Array.isArray(error.payload?.data?.references) ? error.payload.data.references : [];
        if (references.length > 0) {
            showBlockerDetails([{
                type,
                id,
                title,
                message: error.message,
                references,
                can_force_unlink: Boolean(error.payload?.data?.can_force_unlink),
            }]);
        }
        showAlert('warning', error.message || 'Permanent deletion failed.');
    }
}
