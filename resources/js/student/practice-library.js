export function moveOrderId(ids, targetId, direction) {
    const list = ids.map((id) => Number(id));
    const index = list.indexOf(Number(targetId));
    if (index === -1) return null;

    const targetIndex = direction === 'up' ? index - 1 : direction === 'down' ? index + 1 : -1;
    if (targetIndex < 0 || targetIndex >= list.length) return null;

    const next = [...list];
    [next[index], next[targetIndex]] = [next[targetIndex], next[index]];
    return next;
}

export function moveStringOrder(items, target, direction) {
    const index = items.indexOf(target);
    if (index === -1) return null;

    const targetIndex = direction === 'up' ? index - 1 : direction === 'down' ? index + 1 : -1;
    if (targetIndex < 0 || targetIndex >= items.length) return null;

    const next = [...items];
    [next[index], next[targetIndex]] = [next[targetIndex], next[index]];
    return next;
}

export function insertOrderIdBefore(ids, draggedId, targetId, placeAfter = false) {
    const list = ids.map((id) => Number(id));
    const sourceId = Number(draggedId);
    const destId = Number(targetId);
    if (sourceId === destId) return null;

    const fromIndex = list.indexOf(sourceId);
    const destIndex = list.indexOf(destId);
    if (fromIndex === -1 || destIndex === -1) return null;

    const next = list.filter((id) => id !== sourceId);
    let insertAt = next.indexOf(destId);
    if (placeAfter) insertAt += 1;
    next.splice(insertAt, 0, sourceId);

    const unchanged = next.every((id, idx) => id === list[idx]);
    return unchanged ? null : next;
}

export const TEST_FORMAT_LABELS = {
    full_length: 'Full Length',
    adaptive_full_length: 'Adaptive Full Length',
    short_test: 'Short Test',
    section_only: 'Section Only',
    module_only: 'Module Only',
    custom_test: 'Custom Test',
};

export function collectFilterMetadata(items, { includePrivate = false } = {}) {
    const categories = [];
    const seenCategories = new Set();
    const seenFormats = new Set();
    let hasFeatured = false;
    let publicCount = 0;
    let hiddenCount = 0;

    for (const item of items) {
        if (item.isPublic) {
            publicCount += 1;
        } else {
            hiddenCount += 1;
        }
        if (item.isPublic || includePrivate) {
            if (item.isFeatured) hasFeatured = true;
            const category = (item.category || '').trim();
            if (category && !seenCategories.has(category)) {
                seenCategories.add(category);
                categories.push(category);
            }
            const format = (item.testType || '').trim();
            if (format) {
                seenFormats.add(format);
            }
        }
    }

    const orderedKnown = Object.keys(TEST_FORMAT_LABELS).filter((k) => seenFormats.has(k));
    const orderedExtra = [...seenFormats].filter((k) => !Object.prototype.hasOwnProperty.call(TEST_FORMAT_LABELS, k));

    return {
        hasFeatured,
        categories,
        formats: [...orderedKnown, ...orderedExtra],
        publicCount,
        hiddenCount,
        totalCount: publicCount + hiddenCount,
    };
}

export function collectAllCategories(items) {
    const seen = new Set();
    const categories = [];
    for (const item of items) {
        const category = (item.category || '').trim();
        if (category && !seen.has(category)) {
            seen.add(category);
            categories.push(category);
        }
    }
    return categories;
}

export function matchesLibraryFilter(item, { filter = 'all', format = 'all', manageMode = false, manageVisibility = 'all', viewerCanSeePrivate = false } = {}) {
    if (manageMode) {
        if (manageVisibility === 'public') return Boolean(item.isPublic);
        if (manageVisibility === 'hidden') return !item.isPublic;
        return true;
    }

    if (!item.isPublic && !viewerCanSeePrivate) {
        return false;
    }

    if (filter === 'featured' && !item.isFeatured) return false;
    if (filter.startsWith('category:') && (item.category || '') !== filter.slice('category:'.length)) {
        return false;
    }
    if (format !== 'all' && (item.testType || '') !== format) {
        return false;
    }

    return true;
}

export function pluralizeTests(count) {
    return `${count} ${count === 1 ? 'test' : 'tests'}`;
}

export function resolveAccordionExpanded({ manageMode = false, activeFilter = 'all', activeFormat = 'all', prefs = {}, key = '', defaultOpen = false } = {}) {
    if (manageMode || activeFilter !== 'all' || activeFormat !== 'all') return true;
    if (Object.prototype.hasOwnProperty.call(prefs, key)) return Boolean(prefs[key]);
    return Boolean(defaultOpen);
}

export function summarizeGroupCounts(items) {
    let completed = 0;
    let inProgress = 0;
    let publicCount = 0;
    for (const item of items) {
        if (item.completed) completed += 1;
        if (item.inProgress) inProgress += 1;
        if (item.isPublic) publicCount += 1;
    }
    return {
        total: items.length,
        completed,
        inProgress,
        publicCount,
        hiddenCount: items.length - publicCount,
    };
}

const NAME_COLLATOR = new Intl.Collator('en', { numeric: true, sensitivity: 'base' });
const TEST_FORMAT_ORDER = {
    full_length: 0,
    adaptive_full_length: 1,
    short_test: 2,
    section_only: 3,
    module_only: 4,
    custom_test: 5,
};

export const SORT_OPTION_LABELS = {
    name_asc: 'Name (A → Z)',
    name_desc: 'Name (Z → A)',
    date_desc: 'Date uploaded (Newest)',
    date_asc: 'Date uploaded (Oldest)',
    format: 'Test format',
    visibility: 'Visibility (Public first)',
};

export function sortLibraryItems(items, sortBy) {
    const list = [...items];
    list.sort((a, b) => {
        if (sortBy === 'name_asc') {
            return NAME_COLLATOR.compare(a.title || '', b.title || '');
        }
        if (sortBy === 'name_desc') {
            return NAME_COLLATOR.compare(b.title || '', a.title || '');
        }
        if (sortBy === 'date_desc') {
            return (Number(b.uploadedAt) || 0) - (Number(a.uploadedAt) || 0) || (Number(b.id) - Number(a.id));
        }
        if (sortBy === 'date_asc') {
            return (Number(a.uploadedAt) || 0) - (Number(b.uploadedAt) || 0) || (Number(a.id) - Number(b.id));
        }
        if (sortBy === 'format') {
            return (TEST_FORMAT_ORDER[a.testType] ?? 99) - (TEST_FORMAT_ORDER[b.testType] ?? 99);
        }
        if (sortBy === 'visibility') {
            if (Boolean(a.isPublic) === Boolean(b.isPublic)) return 0;
            return a.isPublic ? -1 : 1;
        }
        return 0;
    });
    return list.map((item) => Number(item.id));
}

export function buildSortScopeOptions({ featuredCount = 0, groups = [] } = {}) {
    const opts = [{ value: 'all_groups', label: 'All groups' }];
    if (featuredCount > 0) {
        opts.push({ value: 'featured', label: 'Featured tests' });
    }
    for (const group of groups) {
        if (!group || !group.key || !group.label) continue;
        opts.push({ value: group.key, label: group.label });
    }
    return opts;
}

export function ordersEqual(a, b) {
    return Array.isArray(a) && Array.isArray(b)
        && a.length === b.length
        && a.every((v, idx) => Number(v) === Number(b[idx]));
}

function readAccordionStorage(storageKey) {
    try {
        const raw = window.localStorage?.getItem(storageKey);
        return raw ? JSON.parse(raw) : {};
    } catch {
        return {};
    }
}

function writeAccordionStorage(storageKey, data) {
    try {
        window.localStorage?.setItem(storageKey, JSON.stringify(data));
    } catch {
        // Ignore storage unavailability in restricted contexts.
    }
}

export function initPracticeLibrary() {
    const root = document.getElementById('practiceLibraryRoot');
    const featuredSection = document.getElementById('libraryFeaturedSection');
    const featuredGrid = document.getElementById('libraryFeaturedGrid');
    const groupsContainer = document.getElementById('libraryGroupsContainer');
    const catalogRoot = document.getElementById('libraryCatalogSection') || root;
    if (!root || (!featuredGrid && !groupsContainer)) return;

    const isAdmin = root.dataset.isAdmin === '1';
    const userId = root.dataset.userId || '0';
    const viewerCanSeePrivate = root.dataset.viewerCanSeePrivate === '1';
    const reorderUrl = root.dataset.reorderUrl || '';
    const bulkUrl = root.dataset.bulkUrl || '';
    const updateUrlTemplate = root.dataset.updateUrlTemplate || '';
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const storageKey = `sat_library_accordions_${userId}`;

    const featuredCountEl = document.getElementById('libraryFeaturedCount');
    const filterWrap = document.getElementById('libraryFilterWrap');
    const filterBar = document.getElementById('libraryFilterBar');
    const formatFilterBar = document.getElementById('libraryFormatFilterBar');
    const expandAllBtn = document.getElementById('libraryExpandAllBtn');
    const filterEmptyEl = document.getElementById('libraryFilterEmpty');
    const resetFiltersBtn = document.getElementById('libraryResetFiltersBtn');
    const hiddenEmptyNote = document.getElementById('libraryHiddenOnlyEmpty');
    const manageToggleBtn = document.getElementById('manageLibraryToggle');
    const manageToolbar = document.getElementById('libraryManageToolbar');
    const manageCountsEl = document.getElementById('libraryManageCounts');
    const liveStatusEl = document.getElementById('libraryLiveStatus');
    const categoriesDatalist = document.getElementById('libraryCategoriesList');

    const bulkBar = document.getElementById('libraryBulkBar');
    const bulkCountEl = document.getElementById('libraryBulkCount');
    const bulkClearBtn = document.getElementById('libraryBulkClearBtn');
    const bulkGroupSelect = document.getElementById('libraryBulkGroupSelect');
    const bulkNewGroupInput = document.getElementById('libraryBulkNewGroupInput');
    const bulkMoveBtn = document.getElementById('libraryBulkMoveBtn');

    const modal = document.getElementById('libraryQuickEditModal');
    const modalBackdrop = modal?.querySelector('.ds-modal__backdrop');
    const modalContent = modal?.querySelector('.ds-modal__content');
    const modalForm = document.getElementById('libraryQuickEditForm');
    const modalErrors = document.getElementById('quickEditErrors');
    const modalCancel = document.getElementById('quickEditCancelBtn');
    const modalSave = document.getElementById('quickEditSaveBtn');
    const titleInput = document.getElementById('quickEditTitle');
    const descInput = document.getElementById('quickEditDescription');
    const categoryInput = document.getElementById('quickEditCategory');
    const typeSelect = document.getElementById('quickEditTestType');
    const typeHint = document.getElementById('quickEditTypeHint');
    const publicInput = document.getElementById('quickEditIsPublic');
    const featuredInput = document.getElementById('quickEditIsFeatured');

    const groupsModal = document.getElementById('libraryGroupsModal');
    const groupsModalBackdrop = groupsModal?.querySelector('.ds-modal__backdrop');
    const groupsModalContent = groupsModal?.querySelector('.ds-modal__content');
    const openGroupsModalBtn = document.getElementById('openManageGroupsBtn');
    const groupsModalCloseBtn = document.getElementById('manageGroupsCloseBtn');
    const groupsModalErrors = document.getElementById('manageGroupsErrors');
    const createGroupForm = document.getElementById('createGroupForm');
    const newGroupNameInput = document.getElementById('newGroupNameInput');
    const manageGroupsList = document.getElementById('manageGroupsList');

    const sortMenuBtn = document.getElementById('openSortMenuBtn');
    const sortMenu = document.getElementById('librarySortMenu');
    const sortScopeSelect = document.getElementById('librarySortScopeSelect');
    const sortUndoBar = document.getElementById('librarySortUndoBar');
    const sortUndoText = document.getElementById('librarySortUndoText');
    const sortUndoBtn = document.getElementById('librarySortUndoBtn');
    const sortUndoDismissBtn = document.getElementById('librarySortUndoDismissBtn');

    const state = {
        activeFilter: 'all',
        activeFormat: 'all',
        manageMode: false,
        manageVisibility: 'all',
        savingOrder: false,
        editingTestId: null,
        lastEditTrigger: null,
        lastGroupsTrigger: null,
        selectedIds: new Set(),
        sessionEmptyGroups: new Set(),
        renamingGroup: null,
        undoSortSnapshot: null,
        accordionPrefs: readAccordionStorage(storageKey),
    };

    let groupPanelCounter = 1000;

    const announce = (message) => {
        if (liveStatusEl) liveStatusEl.textContent = message;
    };

    const showError = (message) => {
        const container = document.getElementById('ajaxErrorContainer');
        const messageEl = document.getElementById('ajaxErrorMessage');
        if (container && messageEl) {
            messageEl.textContent = message;
            container.classList.remove('hidden');
            container.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        announce(message);
    };

    const clearError = () => {
        document.getElementById('ajaxErrorContainer')?.classList.add('hidden');
    };

    const cardToItem = (card) => ({
        id: Number(card.dataset.testId),
        title: card.dataset.title || '',
        testType: card.dataset.testType || '',
        uploadedAt: Number(card.dataset.uploadedAt || 0),
        isPublic: card.dataset.isPublic === '1',
        isFeatured: card.dataset.isFeatured === '1',
        category: card.dataset.category || '',
        inProgress: card.dataset.inProgress === '1',
        completed: card.dataset.completed === '1',
    });

    const getGridCards = (targetGrid) =>
        targetGrid ? [...targetGrid.querySelectorAll('.test-index-card[data-library-card]')] : [];

    const getGroupSections = () =>
        groupsContainer ? [...groupsContainer.querySelectorAll('[data-group-section]')] : [];

    const getGroupGrid = (section) => section?.querySelector('[data-group-grid]') || null;

    const getGroupCards = () =>
        getGroupSections().flatMap((section) => getGridCards(getGroupGrid(section)));

    const getAllCards = () => [...getGridCards(featuredGrid), ...getGroupCards()];

    const findCardsForTest = (testId) =>
        [...catalogRoot.querySelectorAll(`.test-index-card[data-test-id="${Number(testId)}"]`)];

    const getGridOrderedIds = (targetGrid) =>
        getGridCards(targetGrid).map((card) => Number(card.dataset.testId));

    const getCombinedGroupOrderedIds = () =>
        getGroupCards().map((card) => Number(card.dataset.testId));

    const restoreGridOrder = (targetGrid, orderedIds) => {
        if (!targetGrid) return;
        const byId = new Map(getGridCards(targetGrid).map((card) => [Number(card.dataset.testId), card]));
        for (const id of orderedIds) {
            const card = byId.get(Number(id));
            if (card) targetGrid.appendChild(card);
        }
    };

    const buildChevronSvg = () => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('class', 'library-group-chevron');
        svg.setAttribute('viewBox', '0 0 20 20');
        svg.setAttribute('fill', 'currentColor');
        svg.setAttribute('aria-hidden', 'true');
        const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('fill-rule', 'evenodd');
        path.setAttribute('clip-rule', 'evenodd');
        path.setAttribute('d', 'M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z');
        svg.appendChild(path);
        return svg;
    };

    const upgradeSectionHeaderToCollapsible = (section) => {
        const headRow = section.querySelector('.library-group-head-row');
        const panel = section.querySelector('.library-group-panel');
        if (!headRow || !panel || headRow.querySelector('[data-group-toggle]')) return;

        const isUngrouped = section.dataset.isUngrouped === '1';
        const hasNamedGroups = getGroupSections().some((s) => s.dataset.isUngrouped !== '1');
        const titleText = isUngrouped
            ? (hasNamedGroups ? 'Other practice tests' : 'Available tests')
            : (section.dataset.groupName || '');

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'library-group-header';
        btn.dataset.groupToggle = '1';
        btn.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
        btn.setAttribute('aria-controls', panel.id || `library-group-panel-${++groupPanelCounter}`);
        if (!panel.id) panel.id = btn.getAttribute('aria-controls');

        const left = document.createElement('span');
        left.className = 'library-group-header__left';
        left.appendChild(buildChevronSvg());
        const titleSpan = document.createElement('span');
        titleSpan.className = 'library-group-title';
        titleSpan.textContent = titleText;
        left.appendChild(titleSpan);

        const badges = document.createElement('span');
        badges.className = 'library-group-badges';
        const countSpan = document.createElement('span');
        countSpan.className = 'library-count';
        countSpan.dataset.groupCount = '1';
        badges.appendChild(countSpan);

        btn.append(left, badges);
        headRow.replaceChildren(btn);
        section.classList.add('is-collapsible');
    };

    const ensureGroupSection = (rawCategory) => {
        if (!groupsContainer) return null;
        const normalized = (rawCategory || '').trim();
        const key = normalized === '' ? '__ungrouped__' : `cat:${normalized}`;

        const existing = getGroupSections().find((s) => s.dataset.groupKey === key);
        if (existing) return existing;

        const section = document.createElement('section');
        section.className = 'library-group-section is-collapsible';
        section.dataset.groupSection = '1';
        section.dataset.groupKey = key;
        section.dataset.groupName = normalized;
        section.dataset.isUngrouped = normalized === '' ? '1' : '0';
        section.dataset.defaultOpen = '1';

        const panelId = `library-group-panel-${++groupPanelCounter}`;
        const headRow = document.createElement('div');
        headRow.className = 'library-group-head-row';

        const panel = document.createElement('div');
        panel.className = 'library-group-panel';
        panel.id = panelId;

        const grid = document.createElement('div');
        grid.className = 'tests-grid library-group-grid';
        grid.dataset.groupGrid = '1';
        if (normalized === '') grid.id = 'libraryTestsGrid';

        const emptyDrop = document.createElement('div');
        emptyDrop.className = 'library-group-empty-drop';
        emptyDrop.dataset.groupEmptyDrop = '1';
        emptyDrop.textContent = 'Drop tests here or select cards to move into this group.';

        panel.append(grid, emptyDrop);
        section.append(headRow, panel);
        upgradeSectionHeaderToCollapsible(section);

        const ungroupedSection = getGroupSections().find((s) => s.dataset.isUngrouped === '1');
        if (normalized !== '' && ungroupedSection) {
            groupsContainer.insertBefore(section, ungroupedSection);
        } else {
            groupsContainer.appendChild(section);
        }

        getGroupSections().forEach((s) => upgradeSectionHeaderToCollapsible(s));
        return section;
    };

    const cleanupEmptySections = () => {
        for (const section of getGroupSections()) {
            const name = section.dataset.groupName || '';
            const cards = getGridCards(getGroupGrid(section));
            if (cards.length === 0 && !(state.manageMode && name && state.sessionEmptyGroups.has(name))) {
                section.remove();
            }
        }
    };

    const getOrderedCategoryNames = () =>
        getGroupSections()
            .filter((s) => s.dataset.isUngrouped !== '1')
            .map((s) => s.dataset.groupName || '')
            .filter(Boolean);

    const updateDatalistAndBulkOptions = () => {
        const categories = getOrderedCategoryNames();

        if (categoriesDatalist) {
            categoriesDatalist.replaceChildren(
                ...categories.map((cat) => {
                    const opt = document.createElement('option');
                    opt.value = cat;
                    return opt;
                }),
            );
        }

        if (bulkGroupSelect) {
            const prevValue = bulkGroupSelect.value;
            const opts = [];
            for (const cat of categories) {
                const o = document.createElement('option');
                o.value = `cat:${cat}`;
                o.textContent = cat;
                opts.push(o);
            }
            const ungroupedOpt = document.createElement('option');
            ungroupedOpt.value = '__ungrouped__';
            ungroupedOpt.textContent = 'Other practice tests (ungrouped)';
            opts.push(ungroupedOpt);

            const createOpt = document.createElement('option');
            createOpt.value = '__new__';
            createOpt.textContent = '+ Create new group...';
            opts.push(createOpt);

            bulkGroupSelect.replaceChildren(...opts);
            if ([...bulkGroupSelect.options].some((o) => o.value === prevValue)) {
                bulkGroupSelect.value = prevValue;
            }
            if (bulkNewGroupInput) {
                bulkNewGroupInput.hidden = bulkGroupSelect.value !== '__new__';
            }
        }

        if (sortScopeSelect) {
            const prevScope = sortScopeSelect.value;
            const groups = getGroupSections()
                .filter((section) => getGridCards(getGroupGrid(section)).length > 0)
                .map((section) => {
                    const key = section.dataset.groupKey || '';
                    return {
                        key,
                        label: section.dataset.isUngrouped === '1'
                            ? (section.querySelector('.library-group-title')?.textContent || 'Other practice tests')
                            : (section.dataset.groupName || key),
                    };
                });

            const scopeOptions = buildSortScopeOptions({
                featuredCount: getGridCards(featuredGrid).length,
                groups,
            });
            const opts = scopeOptions.map(({ value, label }) => {
                const opt = document.createElement('option');
                opt.value = value;
                opt.textContent = label;
                return opt;
            });

            sortScopeSelect.replaceChildren(...opts);
            sortScopeSelect.value = scopeOptions.some((o) => o.value === prevScope)
                ? prevScope
                : 'all_groups';
        }
    };

    const createFilterPill = ({ datasetKey, key, label, active }) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `library-filter-pill${active ? ' is-active' : ''}`;
        btn.dataset[datasetKey] = key;
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
        btn.textContent = label;
        return btn;
    };

    const normalizeActiveFilters = (meta) => {
        const validCategories = meta.categories.map((cat) => `category:${cat}`);
        if (state.activeFilter !== 'all' && !validCategories.includes(state.activeFilter)) {
            state.activeFilter = 'all';
        }
        if (state.activeFormat !== 'all' && (meta.formats.length <= 1 || !meta.formats.includes(state.activeFormat))) {
            state.activeFormat = 'all';
        }
    };

    const renderFilterPills = (meta) => {
        if (!filterWrap) return;
        const canViewAny = meta.publicCount > 0 || viewerCanSeePrivate;
        const showGroupPills = !state.manageMode && meta.categories.length > 0 && canViewAny;
        const showFormatPills = !state.manageMode && meta.formats.length > 1 && canViewAny;

        filterWrap.hidden = !showGroupPills && !showFormatPills;
        if (expandAllBtn) {
            expandAllBtn.hidden = !showGroupPills || state.activeFilter !== 'all' || state.activeFormat !== 'all';
        }

        if (filterBar) {
            filterBar.hidden = !showGroupPills;
            if (showGroupPills) {
                const groupPills = [
                    { key: 'all', label: 'All' },
                    ...meta.categories.map((category) => ({ key: `category:${category}`, label: category })),
                ];
                filterBar.replaceChildren(
                    ...groupPills.map((pill) =>
                        createFilterPill({
                            datasetKey: 'filterKey',
                            key: pill.key,
                            label: pill.label,
                            active: state.activeFilter === pill.key,
                        }),
                    ),
                );
            }
        }

        if (formatFilterBar) {
            formatFilterBar.hidden = !showFormatPills;
            if (showFormatPills) {
                const labelEl = document.createElement('span');
                labelEl.className = 'library-filter-label';
                labelEl.setAttribute('aria-hidden', 'true');
                labelEl.textContent = 'Format';

                const formatPills = [
                    { key: 'all', label: 'All formats' },
                    ...meta.formats.map((formatKey) => ({
                        key: formatKey,
                        label: TEST_FORMAT_LABELS[formatKey] || formatKey,
                    })),
                ];

                formatFilterBar.replaceChildren(
                    labelEl,
                    ...formatPills.map((pill) =>
                        createFilterPill({
                            datasetKey: 'formatFilter',
                            key: pill.key,
                            label: pill.label,
                            active: state.activeFormat === pill.key,
                        }),
                    ),
                );
            }
        }
    };

    const syncBulkBar = () => {
        if (!bulkBar) return;
        const activeIds = new Set(getGroupCards().map((c) => Number(c.dataset.testId)));
        for (const id of [...state.selectedIds]) {
            if (!activeIds.has(id)) state.selectedIds.delete(id);
        }

        const count = state.selectedIds.size;
        bulkBar.hidden = !state.manageMode || count === 0;
        if (bulkCountEl) {
            bulkCountEl.textContent = `${count} selected`;
        }

        for (const card of getAllCards()) {
            const checkbox = card.querySelector('.library-card-select');
            if (checkbox) {
                checkbox.checked = state.selectedIds.has(Number(card.dataset.testId));
            }
        }
    };

    const syncAdminCardControls = () => {
        const groupCards = getGroupCards();
        const canReorderNow = state.manageMode && state.manageVisibility === 'all';
        const grids = [featuredGrid, ...getGroupSections().map(getGroupGrid)].filter(Boolean);

        grids.forEach((targetGrid) => {
            const gridCards = getGridCards(targetGrid);
            gridCards.forEach((card, index) => {
                card.draggable = canReorderNow;
                const bar = card.querySelector('.library-card-admin-bar');
                if (bar) bar.hidden = !state.manageMode;

                const posEl = card.querySelector('.library-pos-badge');
                if (posEl) posEl.textContent = `#${index + 1}`;

                const upBtn = card.querySelector('[data-action="move-up"]');
                const downBtn = card.querySelector('[data-action="move-down"]');
                if (upBtn) upBtn.disabled = !canReorderNow || index === 0 || state.savingOrder;
                if (downBtn) downBtn.disabled = !canReorderNow || index === gridCards.length - 1 || state.savingOrder;

                const dragHandle = card.querySelector('.library-drag-handle');
                if (dragHandle) dragHandle.hidden = !canReorderNow;
            });
        });

        const meta = collectFilterMetadata(groupCards.map(cardToItem));
        if (manageToggleBtn) {
            manageToggleBtn.setAttribute('aria-pressed', state.manageMode ? 'true' : 'false');
            manageToggleBtn.classList.toggle('is-active', state.manageMode);
            const label = manageToggleBtn.querySelector('[data-manage-label]');
            if (label) {
                label.textContent = state.manageMode
                    ? 'Done managing'
                    : meta.hiddenCount > 0
                        ? `Manage Library (${meta.hiddenCount} hidden)`
                        : 'Manage Library';
            }
        }

        if (manageToolbar) {
            manageToolbar.hidden = !state.manageMode;
            if (manageCountsEl) {
                manageCountsEl.textContent = `${meta.publicCount} public · ${meta.hiddenCount} hidden`;
            }
            if (sortMenuBtn) {
                sortMenuBtn.disabled = state.savingOrder;
            }
            manageToolbar.querySelectorAll('[data-manage-visibility]').forEach((btn) => {
                const active = btn.dataset.manageVisibility === state.manageVisibility;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        }

        syncBulkBar();
    };

    const syncAccordionHeaderState = (section, visibleCards) => {
        const key = section.dataset.groupKey || '';
        const isUngrouped = section.dataset.isUngrouped === '1';
        const toggleBtn = section.querySelector('[data-group-toggle]');
        const panel = section.querySelector('.library-group-panel');
        const emptyDrop = section.querySelector('[data-group-empty-drop]');
        const allSections = getGroupSections();
        const hasNamedGroups = allSections.some((s) => !s.hidden && s.dataset.isUngrouped !== '1')
            || (state.manageMode && state.sessionEmptyGroups.size > 0);

        const titleEl = section.querySelector('.library-group-title');
        if (titleEl && isUngrouped) {
            titleEl.textContent = hasNamedGroups
                ? 'Other practice tests'
                : (featuredSection && !featuredSection.hidden ? 'More practice tests' : 'Available tests');
        }

        const badgesEl = section.querySelector('.library-group-badges');
        if (badgesEl) {
            badgesEl.replaceChildren();
            const visibleCount = visibleCards.length;
            if (!state.manageMode) {
                const stats = summarizeGroupCounts(visibleCards.map(cardToItem));
                if (stats.completed > 0) {
                    const p = document.createElement('span');
                    p.className = 'library-group-progress';
                    p.textContent = `${stats.completed}/${visibleCount} completed`;
                    badgesEl.appendChild(p);
                }
                if (stats.inProgress > 0) {
                    const ip = document.createElement('span');
                    ip.className = 'library-group-progress is-active';
                    ip.textContent = `${stats.inProgress} in progress`;
                    badgesEl.appendChild(ip);
                }
            } else {
                const stats = summarizeGroupCounts(getGridCards(getGroupGrid(section)).map(cardToItem));
                const p = document.createElement('span');
                p.className = 'library-group-progress';
                p.textContent = `${stats.publicCount} public · ${stats.hiddenCount} hidden`;
                badgesEl.appendChild(p);
            }
            const countSpan = document.createElement('span');
            countSpan.className = 'library-count';
            countSpan.dataset.groupCount = '1';
            countSpan.textContent = pluralizeTests(visibleCount);
            badgesEl.appendChild(countSpan);
        } else {
            const countEl = section.querySelector('[data-group-count]');
            if (countEl) countEl.textContent = pluralizeTests(visibleCards.length);
        }

        if (emptyDrop) {
            emptyDrop.hidden = !(state.manageMode && getGridCards(getGroupGrid(section)).length === 0);
        }

        if (toggleBtn && panel) {
            const expanded = resolveAccordionExpanded({
                manageMode: state.manageMode,
                activeFilter: state.activeFilter,
                activeFormat: state.activeFormat,
                prefs: state.accordionPrefs,
                key,
                defaultOpen: section.dataset.defaultOpen === '1',
            });
            toggleBtn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            panel.hidden = !expanded;
        }
    };

    const applyViewState = () => {
        cleanupEmptySections();
        const meta = collectFilterMetadata(getGroupCards().map(cardToItem), { includePrivate: viewerCanSeePrivate });
        normalizeActiveFilters(meta);

        const filterOpts = {
            filter: state.activeFilter,
            format: state.activeFormat,
            manageMode: state.manageMode,
            manageVisibility: state.manageVisibility,
            viewerCanSeePrivate,
        };

        let featuredVisibleCount = 0;
        for (const card of getGridCards(featuredGrid)) {
            const visible = matchesLibraryFilter(cardToItem(card), filterOpts);
            card.hidden = !visible;
            if (visible) featuredVisibleCount += 1;
        }

        if (featuredSection) {
            featuredSection.hidden = featuredVisibleCount === 0 && !state.manageMode;
        }
        if (featuredCountEl) {
            featuredCountEl.textContent = pluralizeTests(featuredVisibleCount);
        }

        let groupVisibleTotal = 0;
        const sections = getGroupSections();
        for (const section of sections) {
            const grid = getGroupGrid(section);
            const cards = getGridCards(grid);
            const visibleCards = [];
            for (const card of cards) {
                const visible = matchesLibraryFilter(cardToItem(card), filterOpts);
                card.hidden = !visible;
                if (visible) visibleCards.push(card);
            }
            const name = section.dataset.groupName || '';
            const isEmptySessionGroup = state.manageMode && name && state.sessionEmptyGroups.has(name);
            const matchesFilter = state.activeFilter === 'all'
                || (state.activeFilter.startsWith('category:') && name === state.activeFilter.slice('category:'.length));
            const showSection = isEmptySessionGroup || (visibleCards.length > 0 && matchesFilter);

            section.hidden = !showSection;
            if (showSection) {
                groupVisibleTotal += visibleCards.length;
                syncAccordionHeaderState(section, visibleCards);
            }
        }

        if (expandAllBtn) {
            const visibleCollapsibles = sections.filter((s) => !s.hidden && s.querySelector('[data-group-toggle]'));
            const allExpanded = visibleCollapsibles.length > 0
                && visibleCollapsibles.every((s) => s.querySelector('[data-group-toggle]')?.getAttribute('aria-expanded') === 'true');
            expandAllBtn.textContent = allExpanded ? 'Collapse all' : 'Expand all';
        }

        const totalVisible = featuredVisibleCount + groupVisibleTotal;
        if (filterEmptyEl) {
            const hasVisibleCandidates = state.manageMode || meta.publicCount > 0 || viewerCanSeePrivate;
            filterEmptyEl.hidden = totalVisible > 0 || !hasVisibleCandidates;
        }
        if (hiddenEmptyNote) {
            hiddenEmptyNote.hidden = state.manageMode || viewerCanSeePrivate || meta.publicCount > 0 || meta.hiddenCount === 0;
        }

        updateDatalistAndBulkOptions();
        renderFilterPills(meta);
        syncAdminCardControls();
    };

    const syncCardVisuals = (card, data) => {
        card.dataset.title = data.title ?? card.dataset.title ?? '';
        card.dataset.description = data.description ?? '';
        card.dataset.testType = data.test_type ?? card.dataset.testType ?? '';
        card.dataset.category = data.library_category ?? '';
        card.dataset.isFeatured = data.is_featured ? '1' : '0';
        card.dataset.isPublic = data.is_public ? '1' : '0';
        if (data.can_edit_test_type !== undefined) {
            card.dataset.canEditTestType = data.can_edit_test_type ? '1' : '0';
            card.dataset.testTypeLockReason = data.test_type_lock_reason || '';
        }

        card.classList.toggle('is-featured', Boolean(data.is_featured));
        card.classList.toggle('is-hidden-test', !data.is_public);

        const titleEl = card.querySelector('.card-title');
        if (titleEl && data.title !== undefined) titleEl.textContent = data.title || '';

        const descEl = card.querySelector('.test-card-desc');
        if (descEl && data.description !== undefined) {
            const text = (data.description || '').trim();
            descEl.textContent = text
                ? (text.length > 140 ? `${text.slice(0, 137)}...` : text)
                : 'Complete a scored digital SAT practice session and review your results afterward.';
        }

        const typeEl = card.querySelector('.type-tag');
        if (typeEl && data.test_type_label) {
            typeEl.textContent = data.test_type_label;
        }

        const badgesRow = card.querySelector('.library-card-badges');
        if (badgesRow) {
            badgesRow.replaceChildren();
            if (data.is_featured) {
                const featuredPill = document.createElement('span');
                featuredPill.className = 'library-pill library-pill--featured';
                featuredPill.textContent = 'Featured';
                badgesRow.appendChild(featuredPill);
            }
            if (data.library_category) {
                const catPill = document.createElement('span');
                catPill.className = 'library-pill library-pill--category';
                catPill.textContent = data.library_category;
                badgesRow.appendChild(catPill);
            }
            if (!data.is_public) {
                const hiddenPill = document.createElement('span');
                hiddenPill.className = 'library-pill library-pill--hidden';
                hiddenPill.textContent = 'Hidden';
                badgesRow.appendChild(hiddenPill);
            }
            badgesRow.hidden = badgesRow.children.length === 0;
        }

        const featureBtn = card.querySelector('[data-action="toggle-featured"]');
        if (featureBtn) {
            featureBtn.setAttribute('aria-pressed', data.is_featured ? 'true' : 'false');
            featureBtn.classList.toggle('is-active', Boolean(data.is_featured));
            featureBtn.textContent = data.is_featured ? 'Featured' : 'Feature';
        }

        const publicBtn = card.querySelector('[data-action="toggle-public"]');
        if (publicBtn) {
            publicBtn.setAttribute('aria-pressed', data.is_public ? 'true' : 'false');
            publicBtn.textContent = data.is_public ? 'Hide' : 'Show';
            publicBtn.setAttribute(
                'aria-label',
                data.is_public ? `Hide ${card.dataset.title} from public` : `Show ${card.dataset.title} to public`,
            );
        }
    };

    const cloneCardAsFeatured = (sourceCard) => {
        const clone = sourceCard.cloneNode(true);
        const testId = Number(sourceCard.dataset.testId);
        const titleDomId = `test-card-featured-${testId}-title`;
        clone.dataset.cardSlot = 'featured';
        clone.setAttribute('aria-labelledby', titleDomId);
        const titleEl = clone.querySelector('.card-title');
        if (titleEl) titleEl.id = titleDomId;
        return clone;
    };

    const syncTestAcrossSlots = (testId, data, featuredInsertIndex = null) => {
        const cards = findCardsForTest(testId);
        const groupCard = cards.find((c) => c.dataset.cardSlot !== 'featured') || cards[0];
        if (!groupCard) return;

        const targetCategory = (data.library_category ?? groupCard.dataset.category ?? '').trim();
        const targetGroupSection = ensureGroupSection(targetCategory);
        const targetGroupGrid = getGroupGrid(targetGroupSection);
        if (targetGroupGrid && groupCard.parentElement !== targetGroupGrid) {
            targetGroupGrid.appendChild(groupCard);
        }
        if (targetCategory) state.sessionEmptyGroups.delete(targetCategory);

        cards.forEach((c) => syncCardVisuals(c, data));

        if (featuredGrid) {
            let featuredCard = cards.find((c) => c.dataset.cardSlot === 'featured');
            if (data.is_featured) {
                if (!featuredCard) {
                    featuredCard = cloneCardAsFeatured(groupCard);
                    if (featuredInsertIndex !== null && featuredInsertIndex < featuredGrid.children.length) {
                        featuredGrid.insertBefore(featuredCard, featuredGrid.children[featuredInsertIndex]);
                    } else {
                        featuredGrid.appendChild(featuredCard);
                    }
                }
                syncCardVisuals(featuredCard, data);
            } else if (featuredCard) {
                featuredCard.remove();
            }
        }
    };

    const closeSortMenu = () => {
        if (!sortMenu || !sortMenuBtn) return;
        sortMenu.hidden = true;
        sortMenuBtn.setAttribute('aria-expanded', 'false');
    };

    const clearSortUndo = () => {
        state.undoSortSnapshot = null;
        if (sortUndoBar) sortUndoBar.hidden = true;
    };

    const postReorder = async (scope, payloadIds) => {
        const response = await fetch(reorderUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({ scope, test_ids: payloadIds }),
        });

        if (!response.ok) {
            throw new Error('Could not save the updated test order.');
        }
    };

    const persistOrder = async (targetGrid, previousGridOrder, nextGridOrder, scope) => {
        clearError();
        clearSortUndo();
        restoreGridOrder(targetGrid, nextGridOrder);
        state.savingOrder = true;
        syncAdminCardControls();

        const payloadIds = scope === 'featured' ? getGridOrderedIds(featuredGrid) : getCombinedGroupOrderedIds();

        try {
            await postReorder(scope, payloadIds);
            announce('Test library order saved.');
        } catch (error) {
            restoreGridOrder(targetGrid, previousGridOrder);
            showError(error instanceof Error ? error.message : 'Could not save the updated test order.');
        } finally {
            state.savingOrder = false;
            syncAdminCardControls();
        }
    };

    const postBulk = async (payload) => {
        const response = await fetch(bulkUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(payload),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const validationErrors = data.errors ? Object.values(data.errors).flat() : [];
            throw new Error(validationErrors[0] || data.message || 'Could not save group update.');
        }
        clearSortUndo();
        return data;
    };

    const patchMetadata = async (testId, payload) => {
        const url = updateUrlTemplate.replace('__TEST_ID__', String(testId));
        const response = await fetch(url, {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(payload),
        });

        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const validationErrors = data.errors ? Object.values(data.errors).flat() : [];
            const error = new Error(validationErrors[0] || data.message || 'Could not update test settings.');
            error.errors = data.errors || {};
            throw error;
        }

        clearSortUndo();
        return data.data;
    };

    const renderManageGroupsModalList = () => {
        if (!manageGroupsList) return;
        const categories = getOrderedCategoryNames();

        if (categories.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'library-edit-hint';
            empty.textContent = 'No custom groups yet. Create one above to start organizing tests.';
            manageGroupsList.replaceChildren(empty);
            return;
        }

        const rows = categories.map((cat, idx) => {
            const section = getGroupSections().find((s) => s.dataset.groupName === cat);
            const count = section ? getGridCards(getGroupGrid(section)).length : 0;

            const row = document.createElement('div');
            row.className = 'library-group-modal-row';
            row.dataset.groupName = cat;

            const info = document.createElement('div');
            info.className = 'library-group-modal-row__info';

            if (state.renamingGroup === cat) {
                const input = document.createElement('input');
                input.type = 'text';
                input.maxLength = 80;
                input.value = cat;
                input.className = 'library-group-rename-input';
                input.dataset.renameInput = cat;
                input.setAttribute('aria-label', `Rename group ${cat}`);
                info.appendChild(input);
            } else {
                const nameSpan = document.createElement('span');
                nameSpan.className = 'library-group-modal-row__name';
                nameSpan.textContent = cat;
                const countSpan = document.createElement('span');
                countSpan.className = 'library-count';
                countSpan.textContent = pluralizeTests(count);
                info.append(nameSpan, countSpan);
            }

            const actions = document.createElement('div');
            actions.className = 'library-group-modal-row__actions';

            if (state.renamingGroup === cat) {
                const saveBtn = document.createElement('button');
                saveBtn.type = 'button';
                saveBtn.className = 'library-admin-btn library-admin-btn--brand';
                saveBtn.dataset.groupModalAction = 'save-rename';
                saveBtn.textContent = 'Save';

                const cancelBtn = document.createElement('button');
                cancelBtn.type = 'button';
                cancelBtn.className = 'library-admin-btn';
                cancelBtn.dataset.groupModalAction = 'cancel-rename';
                cancelBtn.textContent = 'Cancel';

                actions.append(saveBtn, cancelBtn);
            } else {
                const upBtn = document.createElement('button');
                upBtn.type = 'button';
                upBtn.className = 'library-admin-btn';
                upBtn.dataset.groupModalAction = 'move-up';
                upBtn.disabled = idx === 0;
                upBtn.setAttribute('aria-label', `Move ${cat} up`);
                upBtn.innerHTML = '&uarr;';

                const downBtn = document.createElement('button');
                downBtn.type = 'button';
                downBtn.className = 'library-admin-btn';
                downBtn.dataset.groupModalAction = 'move-down';
                downBtn.disabled = idx === categories.length - 1;
                downBtn.setAttribute('aria-label', `Move ${cat} down`);
                downBtn.innerHTML = '&darr;';

                const renameBtn = document.createElement('button');
                renameBtn.type = 'button';
                renameBtn.className = 'library-admin-btn';
                renameBtn.dataset.groupModalAction = 'start-rename';
                renameBtn.textContent = 'Rename';

                const ungroupBtn = document.createElement('button');
                ungroupBtn.type = 'button';
                ungroupBtn.className = 'library-admin-btn library-admin-btn--danger';
                ungroupBtn.dataset.groupModalAction = 'ungroup';
                ungroupBtn.textContent = 'Ungroup';

                actions.append(upBtn, downBtn, renameBtn, ungroupBtn);
            }

            row.append(info, actions);
            return row;
        });

        manageGroupsList.replaceChildren(...rows);
    };

    const showModal = (modalEl, backdropEl, contentEl, focusEl) => {
        if (!modalEl || !backdropEl || !contentEl) return;
        modalEl.classList.add('show');
        window.setTimeout(() => {
            backdropEl.classList.add('is-visible');
            contentEl.classList.add('is-visible');
            focusEl?.focus();
        }, 10);
    };

    const hideModal = (modalEl, backdropEl, contentEl, afterClose) => {
        if (!modalEl || !backdropEl || !contentEl) return;
        backdropEl.classList.remove('is-visible');
        contentEl.classList.remove('is-visible');
        window.setTimeout(() => {
            modalEl.classList.remove('show');
            afterClose?.();
        }, 200);
    };

    const clearModalErrors = () => {
        if (modalErrors) {
            modalErrors.textContent = '';
            modalErrors.hidden = true;
        }
        [titleInput, descInput, categoryInput, typeSelect].forEach((el) => {
            el?.removeAttribute('aria-invalid');
        });
    };

    const closeEditModal = () =>
        hideModal(modal, modalBackdrop, modalContent, () => {
            state.editingTestId = null;
            state.lastEditTrigger?.focus();
            state.lastEditTrigger = null;
        });

    const openEditModal = (card, trigger) => {
        clearModalErrors();
        updateDatalistAndBulkOptions();

        state.editingTestId = Number(card.dataset.testId);
        state.lastEditTrigger = trigger;

        if (titleInput) titleInput.value = card.dataset.title || '';
        if (descInput) descInput.value = card.dataset.description || '';
        if (categoryInput) categoryInput.value = card.dataset.category || '';
        if (publicInput) publicInput.checked = card.dataset.isPublic === '1';
        if (featuredInput) featuredInput.checked = card.dataset.isFeatured === '1';

        const canEditType = card.dataset.canEditTestType === '1';
        if (typeSelect) {
            typeSelect.value = card.dataset.testType || 'full_length';
            typeSelect.disabled = !canEditType;
        }
        if (typeHint) {
            typeHint.textContent = canEditType
                ? 'Changing test type validates the test structure immediately.'
                : (card.dataset.testTypeLockReason || 'Locked because existing usage references this test.');
        }

        showModal(modal, modalBackdrop, modalContent, titleInput);
    };

    const closeGroupsModal = () =>
        hideModal(groupsModal, groupsModalBackdrop, groupsModalContent, () => {
            state.renamingGroup = null;
            state.lastGroupsTrigger?.focus();
            state.lastGroupsTrigger = null;
        });

    const openGroupsModal = (trigger) => {
        if (groupsModalErrors) {
            groupsModalErrors.textContent = '';
            groupsModalErrors.hidden = true;
        }
        state.renamingGroup = null;
        state.lastGroupsTrigger = trigger;
        renderManageGroupsModalList();
        showModal(groupsModal, groupsModalBackdrop, groupsModalContent, newGroupNameInput);
    };

    filterBar?.addEventListener('click', (event) => {
        const pill = event.target.closest('[data-filter-key]');
        if (!pill) return;
        state.activeFilter = pill.dataset.filterKey || 'all';
        applyViewState();
    });

    formatFilterBar?.addEventListener('click', (event) => {
        const pill = event.target.closest('[data-format-filter]');
        if (!pill) return;
        state.activeFormat = pill.dataset.formatFilter || 'all';
        applyViewState();
    });

    resetFiltersBtn?.addEventListener('click', () => {
        state.activeFilter = 'all';
        state.activeFormat = 'all';
        applyViewState();
        announce('Filters cleared.');
    });

    expandAllBtn?.addEventListener('click', () => {
        const visibleCollapsibles = getGroupSections().filter((s) => !s.hidden && s.querySelector('[data-group-toggle]'));
        const allExpanded = visibleCollapsibles.length > 0
            && visibleCollapsibles.every((s) => s.querySelector('[data-group-toggle]')?.getAttribute('aria-expanded') === 'true');
        const targetOpen = !allExpanded;
        for (const section of visibleCollapsibles) {
            const key = section.dataset.groupKey || '';
            if (key) state.accordionPrefs[key] = targetOpen;
        }
        writeAccordionStorage(storageKey, state.accordionPrefs);
        applyViewState();
    });

    groupsContainer?.addEventListener('click', (event) => {
        const toggleBtn = event.target.closest('[data-group-toggle]');
        if (!toggleBtn || state.manageMode || state.activeFilter !== 'all' || state.activeFormat !== 'all') return;
        const section = toggleBtn.closest('[data-group-section]');
        const panel = section?.querySelector('.library-group-panel');
        if (!section || !panel) return;
        const key = section.dataset.groupKey || '';
        const nextOpen = toggleBtn.getAttribute('aria-expanded') !== 'true';
        state.accordionPrefs[key] = nextOpen;
        writeAccordionStorage(storageKey, state.accordionPrefs);
        applyViewState();
    });

    if (isAdmin) {
        manageToggleBtn?.addEventListener('click', () => {
            clearError();
            state.manageMode = !state.manageMode;
            if (!state.manageMode) {
                state.manageVisibility = 'all';
                state.selectedIds.clear();
                closeSortMenu();
                clearSortUndo();
            }
            applyViewState();
            announce(state.manageMode ? 'Library management mode enabled.' : 'Library management mode closed.');
        });

        manageToolbar?.addEventListener('click', (event) => {
            const btn = event.target.closest('[data-manage-visibility]');
            if (!btn) return;
            state.manageVisibility = btn.dataset.manageVisibility || 'all';
            applyViewState();
        });

        const applyQuickSort = async (sortBy) => {
            if (state.savingOrder || !sortBy) return;
            clearError();

            const scopeChoice = sortScopeSelect?.value || 'all_groups';
            const reorderScope = scopeChoice === 'featured' ? 'featured' : 'library';
            let targetGrids = [];
            let scopeLabel = 'All groups';

            if (reorderScope === 'featured') {
                if (featuredGrid) targetGrids = [featuredGrid];
                scopeLabel = 'Featured tests';
            } else if (scopeChoice !== 'all_groups') {
                const match = getGroupSections().find((s) => s.dataset.groupKey === scopeChoice);
                const grid = getGroupGrid(match);
                if (grid) targetGrids = [grid];
                scopeLabel = match?.dataset.groupName || 'Other practice tests';
            } else {
                targetGrids = getGroupSections().map(getGroupGrid).filter(Boolean);
            }

            if (targetGrids.length === 0) {
                closeSortMenu();
                return;
            }

            const preSectionsSnapshot = (reorderScope === 'featured'
                ? [featuredGrid]
                : getGroupSections().map(getGroupGrid)
            ).filter(Boolean).map((grid) => ({
                grid,
                ids: getGridOrderedIds(grid),
            }));
            const prePayloadIds = reorderScope === 'featured'
                ? getGridOrderedIds(featuredGrid)
                : getCombinedGroupOrderedIds();

            let changed = false;
            for (const grid of targetGrids) {
                const prevIds = getGridOrderedIds(grid);
                const sortedIds = sortLibraryItems(getGridCards(grid).map(cardToItem), sortBy);
                if (!ordersEqual(prevIds, sortedIds)) {
                    changed = true;
                }
                restoreGridOrder(grid, sortedIds);
            }

            closeSortMenu();
            if (!changed) {
                announce(`${scopeLabel} already sorted by ${SORT_OPTION_LABELS[sortBy] || sortBy}.`);
                return;
            }

            const nextPayloadIds = reorderScope === 'featured'
                ? getGridOrderedIds(featuredGrid)
                : getCombinedGroupOrderedIds();

            state.savingOrder = true;
            syncAdminCardControls();

            try {
                await postReorder(reorderScope, nextPayloadIds);
                state.undoSortSnapshot = {
                    scope: reorderScope,
                    sections: preSectionsSnapshot,
                    payloadIds: prePayloadIds,
                };
                const summary = `Sorted ${scopeLabel} by ${SORT_OPTION_LABELS[sortBy] || sortBy}.`;
                if (sortUndoText) sortUndoText.textContent = summary;
                if (sortUndoBar) sortUndoBar.hidden = false;
                announce(summary);
            } catch (error) {
                for (const snap of preSectionsSnapshot) {
                    restoreGridOrder(snap.grid, snap.ids);
                }
                showError(error instanceof Error ? error.message : 'Could not save the sorted test order.');
            } finally {
                state.savingOrder = false;
                syncAdminCardControls();
            }
        };

        sortMenuBtn?.addEventListener('click', (event) => {
            event.stopPropagation();
            if (!sortMenu || state.savingOrder) return;
            const willOpen = sortMenu.hidden;
            sortMenu.hidden = !willOpen;
            sortMenuBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        });

        sortMenu?.addEventListener('click', (event) => {
            const optionBtn = event.target.closest('[data-sort-by]');
            if (!optionBtn) return;
            applyQuickSort(optionBtn.dataset.sortBy || '');
        });

        sortUndoDismissBtn?.addEventListener('click', clearSortUndo);

        sortUndoBtn?.addEventListener('click', async () => {
            const snap = state.undoSortSnapshot;
            if (!snap || state.savingOrder) return;
            clearError();

            const postSortSections = snap.sections.map((s) => ({
                grid: s.grid,
                ids: getGridOrderedIds(s.grid),
            }));
            for (const s of snap.sections) {
                restoreGridOrder(s.grid, s.ids);
            }

            state.savingOrder = true;
            syncAdminCardControls();

            try {
                await postReorder(snap.scope, snap.payloadIds);
                clearSortUndo();
                announce('Restored previous manual test order.');
            } catch (error) {
                for (const s of postSortSections) {
                    restoreGridOrder(s.grid, s.ids);
                }
                showError(error instanceof Error ? error.message : 'Could not undo sort.');
            } finally {
                state.savingOrder = false;
                syncAdminCardControls();
            }
        });

        document.addEventListener('click', (event) => {
            if (sortMenu && !sortMenu.hidden && !event.target.closest('.library-sort-wrap')) {
                closeSortMenu();
            }
        });

        bulkClearBtn?.addEventListener('click', () => {
            state.selectedIds.clear();
            syncBulkBar();
        });

        bulkGroupSelect?.addEventListener('change', () => {
            if (bulkNewGroupInput) {
                bulkNewGroupInput.hidden = bulkGroupSelect.value !== '__new__';
                if (!bulkNewGroupInput.hidden) bulkNewGroupInput.focus();
            }
        });

        const runBulkCardMutation = async (payload, applyLocal) => {
            clearError();
            try {
                await postBulk(payload);
                applyLocal();
                applyViewState();
                announce('Bulk library update saved.');
            } catch (error) {
                showError(error instanceof Error ? error.message : 'Bulk update failed.');
            }
        };

        bulkMoveBtn?.addEventListener('click', async () => {
            if (state.selectedIds.size === 0 || !bulkGroupSelect) return;
            const choice = bulkGroupSelect.value;
            let targetCategory = null;
            if (choice === '__new__') {
                const name = (bulkNewGroupInput?.value || '').trim();
                if (!name) {
                    bulkNewGroupInput?.focus();
                    showError('Enter a new group name before moving tests.');
                    return;
                }
                targetCategory = name;
            } else if (choice.startsWith('cat:')) {
                targetCategory = choice.slice('cat:'.length);
            }

            const ids = [...state.selectedIds];
            await runBulkCardMutation(
                { action: 'set_category', test_ids: ids, library_category: targetCategory },
                () => {
                    for (const id of ids) {
                        syncTestAcrossSlots(id, {
                            library_category: targetCategory || '',
                            is_featured: findCardsForTest(id)[0]?.dataset.isFeatured === '1',
                            is_public: findCardsForTest(id)[0]?.dataset.isPublic === '1',
                        });
                    }
                    if (bulkNewGroupInput) bulkNewGroupInput.value = '';
                    state.selectedIds.clear();
                },
            );
        });

        bulkBar?.addEventListener('click', async (event) => {
            const btn = event.target.closest('[data-bulk-action]');
            if (!btn || state.selectedIds.size === 0) return;
            const actionName = btn.dataset.bulkAction;
            const ids = [...state.selectedIds];

            if (actionName === 'feature' || actionName === 'unfeature') {
                const value = actionName === 'feature';
                await runBulkCardMutation({ action: 'set_featured', test_ids: ids, value }, () => {
                    for (const id of ids) {
                        const base = findCardsForTest(id)[0];
                        syncTestAcrossSlots(id, {
                            is_featured: value,
                            is_public: base?.dataset.isPublic === '1',
                            library_category: base?.dataset.category || '',
                        });
                    }
                });
            } else if (actionName === 'show' || actionName === 'hide') {
                const value = actionName === 'show';
                await runBulkCardMutation({ action: 'set_public', test_ids: ids, value }, () => {
                    for (const id of ids) {
                        const base = findCardsForTest(id)[0];
                        syncTestAcrossSlots(id, {
                            is_public: value,
                            is_featured: base?.dataset.isFeatured === '1',
                            library_category: base?.dataset.category || '',
                        });
                    }
                });
            }
        });

        openGroupsModalBtn?.addEventListener('click', () => openGroupsModal(openGroupsModalBtn));
        groupsModalCloseBtn?.addEventListener('click', closeGroupsModal);
        groupsModalBackdrop?.addEventListener('click', closeGroupsModal);

        createGroupForm?.addEventListener('submit', (event) => {
            event.preventDefault();
            const name = (newGroupNameInput?.value || '').trim();
            if (!name) {
                newGroupNameInput?.focus();
                return;
            }
            if (groupsModalErrors) {
                groupsModalErrors.hidden = true;
                groupsModalErrors.textContent = '';
            }
            state.sessionEmptyGroups.add(name);
            ensureGroupSection(name);
            if (newGroupNameInput) newGroupNameInput.value = '';
            applyViewState();
            renderManageGroupsModalList();
            announce(`Group ${name} added. Drag or move tests into it.`);
        });

        manageGroupsList?.addEventListener('click', async (event) => {
            const btn = event.target.closest('[data-group-modal-action]');
            if (!btn) return;
            const row = btn.closest('.library-group-modal-row');
            const groupName = row?.dataset.groupName || '';
            const action = btn.dataset.groupModalAction;

            if (action === 'start-rename') {
                state.renamingGroup = groupName;
                renderManageGroupsModalList();
                manageGroupsList.querySelector('[data-rename-input]')?.focus();
                return;
            }

            if (action === 'cancel-rename') {
                state.renamingGroup = null;
                renderManageGroupsModalList();
                return;
            }

            if (action === 'save-rename') {
                const input = row?.querySelector('[data-rename-input]');
                const nextName = (input?.value || '').trim();
                if (!nextName) {
                    input?.focus();
                    return;
                }
                if (nextName === groupName) {
                    state.renamingGroup = null;
                    renderManageGroupsModalList();
                    return;
                }
                try {
                    const section = getGroupSections().find((s) => s.dataset.groupName === groupName);
                    const hasPersistedCards = section && getGridCards(getGroupGrid(section)).length > 0;
                    if (hasPersistedCards) {
                        await postBulk({ action: 'rename_group', from_category: groupName, to_category: nextName });
                    }
                    if (state.sessionEmptyGroups.has(groupName)) {
                        state.sessionEmptyGroups.delete(groupName);
                        state.sessionEmptyGroups.add(nextName);
                    }
                    if (section) {
                        const existingTarget = getGroupSections().find((s) => s.dataset.groupName === nextName && s !== section);
                        if (existingTarget) {
                            const targetGrid = getGroupGrid(existingTarget);
                            getGridCards(getGroupGrid(section)).forEach((c) => targetGrid?.appendChild(c));
                            section.remove();
                        } else {
                            section.dataset.groupName = nextName;
                            section.dataset.groupKey = `cat:${nextName}`;
                            const titleEl = section.querySelector('.library-group-title');
                            if (titleEl) titleEl.textContent = nextName;
                        }
                        getGroupCards().forEach((c) => {
                            if (c.dataset.category === groupName) {
                                syncTestAcrossSlots(Number(c.dataset.testId), {
                                    library_category: nextName,
                                    is_featured: c.dataset.isFeatured === '1',
                                    is_public: c.dataset.isPublic === '1',
                                });
                            }
                        });
                    }
                    state.renamingGroup = null;
                    applyViewState();
                    renderManageGroupsModalList();
                    announce(`Renamed group to ${nextName}.`);
                } catch (error) {
                    if (groupsModalErrors) {
                        groupsModalErrors.textContent = error instanceof Error ? error.message : 'Rename failed.';
                        groupsModalErrors.hidden = false;
                    }
                }
                return;
            }

            if (action === 'ungroup') {
                try {
                    const section = getGroupSections().find((s) => s.dataset.groupName === groupName);
                    const cardsInSection = section ? getGridCards(getGroupGrid(section)) : [];
                    if (cardsInSection.length > 0) {
                        await postBulk({ action: 'delete_group', from_category: groupName });
                    }
                    state.sessionEmptyGroups.delete(groupName);
                    for (const card of cardsInSection) {
                        syncTestAcrossSlots(Number(card.dataset.testId), {
                            library_category: '',
                            is_featured: card.dataset.isFeatured === '1',
                            is_public: card.dataset.isPublic === '1',
                        });
                    }
                    applyViewState();
                    renderManageGroupsModalList();
                    announce(`Ungrouped ${groupName}.`);
                } catch (error) {
                    if (groupsModalErrors) {
                        groupsModalErrors.textContent = error instanceof Error ? error.message : 'Ungroup failed.';
                        groupsModalErrors.hidden = false;
                    }
                }
                return;
            }

            if (action === 'move-up' || action === 'move-down') {
                const categories = getOrderedCategoryNames();
                const nextOrder = moveStringOrder(categories, groupName, action === 'move-up' ? 'up' : 'down');
                if (!nextOrder) return;

                try {
                    const ungroupedSection = getGroupSections().find((s) => s.dataset.isUngrouped === '1');
                    for (const cat of nextOrder) {
                        const sec = getGroupSections().find((s) => s.dataset.groupName === cat);
                        if (sec && groupsContainer) {
                            groupsContainer.insertBefore(sec, ungroupedSection || null);
                        }
                    }
                    if (getGroupCards().some((c) => (c.dataset.category || '') !== '')) {
                        await postBulk({ action: 'reorder_groups', ordered_categories: nextOrder });
                    }
                    applyViewState();
                    renderManageGroupsModalList();
                    announce('Group order updated.');
                } catch (error) {
                    if (groupsModalErrors) {
                        groupsModalErrors.textContent = error instanceof Error ? error.message : 'Group reorder failed.';
                        groupsModalErrors.hidden = false;
                    }
                }
            }
        });

        let draggedCard = null;

        const clearDropHighlights = () => {
            catalogRoot.querySelectorAll('.is-dragging, .is-drag-over, .is-drop-target').forEach((el) => {
                el.classList.remove('is-dragging', 'is-drag-over', 'is-drop-target');
            });
        };

        catalogRoot.addEventListener('dragstart', (event) => {
            if (!state.manageMode || state.manageVisibility !== 'all' || state.savingOrder) {
                event.preventDefault();
                return;
            }
            const card = event.target.closest('.test-index-card[data-library-card]');
            if (!card) return;
            draggedCard = card;
            card.classList.add('is-dragging');
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', String(card.dataset.testId));
            }
        });

        catalogRoot.addEventListener('dragover', (event) => {
            if (!draggedCard || !state.manageMode || state.manageVisibility !== 'all') return;
            const targetCard = event.target.closest('.test-index-card[data-library-card]');
            const targetFeatured = event.target.closest('[data-drop-zone="featured"]');
            const targetGroupSection = event.target.closest('[data-group-section]');
            if (!targetCard && !targetFeatured && !targetGroupSection) return;

            event.preventDefault();
            catalogRoot.querySelectorAll('.is-drag-over, .is-drop-target').forEach((el) => {
                el.classList.remove('is-drag-over', 'is-drop-target');
            });

            if (targetCard && targetCard !== draggedCard) {
                targetCard.classList.add('is-drag-over');
            } else if (targetFeatured) {
                featuredSection?.classList.add('is-drop-target');
            } else if (targetGroupSection) {
                targetGroupSection.classList.add('is-drop-target');
            }
        });

        catalogRoot.addEventListener('dragend', () => {
            draggedCard = null;
            clearDropHighlights();
        });

        catalogRoot.addEventListener('drop', async (event) => {
            if (!draggedCard || !state.manageMode || state.manageVisibility !== 'all' || state.savingOrder) return;
            const sourceCard = draggedCard;
            draggedCard = null;
            clearDropHighlights();

            const targetCard = event.target.closest('.test-index-card[data-library-card]');
            const targetFeatured = event.target.closest('[data-drop-zone="featured"]');
            const targetGroupSection = event.target.closest('[data-group-section]');
            if (!targetCard && !targetFeatured && !targetGroupSection) return;
            event.preventDefault();

            const testId = Number(sourceCard.dataset.testId);
            const sourceSlot = sourceCard.dataset.cardSlot || 'group';
            const droppedIntoFeatured = Boolean(targetFeatured || targetCard?.closest('#libraryFeaturedGrid'));

            if (droppedIntoFeatured && featuredGrid) {
                const previousFeaturedIds = getGridOrderedIds(featuredGrid);
                let placeIndex = previousFeaturedIds.length;
                if (targetCard && targetCard.parentElement === featuredGrid) {
                    const rect = targetCard.getBoundingClientRect();
                    const placeAfter = event.clientY > rect.top + rect.height / 2 || event.clientX > rect.left + rect.width * 0.65;
                    const baseIndex = [...featuredGrid.children].indexOf(targetCard);
                    placeIndex = placeAfter ? baseIndex + 1 : baseIndex;
                }

                if (sourceSlot === 'featured' && targetCard && targetCard.parentElement === featuredGrid) {
                    const rect = targetCard.getBoundingClientRect();
                    const placeAfter = event.clientY > rect.top + rect.height / 2 || event.clientX > rect.left + rect.width * 0.65;
                    const nextOrder = insertOrderIdBefore(previousFeaturedIds, testId, targetCard.dataset.testId, placeAfter);
                    if (nextOrder) await persistOrder(featuredGrid, previousFeaturedIds, nextOrder, 'featured');
                    return;
                }

                if (sourceSlot !== 'featured') {
                    const base = findCardsForTest(testId)[0];
                    await postBulk({ action: 'set_featured', test_ids: [testId], value: true });
                    syncTestAcrossSlots(testId, {
                        is_featured: true,
                        is_public: base?.dataset.isPublic === '1',
                        library_category: base?.dataset.category || '',
                    }, placeIndex);
                    const nextFeaturedIds = getGridOrderedIds(featuredGrid);
                    await fetch(reorderUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
                        body: JSON.stringify({ scope: 'featured', test_ids: nextFeaturedIds }),
                    });
                    applyViewState();
                    announce('Added test to Featured spotlight.');
                }
                return;
            }

            if (sourceSlot === 'featured') return;

            const destSection = targetCard ? targetCard.closest('[data-group-section]') : targetGroupSection;
            const destGrid = getGroupGrid(destSection);
            const sourceSection = sourceCard.closest('[data-group-section]');
            const sourceGrid = getGroupGrid(sourceSection);
            if (!destSection || !destGrid || !sourceGrid) return;

            const destCategory = destSection.dataset.groupName || '';
            const sourceCategory = sourceSection?.dataset.groupName || '';

            if (sourceGrid === destGrid) {
                if (!targetCard || targetCard === sourceCard) return;
                const rect = targetCard.getBoundingClientRect();
                const placeAfter = event.clientY > rect.top + rect.height / 2 || event.clientX > rect.left + rect.width * 0.65;
                const previousOrder = getGridOrderedIds(destGrid);
                const nextOrder = insertOrderIdBefore(previousOrder, testId, targetCard.dataset.testId, placeAfter);
                if (nextOrder) {
                    await persistOrder(destGrid, previousOrder, nextOrder, 'library');
                }
                return;
            }

            const prevAllIds = getCombinedGroupOrderedIds();
            if (targetCard && targetCard.parentElement === destGrid) {
                const rect = targetCard.getBoundingClientRect();
                const placeAfter = event.clientY > rect.top + rect.height / 2 || event.clientX > rect.left + rect.width * 0.65;
                destGrid.insertBefore(sourceCard, placeAfter ? targetCard.nextElementSibling : targetCard);
            } else {
                destGrid.appendChild(sourceCard);
            }

            try {
                await postBulk({
                    action: 'set_category',
                    test_ids: [testId],
                    library_category: destCategory || null,
                    ordered_test_ids: getCombinedGroupOrderedIds(),
                });
                syncTestAcrossSlots(testId, {
                    library_category: destCategory,
                    is_featured: sourceCard.dataset.isFeatured === '1',
                    is_public: sourceCard.dataset.isPublic === '1',
                });
                applyViewState();
                announce(`Moved ${sourceCard.dataset.title} to ${destCategory || 'Other practice tests'}.`);
            } catch (error) {
                if (sourceCategory !== destCategory) sourceGrid.appendChild(sourceCard);
                restoreGridOrder(sourceGrid, prevAllIds.filter((id) => getGridOrderedIds(sourceGrid).includes(id)));
                applyViewState();
                showError(error instanceof Error ? error.message : 'Could not move test between groups.');
            }
        });

        catalogRoot.addEventListener('change', (event) => {
            const checkbox = event.target.closest('.library-card-select');
            if (!checkbox || !state.manageMode) return;
            const card = checkbox.closest('.test-index-card[data-library-card]');
            if (!card) return;
            const testId = Number(card.dataset.testId);
            if (checkbox.checked) state.selectedIds.add(testId);
            else state.selectedIds.delete(testId);
            syncBulkBar();
        });

        catalogRoot.addEventListener('click', async (event) => {
            const actionBtn = event.target.closest('[data-action]');
            if (!actionBtn || !state.manageMode) return;
            if (actionBtn.dataset.action === 'select-card') return;

            const card = actionBtn.closest('.test-index-card[data-library-card]');
            if (!card) return;
            const testId = Number(card.dataset.testId);
            const action = actionBtn.dataset.action;
            const slot = card.dataset.cardSlot || 'group';

            if (action === 'move-up' || action === 'move-down') {
                if (state.savingOrder || state.manageVisibility !== 'all') return;
                const targetGrid = card.parentElement;
                const previousOrder = getGridOrderedIds(targetGrid);
                const nextOrder = moveOrderId(previousOrder, testId, action === 'move-up' ? 'up' : 'down');
                if (nextOrder) {
                    await persistOrder(targetGrid, previousOrder, nextOrder, slot === 'featured' ? 'featured' : 'library');
                    const nextFocusBtn = !actionBtn.disabled
                        ? actionBtn
                        : card.querySelector(`[data-action="${action === 'move-up' ? 'move-down' : 'move-up'}"]`);
                    nextFocusBtn?.focus();
                }
                return;
            }

            if (action === 'quick-edit') {
                openEditModal(card, actionBtn);
                return;
            }

            if (action === 'toggle-public' || action === 'toggle-featured') {
                clearError();
                actionBtn.disabled = true;
                const payload = action === 'toggle-public'
                    ? { is_public: card.dataset.isPublic !== '1' }
                    : { is_featured: card.dataset.isFeatured !== '1' };

                try {
                    const updated = await patchMetadata(testId, payload);
                    syncTestAcrossSlots(testId, updated);
                    applyViewState();
                    announce(action === 'toggle-public'
                        ? `${updated.title} is now ${updated.is_public ? 'public' : 'hidden from public'}.`
                        : `${updated.title} ${updated.is_featured ? 'marked as featured' : 'removed from featured'}.`);
                } catch (error) {
                    showError(error instanceof Error ? error.message : 'Could not update test settings.');
                } finally {
                    actionBtn.disabled = false;
                }
            }
        });

        modalForm?.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!state.editingTestId || !modalSave) return;

            clearError();
            clearModalErrors();
            modalSave.disabled = true;
            const originalLabel = modalSave.textContent;
            modalSave.textContent = 'Saving...';

            const payload = {
                title: titleInput?.value ?? '',
                description: descInput?.value ?? '',
                library_category: categoryInput?.value ?? '',
                is_public: Boolean(publicInput?.checked),
                is_featured: Boolean(featuredInput?.checked),
            };
            if (typeSelect && !typeSelect.disabled) {
                payload.test_type = typeSelect.value;
            }

            try {
                const updated = await patchMetadata(state.editingTestId, payload);
                syncTestAcrossSlots(updated.id, updated);
                applyViewState();
                announce(`Saved settings for ${updated.title}.`);
                closeEditModal();
            } catch (error) {
                if (modalErrors) {
                    modalErrors.textContent = error instanceof Error ? error.message : 'Could not save changes.';
                    modalErrors.hidden = false;
                }
                const fieldErrors = error?.errors || {};
                if (fieldErrors.title) titleInput?.setAttribute('aria-invalid', 'true');
                if (fieldErrors.description) descInput?.setAttribute('aria-invalid', 'true');
                if (fieldErrors.library_category) categoryInput?.setAttribute('aria-invalid', 'true');
                if (fieldErrors.test_type) typeSelect?.setAttribute('aria-invalid', 'true');
            } finally {
                modalSave.disabled = false;
                modalSave.textContent = originalLabel;
            }
        });

        modalCancel?.addEventListener('click', closeEditModal);
        modalBackdrop?.addEventListener('click', closeEditModal);
        window.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && sortMenu && !sortMenu.hidden) {
                event.preventDefault();
                closeSortMenu();
                sortMenuBtn?.focus();
                return;
            }

            const activeModal = modal?.classList.contains('show')
                ? { el: modal, content: modalContent, close: closeEditModal }
                : (groupsModal?.classList.contains('show')
                    ? { el: groupsModal, content: groupsModalContent, close: closeGroupsModal }
                    : null);
            if (!activeModal) return;

            if (event.key === 'Escape') {
                event.preventDefault();
                activeModal.close();
            } else if (event.key === 'Tab' && activeModal.content) {
                const focusables = [...activeModal.content.querySelectorAll('input:not(:disabled), textarea:not(:disabled), select:not(:disabled), button:not(:disabled)')];
                if (!focusables.length) return;
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
        });
    }

    applyViewState();
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPracticeLibrary);
    } else {
        initPracticeLibrary();
    }
}
