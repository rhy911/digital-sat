import { capitalizeFirstLetter, humanizeUnderscores } from './text.js';

export function formatModuleOptionLabel(testTitle, sectionLabel, mod, includeCapacity = false) {
    const diffStr = humanizeUnderscores(mod.difficulty_level || 'standard');
    const capitalizedDiff = capitalizeFirstLetter(diffStr);
    const qCount = Array.isArray(mod.questions) ? mod.questions.length : Number(mod.questions_count ?? 0);
    const qLimit = Number(mod.total_questions ?? 0);
    const capacitySuffix = includeCapacity && qLimit > 0
        ? ` [${qCount}/${qLimit}${qCount > qLimit ? ' OVER' : ''}]`
        : '';

    return `${testTitle || 'Test'} ${sectionLabel} - Mod ${mod.module_number} (${capitalizedDiff})${capacitySuffix}`;
}

export function getTomSelectValue(selectId) {
    const el = document.getElementById(selectId);
    if (!el || !el.tomselect) {
        return '';
    }
    const v = el.tomselect.getValue();
    return Array.isArray(v) ? (v[0] || '') : (v || '');
}

export function optionExistsInSelect(selectEl, value) {
    if (value === '' || value == null) {
        return true;
    }
    const s = String(value);
    return Array.from(selectEl.options).some(function (o) {
        return o.value === s;
    });
}

export function destroyTomSelectIfAny(selectEl) {
    if (selectEl && selectEl.tomselect) {
        selectEl.tomselect.destroy();
    }
}

export function initTomSelectOn(selectEl) {
    if (!selectEl || selectEl.tomselect) {
        return;
    }
    if (typeof TomSelect === 'undefined') {
        console.error('TomSelect is not loaded');
        return;
    }
    new TomSelect(selectEl, {
        create: false,
        sortField: [{ field: '$order' }, { field: '$score' }],
        plugins: ['clear_button']
    });
}

export function captureTomSelectPreservation(submittedForm) {
    const ids = [
        'sectionTest', 'moduleSection', 'questionModule', 'bulkQuestionModule', 'bulkQuestionTest',
        'builderModuleId', 'questionsTableModuleFilter'
    ];
    const preserve = {};
    ids.forEach(function (id) {
        const el = document.getElementById(id);
        if (!el || (submittedForm && submittedForm.querySelector('#' + id))) {
            return;
        }
        preserve[id] = getTomSelectValue(id);
    });
    return preserve;
}

export function rebuildSectionTestTomSelect(tests, preserved, selectId) {
    selectId = selectId || 'sectionTest';
    const el = document.getElementById(selectId);
    if (!el) {
        return;
    }
    destroyTomSelectIfAny(el);
    let list = tests;
    if (selectId === 'bulkQuestionTest') {
        el.innerHTML = '<option value="">Select draft test...</option><option value="__new__">+ Create new draft test</option>';
        list = tests.filter(t =>
            (t.version_number === null || t.version_number === undefined)
            && t.status !== 'archived'
            && (window.__currentUserRole !== 'teacher' || t.created_by === window.__currentUserId)
        );
    } else {
        el.innerHTML = '<option value="">' + (selectId === 'linkTest' ? 'Select test...' : 'Search test...') + '</option>';
    }
    list.forEach(function (t) {
        const opt = document.createElement('option');
        opt.value = t.id;
        opt.textContent = selectId === 'bulkQuestionTest'
            ? `${t.title} (${capitalizeFirstLetter(t.status || 'draft')})`
            : t.title + (selectId === 'linkTest' ? '' : ' (ID:' + t.id + ')');
        el.appendChild(opt);
    });
    initTomSelectOn(el);
    if (preserved && optionExistsInSelect(el, preserved)) {
        el.tomselect.setValue(String(preserved), true);
    }
}

export function rebuildModuleSectionTomSelect(tests, preserved, selectId) {
    selectId = selectId || 'moduleSection';
    const el = document.getElementById(selectId);
    if (!el) {
        return;
    }
    destroyTomSelectIfAny(el);
    el.innerHTML = '<option value="">' + (selectId === 'linkSection' ? 'Select section...' : 'Search section...') + '</option>';
    tests.forEach(function (test) {
        if (test.status === 'archived' && selectId !== 'questionsTableModuleFilter') {
            return;
        }
        (test.sections || []).forEach(function (section) {
            const opt = document.createElement('option');
            opt.value = section.id;
            opt.setAttribute('data-type', section.type);
            opt.textContent = test.title + ' - ' + section.name + (selectId === 'linkSection' ? '' : ' (ID:' + section.id + ')');
            el.appendChild(opt);
        });
    });
    initTomSelectOn(el);
    if (preserved && optionExistsInSelect(el, preserved)) {
        el.tomselect.setValue(String(preserved), true);
    }
}

export function rebuildQuestionModuleTomSelect(tests, preserved, selectId) {
    selectId = selectId || 'questionModule';
    const el = document.getElementById(selectId);
    if (!el) {
        return;
    }
    destroyTomSelectIfAny(el);
    el.innerHTML = selectId === 'questionsTableModuleFilter' ? '<option value="">All Modules</option>' : '<option value="">Search module...</option>';
    let hasData = false;
    tests.forEach(function (test) {
        if (test.status === 'archived' && selectId !== 'questionsTableModuleFilter') {
            return;
        }
        (test.sections || []).forEach(function (section) {
            (section.modules || []).forEach(function (mod) {
                if (window.__currentUserRole === 'teacher' && mod.created_by !== window.__currentUserId && selectId !== 'questionsTableModuleFilter') {
                    return;
                }
                hasData = true;
                const opt = document.createElement('option');
                opt.value = mod.id;
                const qCount = Array.isArray(mod.questions) ? mod.questions.length : Number(mod.questions_count ?? 0);
                const qLimit = Number(mod.total_questions ?? 0);
                opt.setAttribute('data-section-id', section.id);
                opt.setAttribute('data-section-type', section.type);
                opt.setAttribute('data-test-id', test.id);
                opt.setAttribute('data-has-unpublished-changes', test.has_unpublished_changes ? 'true' : 'false');
                opt.setAttribute('data-questions-count', String(qCount));
                opt.setAttribute('data-total-questions', String(qLimit));
                const includeCapacity = selectId === 'bulkQuestionModule' || selectId === 'builderModuleId';
                if (selectId === 'questionsTableModuleFilter') {
                    const secType = section.type === 'reading_writing' ? 'R&W' : 'Math';
                    opt.textContent = formatModuleOptionLabel(test.title, `| ${secType}`, mod, false);
                } else {
                    opt.textContent = formatModuleOptionLabel(test.title, `- ${section.name}`, mod, includeCapacity);
                }
                el.appendChild(opt);
            });
        });
    });
    if (!hasData) {
        const opt = document.createElement('option');
        opt.value = "";
        opt.disabled = true;
        opt.textContent = "No data yet";
        el.appendChild(opt);
    }
    initTomSelectOn(el);
    if (preserved && optionExistsInSelect(el, preserved)) {
        el.tomselect.setValue(String(preserved), true);
        if (selectId === 'questionModule' && window.autoFetchSectionType) {
            window.autoFetchSectionType(el);
        }
    }
}
