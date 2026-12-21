export const config = window.TestDashboardConfig || {};

/**
 * Skill taxonomy, served from config/sat_taxonomy.php via the Blade layout.
 *
 * It used to be duplicated here by hand, which is how the importer, the builder
 * and the teacher guide ended up disagreeing about which skills exist. The
 * columns feed report grouping directly, so an unknown value does not error —
 * it becomes a one-question "skill" and ruins weak-area reporting.
 *
 * @type {Record<string, Record<string, string[]>>}
 */
export const SKILL_TAXONOMY = config.SKILL_TAXONOMY || {};

function toLabel(value) {
    return String(value)
        .split('_')
        .map(word => word.charAt(0).toUpperCase() + word.slice(1))
        .join(' ');
}

/** @type {Record<string, Array<{value: string, label: string}>>} */
export const SKILL_DOMAINS = Object.fromEntries(
    Object.entries(SKILL_TAXONOMY).map(([sectionType, domains]) => [
        sectionType,
        Object.keys(domains).map(domain => ({ value: domain, label: toLabel(domain) })),
    ])
);

/**
 * Subdomains allowed for a domain, in taxonomy order.
 *
 * @param {string} domain
 * @returns {Array<{value: string, label: string}>}
 */
export function skillSubdomainsFor(domain) {
    for (const domains of Object.values(SKILL_TAXONOMY)) {
        if (domains[domain]) {
            return domains[domain].map(subdomain => ({ value: subdomain, label: toLabel(subdomain) }));
        }
    }

    return [];
}
export const {
    SNAPSHOT_URL,
    QUESTIONS_LIST_URL,
    QUESTIONS_SEARCH_URL,
    BULK_PREVIEW_URL,
    ZIP_BULK_PREVIEW_URL,
    ZIP_BULK_URL,
    QUESTIONS_PER_PAGE = 30,
    BULK_STORE_URL,
    QUESTIONS_EXPORT_URL,
    QUESTIONS_BATCH_UPDATE_URL,
    QUESTIONS_BATCH_DELETE_URL,
    QUESTIONS_BATCH_ATTACH_URL,
    QUESTIONS_BATCH_DETACH_URL,
    QUESTION_DETACH_URL_TEMPLATE,
    MEDIA_UPLOAD_URL,
    TESTS_STORE_URL,
    TESTS_BATCH_STATUS_URL,
    TESTS_BATCH_DELETE_URL,
    TEST_EXPORT_URL_TEMPLATE,
    SECTIONS_STORE_URL,
    MODULES_STORE_URL,
    MODULES_BATCH_UPDATE_URL,
    MODULES_BATCH_DELETE_URL,
    MODULE_REORDER_QUESTIONS_URL_TEMPLATE,
    MODULE_EXPORT_URL_TEMPLATE,
    QUESTIONS_ATTACH_URL,
    TEACHERS_SEARCH_URL,
    TEST_UPDATE_URL_TEMPLATE,
    SECTION_UPDATE_URL_TEMPLATE,
    MODULE_UPDATE_URL_TEMPLATE,
    QUESTION_UPDATE_URL_TEMPLATE,
    RECYCLE_BIN_URL,
    RECYCLE_BIN_BATCH_RESTORE_URL,
    RECYCLE_BIN_BATCH_DELETE_URL,
    RECYCLE_BIN_RESTORE_URL_TEMPLATE,
    RECYCLE_BIN_CLEAR_URL,
    RECYCLE_BIN_DELETE_URL_TEMPLATE,
    QUESTION_REPORTS_URL,
    QUESTION_REPORT_DECIDE_URL_TEMPLATE,
    BASE_URL,
} = config;

export const TEST_DASHBOARD_TAB_KEY = 'testDashboardActiveTab';

export function dashboardResourceUrl(template, resource, id) {
    const encodedId = encodeURIComponent(String(id));
    if (template && template.includes('__ID__')) {
        return template.replace('__ID__', encodedId);
    }

    const baseUrl = BASE_URL || '/admin';
    return `${baseUrl}/${resource}/${encodedId}`;
}

export async function dashboardRequestErrorMessage(response, method = 'GET') {
    const contentType = response.headers.get('content-type') || '';
    if (contentType.includes('application/json')) {
        try {
            const data = await response.json();
            if (data?.errors) return Object.values(data.errors).flat().join(' ');
            if (data?.message) return data.message;
        } catch (error) {
            // Fall through to generic message when the response advertises JSON but is malformed.
        }
    }

    const url = response.url
        ? new URL(response.url, window.location.origin).pathname
        : 'request';
    return `Request failed (${response.status}): ${method} ${url}`;
}

export async function dashboardJsonResponse(response, method = 'GET') {
    if (!response.ok) {
        throw new Error(await dashboardRequestErrorMessage(response, method));
    }

    const contentType = response.headers.get('content-type') || '';
    if (contentType.includes('application/json')) {
        return response.json();
    }

    return {};
}

export async function dashboardJsonFetch(url, method = 'POST', body = undefined, { raw = false } = {}) {
    const response = await fetch(url, {
        method,
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
        },
        credentials: 'same-origin',
        ...(body !== undefined ? { body: JSON.stringify(body) } : {}),
    });

    if (raw) {
        const json = await response.json().catch(() => ({}));
        return { response, json };
    }

    return dashboardJsonResponse(response, method);
}

export function formatCapacityWarnings(warnings, mode = null) {
    if (!Array.isArray(warnings) || warnings.length === 0) {
        return '';
    }
    const lines = warnings.map(w => {
        const cur = Number(w.current_count ?? 0);
        const proj = Number(w.projected_count ?? 0);
        const limit = Number(w.limit ?? 0);
        const excess = Number(w.excess ?? Math.max(0, proj - limit));
        return `${w.label || 'Module'}: ${cur} -> ${proj} / ${limit} (+${excess} over)`;
    });
    if (mode === 'insert') {
        lines.push('Tip: Cancel and switch Import Mode to Upsert or Replace if you meant to update existing questions.');
    }
    lines.push('Proceed anyway?');
    return lines.join('\n');
}

export async function dashboardJsonWithCapacityConfirm(url, method, body, confirmFn, { mode = null, title = 'Module Question Limit Warning' } = {}) {
    const attempt = async (confirm) => {
        const payload = { ...body, check_capacity: true, ...(confirm ? { confirm_over_limit: true } : {}) };
        const { response, json } = await dashboardJsonFetch(url, method, payload, { raw: true });
        if (response.ok) {
            return { cancelled: false, json };
        }
        if (!confirm && response.status === 409 && json?.requires_confirmation) {
            const msg = json.message || formatCapacityWarnings(json.capacity_warnings, mode);
            if (!await confirmFn(msg, 'warning', title)) {
                return { cancelled: true, json: null };
            }
            return attempt(true);
        }
        const errText = json?.errors
            ? Object.values(json.errors).flat().join(' ')
            : (json?.message || `Request failed (${response.status})`);
        throw new Error(errText);
    };

    return attempt(false);
}

// Shared state that was previously on window
if (typeof window.__tdQuestionsPage === 'undefined') {
    window.__tdQuestionsPage = 1;
}
if (typeof window.__tdQuestionsPerPage === 'undefined') {
    window.__tdQuestionsPerPage = QUESTIONS_PER_PAGE;
}
if (typeof window.__tdQuestionsQuery === 'undefined') {
    window.__tdQuestionsQuery = '';
}
if (typeof window.__tdLatestTests === 'undefined') {
    window.__tdLatestTests = window.__tdTestsData || [];
}
