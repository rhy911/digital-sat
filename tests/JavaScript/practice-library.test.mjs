import { test, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';
import {
    moveOrderId,
    moveStringOrder,
    insertOrderIdBefore,
    collectFilterMetadata,
    collectAllCategories,
    matchesLibraryFilter,
    pluralizeTests,
    resolveAccordionExpanded,
    summarizeGroupCounts,
    sortLibraryItems,
    buildSortScopeOptions,
    ordersEqual,
    SORT_OPTION_LABELS,
    initPracticeLibrary,
} from '../../resources/js/student/practice-library.js';

afterEach(() => mock.restoreAll());

test('moveOrderId swaps adjacent items and respects list boundaries', () => {
    assert.deepEqual(moveOrderId([10, 20, 30], 20, 'up'), [20, 10, 30]);
    assert.deepEqual(moveOrderId([10, 20, 30], 20, 'down'), [10, 30, 20]);
    assert.equal(moveOrderId([10, 20, 30], 10, 'up'), null);
    assert.equal(moveOrderId([10, 20, 30], 30, 'down'), null);
    assert.equal(moveOrderId([10, 20, 30], 99, 'up'), null);
});

test('moveStringOrder reorders group names cleanly and guards edges', () => {
    assert.deepEqual(moveStringOrder(['Alpha', 'Beta', 'Gamma'], 'Beta', 'up'), ['Beta', 'Alpha', 'Gamma']);
    assert.deepEqual(moveStringOrder(['Alpha', 'Beta', 'Gamma'], 'Beta', 'down'), ['Alpha', 'Gamma', 'Beta']);
    assert.equal(moveStringOrder(['Alpha', 'Beta'], 'Alpha', 'up'), null);
    assert.equal(moveStringOrder(['Alpha', 'Beta'], 'Beta', 'down'), null);
});

test('insertOrderIdBefore moves dragged items before or after targets without no-op writes', () => {
    assert.deepEqual(insertOrderIdBefore([1, 2, 3, 4], 4, 2, false), [1, 4, 2, 3]);
    assert.deepEqual(insertOrderIdBefore([1, 2, 3, 4], 1, 3, true), [2, 3, 1, 4]);
    assert.equal(insertOrderIdBefore([1, 2, 3], 2, 2, false), null);
    assert.equal(insertOrderIdBefore([1, 2, 3], 1, 2, false), null);
});

test('collectFilterMetadata summarizes public categories and formats separately from hidden tests', () => {
    const items = [
        { isPublic: true, isFeatured: true, category: 'Diagnostic', testType: 'adaptive_full_length' },
        { isPublic: true, isFeatured: false, category: 'Official Practice', testType: 'full_length' },
        { isPublic: true, isFeatured: false, category: 'Diagnostic', testType: 'module_only' },
        { isPublic: false, isFeatured: true, category: 'Internal Only', testType: 'custom_test' },
    ];

    assert.deepEqual(collectFilterMetadata(items), {
        hasFeatured: true,
        categories: ['Diagnostic', 'Official Practice'],
        formats: ['full_length', 'adaptive_full_length', 'module_only'],
        publicCount: 3,
        hiddenCount: 1,
        totalCount: 4,
    });

    assert.deepEqual(collectFilterMetadata(items, { includePrivate: true }).formats, [
        'full_length',
        'adaptive_full_length',
        'module_only',
        'custom_test',
    ]);

    assert.deepEqual(collectAllCategories(items), [
        'Diagnostic',
        'Official Practice',
        'Internal Only',
    ]);
});

test('matchesLibraryFilter enforces visibility and combined category + format filters across roles', () => {
    const publicFeatured = { isPublic: true, isFeatured: true, category: 'Diagnostic', testType: 'module_only' };
    const hiddenItem = { isPublic: false, isFeatured: true, category: 'Internal', testType: 'custom_test' };

    assert.equal(matchesLibraryFilter(hiddenItem, { filter: 'all', manageMode: false, viewerCanSeePrivate: false }), false);
    assert.equal(matchesLibraryFilter(hiddenItem, { filter: 'all', manageMode: false, viewerCanSeePrivate: true }), true);
    assert.equal(matchesLibraryFilter(hiddenItem, { manageMode: true, manageVisibility: 'all' }), true);
    assert.equal(matchesLibraryFilter(hiddenItem, { manageMode: true, manageVisibility: 'public' }), false);
    assert.equal(matchesLibraryFilter(hiddenItem, { manageMode: true, manageVisibility: 'hidden' }), true);
    assert.equal(matchesLibraryFilter(publicFeatured, { filter: 'featured' }), true);
    assert.equal(matchesLibraryFilter(publicFeatured, { filter: 'category:Diagnostic' }), true);
    assert.equal(matchesLibraryFilter(publicFeatured, { filter: 'category:Diagnostic', format: 'module_only' }), true);
    assert.equal(matchesLibraryFilter(publicFeatured, { filter: 'category:Diagnostic', format: 'full_length' }), false);
    assert.equal(matchesLibraryFilter(publicFeatured, { filter: 'all', format: 'module_only' }), true);
    assert.equal(matchesLibraryFilter(publicFeatured, { filter: 'category:Other' }), false);
});

test('resolveAccordionExpanded, summarizeGroupCounts, and pluralizeTests cover accordion rules', () => {
    assert.equal(pluralizeTests(1), '1 test');
    assert.equal(pluralizeTests(4), '4 tests');

    assert.equal(resolveAccordionExpanded({ manageMode: true, defaultOpen: false }), true);
    assert.equal(resolveAccordionExpanded({ activeFilter: 'category:Drills', defaultOpen: false }), true);
    assert.equal(resolveAccordionExpanded({ activeFormat: 'module_only', defaultOpen: false }), true);
    assert.equal(resolveAccordionExpanded({ prefs: { 'cat:A': false }, key: 'cat:A', defaultOpen: true }), false);
    assert.equal(resolveAccordionExpanded({ prefs: {}, key: 'cat:B', defaultOpen: true }), true);
    assert.equal(resolveAccordionExpanded({ prefs: {}, key: 'cat:B', defaultOpen: false }), false);

    assert.deepEqual(
        summarizeGroupCounts([
            { completed: true, inProgress: false, isPublic: true },
            { completed: false, inProgress: true, isPublic: true },
            { completed: false, inProgress: false, isPublic: false },
        ]),
        { total: 3, completed: 1, inProgress: 1, publicCount: 2, hiddenCount: 1 },
    );
});

test('sortLibraryItems handles natural names, upload dates, format ranks, and visibility presets', () => {
    const items = [
        { id: 1, title: 'Practice Test 10', uploadedAt: 1000, testType: 'module_only', isPublic: false },
        { id: 2, title: 'Practice Test 2', uploadedAt: 3000, testType: 'full_length', isPublic: true },
        { id: 3, title: 'Diagnostic Alpha', uploadedAt: 2000, testType: 'short_test', isPublic: false },
        { id: 4, title: 'Diagnostic Beta', uploadedAt: 2000, testType: 'adaptive_full_length', isPublic: true },
    ];

    assert.deepEqual(sortLibraryItems(items, 'name_asc'), [3, 4, 2, 1]);
    assert.deepEqual(sortLibraryItems(items, 'name_desc'), [1, 2, 4, 3]);
    assert.deepEqual(sortLibraryItems(items, 'date_desc'), [2, 4, 3, 1]);
    assert.deepEqual(sortLibraryItems(items, 'date_asc'), [1, 3, 4, 2]);
    assert.deepEqual(sortLibraryItems(items, 'format'), [2, 4, 3, 1]);
    assert.deepEqual(sortLibraryItems(items, 'visibility'), [2, 4, 1, 3]);
    assert.equal(SORT_OPTION_LABELS.name_asc, 'Name (A → Z)');

    assert.deepEqual(
        buildSortScopeOptions({ featuredCount: 2, groups: [{ key: 'cat:Drills', label: 'Drills' }] }),
        [
            { value: 'all_groups', label: 'All groups' },
            { value: 'featured', label: 'Featured tests' },
            { value: 'cat:Drills', label: 'Drills' },
        ],
    );
    assert.equal(ordersEqual([1, 2, 3], [1, 2, 3]), true);
    assert.equal(ordersEqual([1, 2, 3], [1, 3, 2]), false);
});

test('initPracticeLibrary exits cleanly when DOM elements are absent', () => {
    const originalDocument = globalThis.document;
    globalThis.document = {
        getElementById: () => null,
        querySelector: () => null,
    };

    try {
        assert.doesNotThrow(() => initPracticeLibrary());
    } finally {
        globalThis.document = originalDocument;
    }
});
