import {
    QUESTION_REPORTS_URL,
    QUESTION_REPORT_DECIDE_URL_TEMPLATE,
    dashboardJsonFetch,
    dashboardResourceUrl,
} from '../core/config.js';
import { openEditQuestionModal } from './questions.js';
import { showAlert } from '../utils/custom-alert.js';
import { escapeHtml, formatShortDate } from '../utils/text.js';

let currentStatus = 'open';

function updateCounts(counts = {}) {
    ['open', 'resolved', 'dismissed'].forEach((key) => {
        const el = document.querySelector(`[data-qr-count="${key}"]`);
        if (el) el.textContent = String(counts[key] ?? 0);
    });
    const badge = document.getElementById('questionReportsOpenBadge');
    if (badge) {
        const openCount = Number(counts.open ?? 0);
        badge.textContent = String(openCount);
        badge.hidden = openCount <= 0;
    }
}

function renderReportCard(report) {
    const canDecide = report.status === 'open';
    const noteHtml = report.note
        ? `<p class="m-0 rounded-lg border border-[var(--ds-border-default)] bg-[var(--ds-surface-muted)] px-3 py-2 text-sm text-[var(--ds-text-primary)]">${escapeHtml(report.note)}</p>`
        : '';
    const editBtn = report.can_edit
        ? `<button type="button" data-qr-edit="${report.question_id}" class="inline-flex items-center rounded-lg border border-[var(--ds-border-strong)] bg-[var(--ds-surface)] px-3 py-1.5 text-sm font-semibold text-[var(--ds-text-primary)] cursor-pointer">Edit in Test Builder</button>`
        : `<span class="text-sm text-[var(--ds-text-secondary)]">${report.question_deleted ? 'Question deleted' : 'Published snapshot'}</span>`;
    const actionBtns = canDecide
        ? `<button type="button" data-qr-decide="resolved" data-qr-id="${report.id}" class="inline-flex items-center rounded-lg border border-[var(--ds-progress-line)] bg-[var(--ds-progress-soft)] px-3 py-1.5 text-sm font-semibold text-[var(--ds-progress-strong)] cursor-pointer">Resolve</button>
           <button type="button" data-qr-decide="dismissed" data-qr-id="${report.id}" class="inline-flex items-center rounded-lg border border-[var(--ds-border-strong)] bg-[var(--ds-surface)] px-3 py-1.5 text-sm font-semibold text-[var(--ds-text-secondary)] cursor-pointer">Dismiss</button>`
        : `<span class="text-sm text-[var(--ds-text-secondary)]">${escapeHtml(report.status === 'resolved' ? 'Resolved' : 'Dismissed')}${report.resolver_name ? ` by ${escapeHtml(report.resolver_name)}` : ''}</span>`;

    return `
        <article class="grid gap-3 rounded-2xl border border-[var(--ds-border-default)] bg-[var(--ds-surface)] p-5">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0 grid gap-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="inline-flex items-center rounded-full bg-[var(--ds-warning-soft)] px-2.5 py-0.5 text-xs font-bold text-[var(--ds-warning-strong)]">${escapeHtml(report.category_label)}</span>
                        <span class="inline-flex items-center rounded-full bg-[var(--ds-brand-soft)] px-2.5 py-0.5 text-xs font-bold text-[var(--ds-brand)]">${escapeHtml(report.section_label)}</span>
                        <span class="text-sm text-[var(--ds-text-secondary)]">${escapeHtml(report.domain_label)} &middot; Q#${report.question_id}</span>
                    </div>
                    <p class="m-0 text-sm font-semibold text-[var(--ds-text-primary)]">${escapeHtml(report.stem_preview || 'Question preview unavailable')}</p>
                </div>
                <div class="text-right text-sm text-[var(--ds-text-secondary)]">
                    <div>${escapeHtml(report.reporter_name)}</div>
                    <div>${escapeHtml(report.source)} &middot; ${escapeHtml(formatShortDate(report.created_at))}</div>
                </div>
            </div>
            ${noteHtml}
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ds-border-default)] pt-3">
                <div>${editBtn}</div>
                <div class="flex flex-wrap items-center gap-2">${actionBtns}</div>
            </div>
        </article>
    `;
}

export async function refreshQuestionReports(status = currentStatus) {
    currentStatus = status;
    const loadingEl = document.getElementById('questionReportsLoading');
    const emptyEl = document.getElementById('questionReportsEmpty');
    const listEl = document.getElementById('questionReportsList');
    const errorEl = document.getElementById('questionReportsError');
    if (!listEl || !QUESTION_REPORTS_URL) return;

    document.querySelectorAll('[data-qr-status]').forEach((btn) => {
        const active = btn.getAttribute('data-qr-status') === currentStatus;
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });

    if (errorEl) errorEl.textContent = '';
    if (loadingEl) loadingEl.hidden = false;
    if (emptyEl) emptyEl.hidden = true;
    listEl.innerHTML = '';

    try {
        const url = `${QUESTION_REPORTS_URL}?status=${encodeURIComponent(currentStatus)}`;
        const data = await dashboardJsonFetch(url, 'GET');
        updateCounts(data.counts);
        const reports = Array.isArray(data.reports) ? data.reports : [];
        if (reports.length === 0) {
            if (emptyEl) emptyEl.hidden = false;
        } else {
            listEl.innerHTML = reports.map(renderReportCard).join('');
        }
    } catch (err) {
        if (errorEl) errorEl.textContent = err.message || 'Could not load question reports.';
    } finally {
        if (loadingEl) loadingEl.hidden = true;
    }
}

export function initQuestionReports() {
    document.querySelectorAll('[data-qr-status]').forEach((btn) => {
        btn.addEventListener('click', () => {
            refreshQuestionReports(btn.getAttribute('data-qr-status') || 'open');
        });
    });

    document.getElementById('questionReportsRefreshBtn')?.addEventListener('click', () => {
        refreshQuestionReports(currentStatus);
    });

    document.getElementById('questionReportsList')?.addEventListener('click', async (event) => {
        const editBtn = event.target.closest('[data-qr-edit]');
        if (editBtn) {
            const qId = editBtn.getAttribute('data-qr-edit');
            if (qId) openEditQuestionModal(qId);
            return;
        }

        const decideBtn = event.target.closest('[data-qr-decide]');
        if (!decideBtn) return;

        const reportId = decideBtn.getAttribute('data-qr-id');
        const nextStatus = decideBtn.getAttribute('data-qr-decide');
        if (!reportId || !nextStatus) return;

        const rowBtns = Array.from(decideBtn.closest('article')?.querySelectorAll('[data-qr-decide]') ?? [decideBtn]);
        rowBtns.forEach((btn) => { btn.disabled = true; });
        try {
            const payload = await dashboardJsonFetch(
                dashboardResourceUrl(QUESTION_REPORT_DECIDE_URL_TEMPLATE, 'question-reports', reportId),
                'PATCH',
                { status: nextStatus },
            );
            updateCounts(payload.counts);
            showAlert('success', payload.message || 'Report updated.');
            await refreshQuestionReports(currentStatus);
        } catch (err) {
            showAlert('danger', err.message || 'Could not update report.');
            rowBtns.forEach((btn) => { btn.disabled = false; });
        }
    });
}
