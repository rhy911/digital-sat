import { test, expect } from '@playwright/test';

async function loginAs(page, email) {
  await page.goto('/signin');
  await page.fill('#email', email);
  await page.fill('#password', 'password');
  await page.click('#submitBtn');
  await page.waitForURL((url) => !url.pathname.includes('/signin'), { timeout: 15000 });
}

async function createAndPublishModuleTest(page, csrfToken, title) {
  const genRes = await page.request.post('/admin/tests/generate-full', {
    headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
    data: { title, test_type: 'module_only' },
  });
  expect([200, 201]).toContain(genRes.status());
  const genData = await genRes.json();
  const draftId = genData.data.id;
  const moduleId = genData.data.sections[0].modules[0].id;

  const importRes = await page.request.post('/admin/questions/bulk', {
    headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
    data: {
      module_id: moduleId,
      items: [
        {
          question_type: 'multiple_choice',
          difficulty: 'medium',
          skill_domain: 'craft_and_structure',
          skill_subdomain: 'words_in_context',
          stem: `Question for ${title}.`,
          passage: `Passage for ${title}.`,
          choices: { A: 'Alpha', B: 'Beta', C: 'Gamma', D: 'Delta' },
          correct_choice: 'A',
          explanation: 'Alpha fits the context.',
        },
      ],
    },
  });
  expect([200, 201]).toContain(importRes.status());

  const publishRes = await page.request.put(`/admin/tests/${draftId}`, {
    headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
    data: { status: 'active', is_public: true },
  });
  expect(publishRes.status()).toBe(200);
  const publishData = await publishRes.json();

  return {
    draftId,
    publishedId: publishData.data.id,
  };
}

test.describe('Test Library Admin Curation UI', () => {
  test('Admin reorders, curates badges/categories, quick-edits, and hides tests with responsive layout', async ({ page, browser }) => {
    test.setTimeout(90000);
    await page.setViewportSize({ width: 1280, height: 800 });
    await loginAs(page, 'admin@gmail.com');

    // Admin lands on Teacher Applications and navigates to Test Library via the admin sidebar rail
    await expect(page).toHaveURL(/\/admin\/teacher-applications/);
    const testLibraryRailLink = page.locator('.icon-rail a', { hasText: 'Test Library' });
    await expect(testLibraryRailLink).toBeVisible();
    await testLibraryRailLink.click();
    await expect(page).toHaveURL(/\/student\/practice/);

    const csrfToken = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));
    expect(csrfToken).toBeTruthy();

    const suffix = Date.now();
    const alphaTitle = `Browser Curate Alpha ${suffix}`;
    const betaTitle = `Browser Curate Beta ${suffix}`;
    const updatedAlphaTitle = `Browser Curate Alpha Edited ${suffix}`;

    const created = [];
    try {
      const alpha = await createAndPublishModuleTest(page, csrfToken, alphaTitle);
      created.push(alpha);
      const beta = await createAndPublishModuleTest(page, csrfToken, betaTitle);
      created.push(beta);

      await page.goto('/student/practice');
      const manageBtn = page.locator('#manageLibraryToggle');
      await expect(manageBtn).toBeVisible();

      // Enter Manage Library mode
      await manageBtn.click();
      await expect(manageBtn).toHaveAttribute('aria-pressed', 'true');
      await expect(page.locator('#libraryManageToolbar')).toBeVisible();

      const alphaGroupCard = page.locator(`[data-group-section] .test-index-card[data-test-id="${alpha.publishedId}"]`);
      const betaGroupCard = page.locator(`[data-group-section] .test-index-card[data-test-id="${beta.publishedId}"]`);
      await expect(alphaGroupCard).toBeVisible();
      await expect(betaGroupCard).toBeVisible();

      // Beta was published after Alpha so Beta starts above Alpha (ORDER BY id DESC). Move Beta down below Alpha.
      const orderBefore = await page.locator('[data-group-grid] .test-index-card').evaluateAll((els) => els.map((e) => Number(e.dataset.testId)));
      expect(orderBefore.indexOf(beta.publishedId)).toBeLessThan(orderBefore.indexOf(alpha.publishedId));

      await Promise.all([
        page.waitForResponse((res) => res.url().includes('/admin/test-library/reorder') && res.status() === 200),
        betaGroupCard.locator('[data-action="move-down"]').click(),
      ]);

      // Reload to confirm persisted order in DB
      await page.reload();
      const orderAfterReload = await page.locator('[data-group-grid] .test-index-card').evaluateAll((els) => els.map((e) => Number(e.dataset.testId)));
      expect(orderAfterReload.indexOf(alpha.publishedId)).toBeLessThan(orderAfterReload.indexOf(beta.publishedId));

      // Re-open Manage Mode -> verify upload date meta + Quick Sort + Undo sort
      await page.locator('#manageLibraryToggle').click();
      await expect(alphaGroupCard.locator('.library-card-admin-meta')).toContainText('Added ');

      await page.click('#openSortMenuBtn');
      await expect(page.locator('#librarySortMenu')).toBeVisible();
      await Promise.all([
        page.waitForResponse((res) => res.url().includes('/admin/test-library/reorder') && res.status() === 200),
        page.click('#librarySortMenu [data-sort-by="name_desc"]'),
      ]);
      await expect(page.locator('#librarySortUndoBar')).toBeVisible();
      const orderAfterSortDesc = await page.locator('[data-group-grid] .test-index-card').evaluateAll((els) => els.map((e) => Number(e.dataset.testId)));
      expect(orderAfterSortDesc.indexOf(beta.publishedId)).toBeLessThan(orderAfterSortDesc.indexOf(alpha.publishedId));

      await Promise.all([
        page.waitForResponse((res) => res.url().includes('/admin/test-library/reorder') && res.status() === 200),
        page.click('#librarySortUndoBtn'),
      ]);
      await expect(page.locator('#librarySortUndoBar')).toBeHidden();
      const orderAfterUndo = await page.locator('[data-group-grid] .test-index-card').evaluateAll((els) => els.map((e) => Number(e.dataset.testId)));
      expect(orderAfterUndo.indexOf(alpha.publishedId)).toBeLessThan(orderAfterUndo.indexOf(beta.publishedId));

      // Quick Edit Alpha -> assign group + feature (4B dual placement)
      await alphaGroupCard.locator('[data-action="quick-edit"]').click();
      await expect(page.locator('#libraryQuickEditModal')).toHaveClass(/show/);

      await page.fill('#quickEditTitle', updatedAlphaTitle);
      await page.fill('#quickEditDescription', 'Updated library summary.');
      await page.fill('#quickEditCategory', 'Diagnostic Drills');
      await page.selectOption('#quickEditTestType', 'custom_test');
      await page.check('#quickEditIsFeatured');

      await Promise.all([
        page.waitForResponse((res) => res.url().includes(`/admin/test-library/${alpha.publishedId}`) && res.status() === 200),
        page.click('#quickEditSaveBtn'),
      ]);

      await expect(page.locator('#libraryQuickEditModal')).not.toHaveClass(/show/, { timeout: 5000 });
      const alphaFeaturedCard = page.locator(`#libraryFeaturedGrid .test-index-card[data-test-id="${alpha.publishedId}"]`);
      const alphaInDiagnostic = page.locator(`[data-group-section][data-group-name="Diagnostic Drills"] .test-index-card[data-test-id="${alpha.publishedId}"]`);
      await expect(alphaFeaturedCard).toBeVisible();
      await expect(alphaInDiagnostic).toBeVisible();
      await expect(alphaFeaturedCard).toContainText(updatedAlphaTitle);

      // Card width parity between single-card Featured grid and group grid
      const featuredBox = await alphaFeaturedCard.boundingBox();
      const normalBox = await betaGroupCard.boundingBox();
      expect(featuredBox).toBeTruthy();
      expect(normalBox).toBeTruthy();
      expect(Math.abs(featuredBox.width - normalBox.width)).toBeLessThanOrEqual(2);

      // Manage Groups modal: create a new group and bulk-move Beta into it
      await page.click('#openManageGroupsBtn');
      await expect(page.locator('#libraryGroupsModal')).toHaveClass(/show/);
      await page.fill('#newGroupNameInput', 'Browser Cohort Drills');
      await page.click('#createGroupSubmitBtn');
      await expect(page.locator('[data-group-section][data-group-name="Browser Cohort Drills"]')).toBeVisible();
      await page.click('#manageGroupsCloseBtn');

      await betaGroupCard.locator('.library-card-select').check();
      await expect(page.locator('#libraryBulkBar')).toBeVisible();
      await page.selectOption('#libraryBulkGroupSelect', 'cat:Browser Cohort Drills');
      await Promise.all([
        page.waitForResponse((res) => res.url().includes('/admin/test-library/bulk') && res.status() === 200),
        page.click('#libraryBulkMoveBtn'),
      ]);
      const betaInCohort = page.locator(`[data-group-section][data-group-name="Browser Cohort Drills"] .test-index-card[data-test-id="${beta.publishedId}"]`);
      await expect(betaInCohort).toBeVisible();

      // Exit Manage mode -> group + test format filter pills, combined empty reset, and accordions work
      await page.locator('#manageLibraryToggle').click();
      const filterBar = page.locator('#libraryFilterBar');
      const formatFilterBar = page.locator('#libraryFormatFilterBar');
      await expect(filterBar).toBeVisible();
      await expect(formatFilterBar).toBeVisible();
      await filterBar.locator('[data-filter-key="category:Diagnostic Drills"]').click();
      await expect(alphaInDiagnostic).toBeVisible();
      await expect(betaInCohort).toBeHidden();

      // Combined Group (Diagnostic Drills) + Format (Module Only) -> 0 matches -> Reset filters restores both
      await formatFilterBar.locator('[data-format-filter="module_only"]').click();
      await expect(alphaInDiagnostic).toBeHidden();
      await expect(page.locator('#libraryFilterEmpty')).toBeVisible();
      await page.click('#libraryResetFiltersBtn');
      await expect(alphaInDiagnostic).toBeVisible();
      await expect(betaInCohort).toBeVisible();

      // Format filter alone (Custom Test shows Alpha and hides Beta)
      await formatFilterBar.locator('[data-format-filter="custom_test"]').click();
      await expect(alphaInDiagnostic).toBeVisible();
      await expect(betaInCohort).toBeHidden();
      await formatFilterBar.locator('[data-format-filter="all"]').click();

      // Hide Beta from public via Manage mode toggle
      await page.locator('#manageLibraryToggle').click();
      await Promise.all([
        page.waitForResponse((res) => res.url().includes(`/admin/test-library/${beta.publishedId}`) && res.status() === 200),
        betaInCohort.locator('[data-action="toggle-public"]').click(),
      ]);
      await expect(betaInCohort).toContainText('Hidden');

      // Student context verifies 4B (Alpha in both Featured & Diagnostic Drills), accordion toggle, and hidden exclusion
      const studentContext = await browser.newContext();
      const studentPage = await studentContext.newPage();
      await loginAs(studentPage, 'student1@gmail.com');
      await studentPage.goto('/student/practice');
      await expect(studentPage.locator('#manageLibraryToggle')).toHaveCount(0);
      await expect(studentPage.locator(`#libraryFeaturedGrid .test-index-card[data-test-id="${alpha.publishedId}"]`)).toContainText(updatedAlphaTitle);
      await expect(studentPage.locator(`[data-group-section][data-group-name="Diagnostic Drills"] .test-index-card[data-test-id="${alpha.publishedId}"]`)).toContainText(updatedAlphaTitle);
      await expect(studentPage.locator('#libraryGroupsContainer')).not.toContainText(betaTitle);
      await expect(studentPage.locator('#libraryFeaturedGrid')).not.toContainText(betaTitle);

      // Student accordion toggle collapses & re-expands Diagnostic Drills
      const diagHeader = studentPage.locator('[data-group-section][data-group-name="Diagnostic Drills"] [data-group-toggle]');
      const initialExpanded = await diagHeader.getAttribute('aria-expanded');
      await diagHeader.click();
      await expect(diagHeader).toHaveAttribute('aria-expanded', initialExpanded === 'true' ? 'false' : 'true');
      await diagHeader.click();
      await expect(diagHeader).toHaveAttribute('aria-expanded', initialExpanded);

      // Mobile responsive overflow check (390px)
      await studentPage.setViewportSize({ width: 390, height: 844 });
      const studentOverflow = await studentPage.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
      expect(studentOverflow).toBe(false);
      await studentContext.close();

      await page.setViewportSize({ width: 390, height: 844 });
      await page.click('#openSortMenuBtn');
      await expect(page.locator('#librarySortMenu')).toBeVisible();
      const adminOverflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
      expect(adminOverflow).toBe(false);
    } finally {
      for (const item of created) {
        await page.request.put(`/admin/tests/${item.draftId}`, {
          headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
          data: { status: 'draft' },
        }).catch(() => {});
      }
    }
  });
});
