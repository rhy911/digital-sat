import { TEST_DASHBOARD_TAB_KEY, SNAPSHOT_URL } from './core/config.js';
import { loadHeavyDependencies } from './utils/script-loader.js';
import { showTableLoader, hideTableLoader } from './utils/table-loader.js';
import {
    rebuildSectionTestTomSelect, rebuildModuleSectionTomSelect,
    rebuildQuestionModuleTomSelect,
} from './utils/tomselect.js';
import { renderTestsTable } from './components/tests.js';
import { renderSectionsTable } from './components/sections.js';
import { renderModulesTable } from './components/modules.js';
import { refreshRecycleBin } from './components/recycle-bin.js';
import { refreshQuestionReports } from './components/question-reports.js';
import {
    renderQuestionsTable, renderQuestionsPagination, questionsListFetchUrl,
} from './components/questions.js';

// Core data-refresh / tab-render cluster for the test dashboard. These functions call
// each other (refreshTestDashboardData -> renderActiveTab -> refreshQuestionsTableOnly
// -> renderActiveTab), so they stay together rather than split further.

window.__tdLatestTests = null;
window.__tdLatestPayload = null;
window.__tdLatestListJson = null;

export function rememberTestDashboardTab() {
    const activeBtn = document.querySelector('#dashboardTabs .sidebar-link.active, #dashboardTabs .sidebar-link-builder.active, #dashboardTabs .nav-link.active');
    if (!activeBtn) return;
    const target = activeBtn.getAttribute('data-bs-target');
    if (target) sessionStorage.setItem(TEST_DASHBOARD_TAB_KEY, target);
}

export async function renderActiveTab(targetId = null) {
    if (!targetId) {
        const hashTab = window.location.hash;
        if (hashTab && ['#tests', '#builder', '#sections', '#modules', '#questions', '#question-reports', '#recycle-bin'].includes(hashTab)) {
            targetId = hashTab;
        }
    }
    if (!targetId) {
        targetId = sessionStorage.getItem(TEST_DASHBOARD_TAB_KEY);
    }
    if (!targetId) {
        const activeBtn = document.querySelector('#dashboardTabs .sidebar-link.active, #dashboardTabs .sidebar-link-builder.active, #dashboardTabs .nav-link.active');
        if (activeBtn) targetId = activeBtn.getAttribute('data-bs-target');
    }
    if (!targetId) targetId = '#tests';

    const activeTitle = document.getElementById('dashboard-active-title');
    const activeDescription = document.getElementById('dashboard-active-description');
    if (activeTitle) {
        const titleMap = {
            '#tests': 'Practice Tests',
            '#sections': 'Sections',
            '#modules': 'Modules',
            '#questions': 'Question Bank',
            '#question-reports': 'Question Reports',
            '#builder': 'Easy Builder',
            '#recycle-bin': 'Recycle bin',
        };
        activeTitle.textContent = titleMap[targetId] || 'Test Dashboard';
    }
    if (activeDescription) {
        const descriptionMap = {
            '#tests': 'Create and manage SAT practice tests.',
            '#builder': 'Write questions with a live Bluebook-style preview.',
            '#sections': 'Organize Reading & Writing and Math sections.',
            '#modules': 'Manage module timing, difficulty, and capacity.',
            '#questions': 'Search, review, and reuse assessment content.',
            '#question-reports': 'Review and resolve private issue reports submitted by students.',
            '#recycle-bin': 'Recover deleted content before it is permanently cleaned up.',
        };
        activeDescription.textContent = descriptionMap[targetId] || 'Manage SAT assessment content.';
    }

    await loadHeavyDependencies();

    if (targetId === '#tests' && window.__tdLatestTests) {
        renderTestsTable(window.__tdLatestTests);
    } else if (targetId === '#sections') {
        const secs = window.__tdLatestPayload?.allSections?.data
            || window.__tdLatestPayload?.allSections
            || window.__tdLatestTests;
        if (secs) renderSectionsTable(secs);
    } else if (targetId === '#modules' && window.__tdLatestPayload?.allModules) {
        const mods = window.__tdLatestPayload.allModules.data || window.__tdLatestPayload.allModules;
        renderModulesTable(mods);
    } else if (targetId === '#questions' && window.__tdLatestListJson) {
        const listJson = window.__tdLatestListJson;
        renderQuestionsTable(listJson.data || []);
        renderQuestionsPagination(listJson, refreshQuestionsTableOnly);
        const qBadge = document.getElementById('questionsPoolCountBadge');
        if (qBadge && listJson.total != null) qBadge.textContent = listJson.total + ' Total';
    } else if (targetId === '#question-reports') {
        await refreshQuestionReports();
    } else if (targetId === '#recycle-bin') {
        await refreshRecycleBin();
    }
}

export function updateQuestionsFilter(patch = {}) {
    if ('query' in patch) window.__tdQuestionsQuery = patch.query;
    if ('section' in patch) window.__tdQuestionsSection = patch.section;
    if ('status' in patch) window.__tdQuestionsStatus = patch.status;
    if ('module' in patch) window.__tdQuestionsModule = patch.module;
    if ('difficulty' in patch) window.__tdQuestionsDifficulty = patch.difficulty;
    if ('domain' in patch) window.__tdQuestionsDomain = patch.domain;
    if ('pretest' in patch) window.__tdQuestionsPretest = patch.pretest;
    if ('per_page' in patch && patch.per_page) window.__tdQuestionsPerPage = Number(patch.per_page);
    window.__tdQuestionsPage = 'page' in patch ? patch.page : 1;
}

export function resetQuestionsFilter() {
    window.__tdQuestionsQuery = '';
    window.__tdQuestionsSection = '';
    window.__tdQuestionsStatus = '';
    window.__tdQuestionsModule = '';
    window.__tdQuestionsDifficulty = '';
    window.__tdQuestionsDomain = '';
    window.__tdQuestionsPretest = '';
    window.__tdQuestionsPage = 1;
}

export function stepQuestionsPage(delta) {
    const curPage = window.__tdQuestionsPage || 1;
    window.__tdQuestionsPage = Math.max(1, curPage + delta);
    return window.__tdQuestionsPage;
}

let activeQuestionsRequestId = 0;
let activeQuestionsAbortController = null;

export async function refreshQuestionsTableOnly({ render = true } = {}) {
    showTableLoader('questionsTableContainer');
    const startTime = Date.now();
    const requestId = ++activeQuestionsRequestId;

    if (activeQuestionsAbortController) {
        activeQuestionsAbortController.abort();
    }
    const controller = new AbortController();
    activeQuestionsAbortController = controller;

    try {
        const response = await fetch(questionsListFetchUrl(), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: controller.signal,
        });
        if (!response.ok) throw new Error('Questions list failed (' + response.status + ')');
        const listJson = await response.json();

        // Reject stale responses that completed out of order
        if (requestId !== activeQuestionsRequestId) {
            return;
        }

        const last = listJson.last_page || 1;
        if ((listJson.current_page || 1) > last) {
            window.__tdQuestionsPage = last;
            return refreshQuestionsTableOnly({ render });
        }
        window.__tdLatestListJson = listJson;
        if (render !== false) {
            await renderActiveTab('#questions');
        }
    } catch (err) {
        if (err.name === 'AbortError' || requestId !== activeQuestionsRequestId) {
            return;
        }
        throw err;
    } finally {
        if (requestId === activeQuestionsRequestId) {
            const elapsed = Date.now() - startTime;
            const remaining = Math.max(0, 400 - elapsed);
            setTimeout(() => {
                if (requestId === activeQuestionsRequestId) {
                    hideTableLoader('questionsTableContainer');
                }
            }, remaining);
        }
    }
}

export function rebuildAllTomSelects(payload, preserve) {
    const p = preserve || {};
    const tests = payload.tests ? (payload.tests.data || payload.tests) : [];
    rebuildSectionTestTomSelect(tests, p.sectionTest, 'sectionTest');
    rebuildSectionTestTomSelect(tests, p.linkTest, 'linkTest');
    rebuildSectionTestTomSelect(tests, p.bulkQuestionTest, 'bulkQuestionTest');
    rebuildModuleSectionTomSelect(tests, p.moduleSection, 'moduleSection');
    rebuildModuleSectionTomSelect(tests, p.linkSection, 'linkSection');
    rebuildQuestionModuleTomSelect(tests, p.questionModule, 'questionModule');
    rebuildQuestionModuleTomSelect(tests, p.bulkQuestionModule, 'bulkQuestionModule');
    rebuildQuestionModuleTomSelect(tests, p.builderModuleId, 'builderModuleId');
    rebuildQuestionModuleTomSelect(tests, p.questionsTableModuleFilter, 'questionsTableModuleFilter');
}

export async function refreshTestDashboardData(preserveTomSelects) {
    let snapUrl;
    try {
        snapUrl = new URL(SNAPSHOT_URL);
    } catch (e) {
        snapUrl = new URL(SNAPSHOT_URL, window.location.origin);
    }
    snapUrl.searchParams.set('all', '1');

    const requestId = ++activeQuestionsRequestId;
    if (activeQuestionsAbortController) {
        activeQuestionsAbortController.abort();
    }
    const controller = new AbortController();
    activeQuestionsAbortController = controller;

    const [snapRes, listRes] = await Promise.all([
        fetch(snapUrl.toString(), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }),
        fetch(questionsListFetchUrl(), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: controller.signal
        }).catch(err => {
            if (err.name === 'AbortError') return null;
            throw err;
        })
    ]);
    if (!snapRes.ok) throw new Error('Snapshot request failed (' + snapRes.status + ')');

    let payload = { tests: [], allModules: [] };
    try { payload = await snapRes.json(); } catch (e) { console.error('Snapshot JSON parse failed'); }

    window.__tdLatestTests = payload.tests ? (payload.tests.data || payload.tests) : [];
    window.__tdLatestPayload = payload;

    if (requestId === activeQuestionsRequestId && listRes) {
        let listJson = { data: [], total: 0, current_page: 1, last_page: 1 };
        if (listRes.ok) { try { listJson = await listRes.json(); } catch (e) { } }

        const last = listJson.last_page || 1;
        if ((listJson.current_page || 1) > last) {
            window.__tdQuestionsPage = last;
            await refreshQuestionsTableOnly();
        } else {
            window.__tdLatestListJson = listJson;
            await renderActiveTab();
        }
    }
    rebuildAllTomSelects(payload, preserveTomSelects);
}
