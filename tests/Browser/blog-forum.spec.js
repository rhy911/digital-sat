import { test, expect } from '@playwright/test';

async function loginAs(page, email) {
  await page.goto('/signin');
  await page.fill('#email', email);
  await page.fill('#password', 'password');
  await page.click('#submitBtn');
  await page.waitForURL((url) => !url.pathname.includes('/signin'), { timeout: 15000 });
}

async function expectNoHorizontalOverflow(page) {
  const dims = await page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    innerWidth: window.innerWidth,
  }));
  expect(dims.scrollWidth).toBeLessThanOrEqual(dims.innerWidth + 1);
}

test.describe('Blog & Forum Product UI Journeys', () => {
  test('teacher publishes and cleans up an HTML + KaTeX blog article with responsive layout', async ({ page }) => {
    test.setTimeout(60000);
    await page.setViewportSize({ width: 1280, height: 800 });
    await loginAs(page, 'teacher@gmail.com');

    await page.goto('/blog');
    await expect(page.locator('h1.community-title')).toHaveText('Blog');
    await expect(page.locator('body.product-ui')).toHaveCount(1);
    await expect(page.locator('main.shell-content')).toHaveCount(1);

    await page.getByRole('link', { name: 'Write article' }).click();
    await expect(page).toHaveURL(/\/blog\/create$/);

    const uniqueTitle = `Playwright Quadratic Guide ${Date.now()}`;
    await page.fill('#blog-title', uniqueTitle);
    await page.selectOption('#blog-category', 'Math');
    await page.fill('#blog-excerpt', 'Quick discriminant check for SAT Math.');
    await page.getByRole('textbox', { name: 'Article content' }).fill('Check the discriminant before expanding.');
    await page.getByRole('button', { name: 'Insert formula', exact: true }).click();
    await page.fill('#blog-latex', 'b^2 - 4ac = 0');
    await page.getByRole('button', { name: 'Apply formula' }).click();
    await page.getByRole('button', { name: 'Publish', exact: true }).click();

    await expect(page).toHaveURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
    await expect(page.locator('h1.community-title')).toHaveText(uniqueTitle);
    await expect(page.locator('.community-prose .katex').first()).toBeVisible({ timeout: 10000 });

    // Mobile & narrow viewport check (390px and 320px)
    for (const width of [390, 320]) {
      await page.setViewportSize({ width, height: 800 });
      await expectNoHorizontalOverflow(page);
    }

    await page.setViewportSize({ width: 1280, height: 800 });
    await page.getByRole('button', { name: 'Delete' }).click();
    await expect(page.locator('#modal-delete-post')).toBeVisible();
    await page.locator('#modal-delete-post').getByRole('button', { name: 'Delete article' }).click();
    await expect(page).toHaveURL(/\/blog$/);
  });

  test('student uses Forum ask modal validation recovery, KaTeX rendering, inline edit, accept solution, and delete modal', async ({ page }) => {
    test.setTimeout(60000);
    await page.setViewportSize({ width: 1280, height: 800 });
    await loginAs(page, 'student1@gmail.com');

    await page.goto('/forum');
    await expect(page.locator('h1.community-title')).toHaveText('Forum');
    await expect(page.locator('body.product-ui')).toHaveCount(1);
    await expect(page.locator('main.shell-content')).toHaveCount(1);

    // Open Ask modal and submit invalid empty payload to verify server error auto-reopen
    await page.getByRole('button', { name: 'Ask a question' }).click();
    await expect(page.locator('#modal-ask-question')).toBeVisible();
    await page.evaluate(() => {
      const form = document.querySelector('#modal-ask-question form');
      form.noValidate = true;
      form.submit();
    });
    await page.waitForLoadState('networkidle');
    await expect(page.locator('#modal-ask-question')).toBeVisible();
    await expect(page.locator('#modal-ask-question [aria-invalid="true"]').first()).toBeVisible();

    const uniqueThread = `Playwright Math Doubt ${Date.now()}`;
    await page.fill('#ask-modal-title', uniqueThread);
    await page.selectOption('#ask-modal-category', 'Math');
    await page.fill('#ask-modal-body', 'How do I solve $3x - 7 = 14$ cleanly?');
    await page.locator('#modal-ask-question').getByRole('button', { name: 'Post question' }).click();

    await expect(page).toHaveURL(/\/forum\/[0-9A-HJKMNP-TV-Z]{26}$/);
    await expect(page.locator('h1.community-title')).toHaveText(uniqueThread);
    await expect(page.locator('.community-prose .katex').first()).toBeVisible({ timeout: 10000 });

    // Post a reply, edit it inline, mark as solution, then delete reply and empty thread
    await page.fill('#reply-body', 'Add $7$ to both sides to get $3x = 21$.');
    await page.getByRole('button', { name: 'Post reply' }).click();
    await expect(page.locator('#replies-heading')).toContainText('1 reply');

    const replyCard = page.locator('.forum-reply-card').first();
    await replyCard.getByRole('button', { name: 'Edit' }).click();
    await replyCard.locator('textarea[name="body"]').fill('Add $7$ to both sides, then divide by $3$ for $x = 7$.');
    await replyCard.getByRole('button', { name: 'Save changes' }).click();
    await expect(replyCard).toContainText('divide by');

    await replyCard.getByRole('button', { name: 'Mark as solution' }).click();
    await expect(replyCard).toContainText('Accepted solution');

    // Escape closes delete confirmation before confirming deletion
    await replyCard.getByRole('button', { name: 'Delete' }).click();
    await expect(page.locator('#modal-delete-reply')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('#modal-delete-reply')).toBeHidden();

    await replyCard.getByRole('button', { name: 'Delete' }).click();
    await page.locator('#modal-delete-reply').getByRole('button', { name: 'Delete reply' }).click();
    await expect(page.locator('#replies-heading')).toContainText('0 replies');

    // Mobile & narrow viewport check on thread page
    for (const width of [390, 320]) {
      await page.setViewportSize({ width, height: 800 });
      await expectNoHorizontalOverflow(page);
    }

    await page.setViewportSize({ width: 1280, height: 800 });
    await page.getByRole('button', { name: 'Delete' }).first().click();
    await expect(page.locator('#modal-delete-thread')).toBeVisible();
    await page.locator('#modal-delete-thread').getByRole('button', { name: 'Delete discussion' }).click();
    await expect(page).toHaveURL(/\/forum$/);
  });
});
