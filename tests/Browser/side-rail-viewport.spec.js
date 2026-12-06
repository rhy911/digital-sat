import { test, expect } from '@playwright/test';

async function loginAs(page, email) {
  await page.goto('/signin');
  await page.fill('#email', email);
  await page.fill('#password', 'password');
  await page.click('#submitBtn');
  await page.waitForURL((url) => !url.pathname.includes('/signin'), { timeout: 15000 });
}

async function expectWithinViewport(locator, maxHeight) {
  await expect(locator).toBeVisible();
  const box = await locator.boundingBox();
  expect(box).not.toBeNull();
  expect(box.y).toBeGreaterThanOrEqual(0);
  expect(box.y + box.height).toBeLessThanOrEqual(maxHeight + 1);
  return box;
}

test.describe('Side Rail Viewport Adaptivity', () => {
  test('Blog authoring scrolls content without creating a second page scrollbar', async ({ page }, testInfo) => {
    await loginAs(page, 'teacher@gmail.com');
    await page.goto('/blog/create');
    await expect(page.getByRole('textbox', { name: 'Article content' })).toBeVisible();
    for (const [width, height] of [[1543, 882], [1280, 620], [768, 800], [390, 800], [320, 620]]) {
      await page.setViewportSize({ width, height });
      const geometry = await page.evaluate(() => {
        const content = document.querySelector('.shell-content');
        return {
          rootHeight: document.scrollingElement.scrollHeight,
          bodyHeight: document.body.scrollHeight,
          rootWidth: document.scrollingElement.scrollWidth,
          contentHeight: content.clientHeight,
          contentScrollHeight: content.scrollHeight,
        };
      });
      expect(geometry.rootHeight, JSON.stringify(geometry)).toBeLessThanOrEqual(height + 1);
      expect(geometry.bodyHeight).toBeLessThanOrEqual(height + 1);
      expect(geometry.rootWidth).toBeLessThanOrEqual(width + 1);
      expect(geometry.contentScrollHeight).toBeGreaterThan(geometry.contentHeight);
      await page.getByRole('button', { name: 'Publish', exact: true }).scrollIntoViewIfNeeded();
      await expect(page.getByRole('button', { name: 'Publish', exact: true })).toBeInViewport();
      expect(await page.evaluate(() => window.scrollY)).toBe(0);
      if (process.env.CAPTURE_BLOG_UI && [1543, 390].includes(width)) {
        await page.screenshot({ path: testInfo.outputPath(`blog-scroll-${width}.png`), animations: 'disabled' });
      }
    }
  });

  test('renders unclipped at laptop heights and scrolls cleanly on very short viewports', async ({ page }) => {
    await loginAs(page, 'student1@gmail.com');
    await page.goto('/home');
    await expect(page.locator('.icon-rail')).toBeVisible();

    for (const width of [1280, 1024]) {
      const height = 620;
      await page.setViewportSize({ width, height });

      await expectWithinViewport(page.locator('.icon-rail'), height);
      await expectWithinViewport(page.locator('.rail-bell__btn'), height);
      await expectWithinViewport(page.locator('.rail-avatar__btn'), height);

      const navMetrics = await page.locator('.rail-nav').evaluate((el) => ({
        scrollHeight: el.scrollHeight,
        clientHeight: el.clientHeight,
      }));
      expect(navMetrics.scrollHeight).toBeLessThanOrEqual(navMetrics.clientHeight + 1);
    }

    const shortHeight = 420;
    await page.setViewportSize({ width: 1280, height: shortHeight });

    await expectWithinViewport(page.locator('.rail-bell__btn'), shortHeight);
    await expectWithinViewport(page.locator('.rail-avatar__btn'), shortHeight);

    const shortNavMetrics = await page.locator('.rail-nav').evaluate((el) => {
      el.scrollTop = el.scrollHeight;
      const items = el.querySelectorAll('.rail-item');
      const lastItem = items.length ? items[items.length - 1] : null;
      return {
        scrollHeight: el.scrollHeight,
        clientHeight: el.clientHeight,
        navRect: el.getBoundingClientRect().toJSON(),
        lastItemRect: lastItem ? lastItem.getBoundingClientRect().toJSON() : null,
      };
    });
    expect(shortNavMetrics.scrollHeight).toBeGreaterThan(shortNavMetrics.clientHeight);
    expect(shortNavMetrics.lastItemRect).not.toBeNull();
    expect(shortNavMetrics.lastItemRect.bottom).toBeLessThanOrEqual(shortNavMetrics.navRect.bottom + 1);

    await page.locator('.rail-bell__btn').click();
    await expectWithinViewport(page.locator('.rail-bell__menu'), shortHeight);

    await page.locator('.rail-avatar__btn').click();
    await expectWithinViewport(page.locator('.rail-account .rail-account__menu'), shortHeight);
  });

  test('teacher 9-item rail including Blog and Forum fits unclipped at laptop heights', async ({ page }) => {
    await loginAs(page, 'teacher@gmail.com');
    await page.goto('/blog');
    await expect(page.locator('.icon-rail')).toBeVisible();
    await expect(page.locator('.rail-nav a', { hasText: 'Blog' })).toBeVisible();
    await expect(page.locator('.rail-nav a', { hasText: 'Forum' })).toBeVisible();

    for (const width of [1280, 1024]) {
      const height = 620;
      await page.setViewportSize({ width, height });

      await expectWithinViewport(page.locator('.icon-rail'), height);
      await expectWithinViewport(page.locator('.rail-bell__btn'), height);
      await expectWithinViewport(page.locator('.rail-avatar__btn'), height);

      const navMetrics = await page.locator('.rail-nav').evaluate((el) => ({
        scrollHeight: el.scrollHeight,
        clientHeight: el.clientHeight,
      }));
      expect(navMetrics.scrollHeight).toBeLessThanOrEqual(navMetrics.clientHeight + 1);
    }
  });
});
