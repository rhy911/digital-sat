import { test, expect } from '@playwright/test';

const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a55sAAAAASUVORK5CYII=', 'base64');
const imageFile = { name: 'graph.png', mimeType: 'image/png', buffer: png };

async function login(page, email = 'teacher@gmail.com') {
  await page.goto('/signin');
  await page.fill('#email', email);
  await page.fill('#password', 'password');
  await page.click('#submitBtn');
  await page.waitForURL((url) => !url.pathname.includes('/signin'));
}

async function write(page) {
  await login(page);
  await page.goto('/blog/create');
  await expect(page.getByRole('textbox', { name: 'Article content' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeEnabled();
  await page.fill('#blog-title', `Media guide ${Date.now()}`);
  await page.getByRole('textbox', { name: 'Article content' }).fill('Start with the graph.');
}

async function deleteArticle(page) {
  await page.getByRole('button', { name: 'Delete', exact: true }).click();
  await page.locator('#modal-delete-post').getByRole('button', { name: 'Delete article', exact: true }).click();
  await expect(page).toHaveURL(/\/blog$/);
}

test('left, center and right alignment follows paragraphs, headings and quotes through preview, save and editing', async ({ page }, testInfo) => {
  test.setTimeout(90000);
  await write(page);
  const editor = page.getByRole('textbox', { name: 'Article content' });
  const left = page.getByRole('button', { name: 'Align left', exact: true });
  const center = page.getByRole('button', { name: 'Align center', exact: true });
  const right = page.getByRole('button', { name: 'Align right', exact: true });
  await editor.fill('Aligned introduction');
  const introduction = editor.locator('p').filter({ hasText: 'Aligned introduction' });
  await expect(left).toHaveAttribute('aria-pressed', 'true');
  await center.click();
  await expect(introduction).toHaveCSS('text-align', 'center');
  await expect(center).toHaveAttribute('aria-pressed', 'true');
  await expect(left).toHaveAttribute('aria-pressed', 'false');
  await editor.press('Control+Shift+l');
  await expect(introduction).toHaveCSS('text-align', 'left');
  await expect(left).toHaveAttribute('aria-pressed', 'true');
  await editor.press('Control+Shift+e');
  await expect(introduction).toHaveCSS('text-align', 'center');
  await editor.press('Control+Shift+r');
  await expect(introduction).toHaveCSS('text-align', 'right');
  await expect(right).toHaveAttribute('aria-pressed', 'true');
  await expect(center).toHaveAttribute('aria-pressed', 'false');
  await expect(left).toHaveAttribute('aria-pressed', 'false');
  await page.getByRole('button', { name: 'Undo', exact: true }).click();
  await expect(introduction).toHaveCSS('text-align', 'center');
  await page.getByRole('button', { name: 'Redo', exact: true }).click();
  await expect(introduction).toHaveCSS('text-align', 'right');
  await editor.press('End');
  await editor.press('Enter');
  await page.keyboard.type('Aligned heading');
  await page.selectOption('#blog-heading', '2');
  const heading = editor.locator('h2').filter({ hasText: 'Aligned heading' });
  await expect(heading).toHaveCSS('text-align', 'right');
  await editor.press('Control+a');
  await left.click();
  await expect(introduction).toHaveCSS('text-align', 'left');
  await expect(heading).toHaveCSS('text-align', 'left');
  await center.click();
  await expect(introduction).toHaveCSS('text-align', 'center');
  await expect(heading).toHaveCSS('text-align', 'center');
  await right.click();
  await expect(introduction).toHaveCSS('text-align', 'right');
  await expect(heading).toHaveCSS('text-align', 'right');
  await heading.click();
  await page.getByRole('button', { name: 'Quote', exact: true }).click();
  await expect(editor.locator('blockquote h2')).toHaveCSS('text-align', 'right');
  await editor.press('Control+End');
  await editor.evaluate((element) => {
    const clipboard = new DataTransfer();
    clipboard.setData('text/html', '<p style="text-align:center;color:red;font-size:30px">Copied centered note</p><p style="text-align:right;color:red">Copied right note</p>');
    element.dispatchEvent(new ClipboardEvent('paste', { clipboardData: clipboard, bubbles: true, cancelable: true }));
  });
  const copied = editor.locator('p').filter({ hasText: 'Copied centered note' });
  await expect(copied).toHaveCSS('text-align', 'center');
  await expect(copied).not.toHaveAttribute('style');
  const copiedRight = editor.locator('p').filter({ hasText: 'Copied right note' });
  await expect(copiedRight).toHaveCSS('text-align', 'right');
  await expect(copiedRight).not.toHaveAttribute('style');
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  await expect(page.locator('[data-preview-content] p').filter({ hasText: 'Aligned introduction' })).toHaveCSS('text-align', 'right');
  await expect(page.locator('[data-preview-content] blockquote h2')).toHaveCSS('text-align', 'right');
  await expect(page.locator('[data-preview-content] p').filter({ hasText: 'Copied centered note' })).toHaveCSS('text-align', 'center');
  await expect(page.locator('[data-preview-content] p').filter({ hasText: 'Copied right note' })).toHaveCSS('text-align', 'right');
  await page.getByRole('button', { name: 'Close preview' }).click();
  if (process.env.CAPTURE_BLOG_UI) {
    await introduction.scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('alignment-desktop.png'), animations: 'disabled' });
  }
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await page.waitForURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
  await expect(page.locator('.blog-prose p').filter({ hasText: 'Aligned introduction' })).toHaveCSS('text-align', 'right');
  await expect(page.locator('.blog-prose blockquote h2')).toHaveCSS('text-align', 'right');
  await page.getByRole('link', { name: 'Edit article', exact: true }).click();
  await expect(introduction).toHaveCSS('text-align', 'right');
  await expect(heading).toHaveCSS('text-align', 'right');
  await expect(copied).toHaveCSS('text-align', 'center');
  await expect(copiedRight).toHaveCSS('text-align', 'right');
  await introduction.click();
  await expect(right).toHaveAttribute('aria-pressed', 'true');
  await left.click();
  await expect(introduction).toHaveCSS('text-align', 'left');
  await expect(heading).toHaveCSS('text-align', 'right');
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await page.waitForURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
  await expect(page.locator('.blog-prose p').filter({ hasText: 'Aligned introduction' })).toHaveCSS('text-align', 'left');
  await deleteArticle(page);
});

test('formatting toggles immediately at an empty cursor and follows subsequent typing', async ({ page }) => {
  await login(page);
  await page.goto('/blog/create');
  const editor = page.getByRole('textbox', { name: 'Article content' });
  const toolbar = page.getByRole('toolbar', { name: 'Article formatting' });
  await editor.click();
  for (const [name, key, tag] of [['Bold', 'b', 'strong'], ['Italic', 'i', 'em'], ['Underline', 'u', 'u']]) {
    const button = toolbar.getByRole('button', { name, exact: true });
    const inactive = await button.evaluate((element) => getComputedStyle(element).backgroundColor);
    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', 'true');
    expect(await button.evaluate((element) => getComputedStyle(element).backgroundColor)).not.toBe(inactive);
    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', 'false');
    await editor.hover();
    await expect(button).toHaveCSS('background-color', inactive);
    await editor.press(`Control+${key}`);
    await expect(button).toHaveAttribute('aria-pressed', 'true');
    await page.keyboard.type(name);
    await expect(editor.locator(tag)).toHaveText(name);
    await editor.press(`Control+${key}`);
    await expect(button).toHaveAttribute('aria-pressed', 'false');
    await page.keyboard.type(' plain ');
    await expect(editor.locator(tag)).toHaveText(name);
  }
  await editor.press('Control+Home');
  await editor.press('ArrowRight');
  await expect(toolbar.getByRole('button', { name: 'Bold', exact: true })).toHaveAttribute('aria-pressed', 'true');
  await editor.press('Control+End');
  await expect(toolbar.getByRole('button', { name: 'Bold', exact: true })).toHaveAttribute('aria-pressed', 'false');
});

test('quote styling matches preview and reading; Enter exits at the cursor and Shift+Enter stays inside', async ({ page }, testInfo) => {
  await write(page);
  const editor = page.getByRole('textbox', { name: 'Article content' });
  const quoteButton = page.getByRole('button', { name: 'Quote', exact: true });
  await editor.fill('Quoted words after cursor');
  await quoteButton.click();
  const quote = editor.locator('blockquote');
  await expect(quoteButton).toHaveAttribute('aria-pressed', 'true');
  await editor.focus();
  await quote.locator('p').evaluate((paragraph) => {
    window.getSelection().collapse(paragraph.firstChild, 1);
    document.dispatchEvent(new Event('selectionchange'));
  });
  await expect(quoteButton).toHaveAttribute('aria-pressed', 'true');
  await editor.press('Enter');
  await expect(quote).toHaveText('Q');
  await expect(editor.locator(':scope > p').first()).toHaveText('uoted words after cursor');
  await expect(quoteButton).toHaveAttribute('aria-pressed', 'false');
  await page.getByRole('button', { name: 'Undo', exact: true }).click();
  await expect(quote).toHaveText('Quoted words after cursor');
  await quote.locator('p').click();
  await editor.press('End');
  await editor.press('Shift+Enter');
  await page.keyboard.type('Still quoted');
  await expect(quote).toContainText('Still quoted');
  await expect(quote.locator('br')).toHaveCount(1);
  await editor.press('Enter');
  await page.keyboard.type('Ordinary paragraph');
  await expect(quote).not.toContainText('Ordinary paragraph');
  await expect(editor.locator(':scope > p').filter({ hasText: 'Ordinary paragraph' })).toBeVisible();
  await quoteButton.click();
  await expect(quoteButton).toHaveAttribute('aria-pressed', 'true');
  await quoteButton.click();
  await expect(quoteButton).toHaveAttribute('aria-pressed', 'false');
  await editor.press('End');
  await editor.press('Enter');
  await quoteButton.click();
  await expect(quoteButton).toHaveAttribute('aria-pressed', 'true');
  await editor.press('Enter');
  await expect(quoteButton).toHaveAttribute('aria-pressed', 'false');
  await expect(quote).toHaveCount(1);

  const style = (element) => {
    const value = getComputedStyle(element);
    return { background: value.backgroundColor, border: value.borderInlineStartColor, width: value.borderInlineStartWidth, size: value.fontSize, fontStyle: value.fontStyle, indent: value.marginInlineStart };
  };
  const quoteStyle = await quote.evaluate(style);
  expect(quoteStyle.width).toBe('1px');
  expect(quoteStyle.indent).toBe('16px');
  expect(quoteStyle.fontStyle).toBe('normal');
  expect(quoteStyle.background).not.toBe('rgba(0, 0, 0, 0)');
  expect(quoteStyle.background).not.toBe(await editor.evaluate((element) => getComputedStyle(element).backgroundColor));
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  const previewQuote = page.locator('[data-preview-content] blockquote');
  await expect(previewQuote).toBeVisible();
  expect(await previewQuote.evaluate(style)).toEqual(quoteStyle);
  await page.getByRole('button', { name: 'Close preview' }).click();
  if (process.env.CAPTURE_BLOG_UI) {
    await quote.scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('quote-desktop.png'), animations: 'disabled' });
    await page.setViewportSize({ width: 390, height: 800 });
    await expect.poll(async () => {
      const bounds = await page.locator('.icon-rail').boundingBox();
      return bounds.x + bounds.width;
    }).toBeLessThanOrEqual(1);
    await quote.scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('quote-mobile.png'), animations: 'disabled' });
  }
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await page.waitForURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
  expect(await page.locator('.blog-prose blockquote').evaluate(style)).toEqual(quoteStyle);
  await expect(page.locator('.blog-prose blockquote')).not.toContainText('Ordinary paragraph');
  await deleteArticle(page);
});

test('formatting follows the text selection, keyboard shortcuts and normal document editing', async ({ page }) => {
  test.setTimeout(120000);
  await write(page);
  const editor = page.getByRole('textbox', { name: 'Article content' });
  const toolbar = page.getByRole('toolbar', { name: 'Article formatting' });
  const tool = (name) => toolbar.getByRole('button', { name, exact: true });
  await editor.fill('Select this phrase');
  await editor.press('Control+a');
  const inactiveColor = await tool('Bold').evaluate((button) => getComputedStyle(button).backgroundColor);
  for (const name of ['Bold', 'Italic', 'Underline']) {
    await tool(name).click();
    await expect(tool(name)).toHaveAttribute('aria-pressed', 'true');
  }
  for (const tag of ['strong', 'em', 'u']) await expect(editor.locator(tag)).toHaveText('Select this phrase');
  expect(await tool('Bold').evaluate((button) => getComputedStyle(button).backgroundColor)).not.toBe(inactiveColor);
  for (const [key, tag] of [['b', 'strong'], ['i', 'em'], ['u', 'u']]) {
    await editor.press(`Control+${key}`);
    await expect(editor.locator(tag)).toHaveCount(0);
  }
  await editor.press('Control+Home');
  await editor.press('Shift+End');
  for (const level of ['2', '3', '0']) {
    await page.selectOption('#blog-heading', level);
    await expect(editor.locator(level === '0' ? 'p' : `h${level}`).filter({ hasText: 'Select this phrase' })).toHaveText('Select this phrase');
    await expect(page.locator('#blog-heading')).toHaveValue(level);
  }
  await tool('Quote').click();
  await expect(editor.locator('blockquote')).toContainText('Select this phrase');
  await tool('Quote').click();
  await expect(editor.locator('blockquote')).toHaveCount(0);
  await editor.press('Control+k');
  await page.fill('#blog-url', 'https://example.com/guide');
  await page.locator('[data-url-dialog]').getByRole('button', { name: 'Apply', exact: true }).click();
  await expect(editor).toBeFocused();
  await expect(editor.locator('a')).toHaveText('Select this phrase');
  await expect(editor.locator('a')).toHaveAttribute('href', 'https://example.com/guide');
  await editor.press('Control+k');
  await expect(page.locator('#blog-url')).toHaveValue('https://example.com/guide');
  await page.locator('[data-link-remove]').click();
  await expect(editor.locator('a')).toHaveCount(0);

  await tool('Bullet list').click();
  await expect(editor.locator('ul')).toHaveCSS('list-style-type', 'disc');
  await expect(editor.locator('ul > li').first()).toHaveCSS('display', 'list-item');
  await editor.press('Control+Home');
  await editor.press('End');
  await editor.press('Enter');
  await page.keyboard.type('Second item');
  await editor.press('Tab');
  await expect(editor.locator('ul ul')).toHaveCSS('list-style-type', 'circle');
  await editor.press('Shift+Tab');
  await expect(editor.locator('ul ul')).toHaveCount(0);
  await tool('Numbered list').click();
  await expect(editor.locator('ol')).toHaveCSS('list-style-type', 'decimal');
  await expect(editor.locator('ol > li').first()).toHaveCSS('display', 'list-item');
  await expect(editor.locator('ol > li')).toHaveCount(2);
  await editor.press('Enter');
  await editor.press('Enter');
  await expect(tool('Numbered list')).toHaveAttribute('aria-pressed', 'false');

  await tool('Table').click();
  await expect(editor.locator('tr')).toHaveCount(3);
  await page.getByRole('button', { name: 'Add row', exact: true }).click();
  await expect(editor.locator('tr')).toHaveCount(4);
  await page.getByRole('button', { name: 'Add column', exact: true }).click();
  await expect(editor.locator('tr').first().locator('th, td')).toHaveCount(4);
  await page.getByRole('button', { name: 'Delete row', exact: true }).click();
  await expect(editor.locator('tr')).toHaveCount(3);
  await page.getByRole('button', { name: 'Delete column', exact: true }).click();
  await expect(editor.locator('tr').first().locator('th, td')).toHaveCount(3);
  await page.getByRole('button', { name: 'Delete table', exact: true }).click();
  await expect(editor.locator('table')).toHaveCount(0);
  await tool('Undo').click();
  await expect(editor.locator('table')).toHaveCount(1);
  await tool('Redo').click();
  await expect(editor.locator('table')).toHaveCount(0);
  await editor.press('Control+End');
  await editor.press('Control+u');
  await page.keyboard.type('Saved formatting');
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await page.waitForURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
  await expect(page.locator('.blog-prose u')).toHaveText('Saved formatting');
  await expect(page.locator('.blog-prose ol')).toHaveCSS('list-style-type', 'decimal');
  await deleteArticle(page);
});

test('cover picker supports keyboard selection, local retry, replacement by drop and removal', async ({ page }, testInfo) => {
  test.setTimeout(90000);
  await write(page);
  const chooser = page.getByRole('button', { name: 'Choose cover', exact: true });
  await expect(page.locator('[data-thumbnail-description]')).toBeHidden();
  let attempts = 0;
  await page.route('**/blog/media', (route) => ++attempts === 1
    ? route.fulfill({ status: 503, contentType: 'text/html', body: 'Unavailable' }) : route.continue());
  await chooser.focus();
  const choosing = page.waitForEvent('filechooser');
  await chooser.press('Enter');
  await (await choosing).setFiles(imageFile);
  await expect(page.locator('[data-thumbnail-uploads]')).toContainText('Please retry');
  await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeDisabled();
  await page.locator('[data-thumbnail-uploads]').getByRole('button', { name: 'Retry', exact: true }).click();
  await expect(page.locator('[data-thumbnail-preview]')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Replace cover', exact: true })).toBeVisible();
  await expect(page.locator('[data-thumbnail-uploads]')).toBeHidden();
  const first = await page.locator('[name="thumbnail_media_id"]').inputValue();
  await page.locator('[data-thumbnail-drop]').evaluate((target, base64) => {
    const data = new DataTransfer();
    data.items.add(new File([Uint8Array.from(atob(base64), (character) => character.charCodeAt(0))], 'replacement.png', { type: 'image/png' }));
    target.dispatchEvent(new DragEvent('drop', { dataTransfer: data, bubbles: true, cancelable: true }));
  }, png.toString('base64'));
  await expect(page.locator('[name="thumbnail_media_id"]')).not.toHaveValue(first);
  await page.fill('#blog-thumbnail-alt', 'Cover description');
  if (process.env.CAPTURE_BLOG_UI) {
    await page.locator('[data-thumbnail-drop]').scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('cover-selected.png'), animations: 'disabled' });
  }
  await page.getByRole('button', { name: 'Remove cover', exact: true }).click();
  await expect(page.locator('[name="thumbnail_media_id"]')).toHaveValue('');
  await expect(page.locator('[data-thumbnail-preview]')).toBeHidden();
  await expect(page.locator('[data-thumbnail-description]')).toBeHidden();
  await expect(chooser).toBeVisible();
  for (const width of [320, 390, 768, 1280]) {
    await page.setViewportSize({ width, height: 882 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    if (process.env.CAPTURE_BLOG_UI && [390, 1280].includes(width)) {
      await page.locator('[data-thumbnail-drop]').scrollIntoViewIfNeeded();
      await page.screenshot({ path: testInfo.outputPath(`cover-empty-${width}.png`), animations: 'disabled' });
    }
  }
  await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeEnabled();
});

test('HTML authoring preserves pasted structure, media, formulas, preview and private draft access', async ({ page, browser }, testInfo) => {
  test.setTimeout(120000);
  await page.setViewportSize({ width: 1280, height: 800 });
  await write(page);
  await page.getByRole('textbox', { name: 'Article content' }).focus();
  await page.evaluate(() => {
    const clipboard = new DataTransfer();
    clipboard.setData('text/html', '<h2 style="color:red;font-family:Arial">Graph strategy</h2><p><strong>Read the axes</strong> before solving.</p><table><tbody><tr><td>A</td><td>B</td></tr></tbody></table><figure data-blog-image="01KAXXXXXXXXXXXXXXXXXXXXXX"><img src="https://example.test/linked.png"></figure>');
    document.querySelector('.tiptap').dispatchEvent(new ClipboardEvent('paste', { clipboardData: clipboard, bubbles: true, cancelable: true }));
  });
  await expect(page.locator('.tiptap h2')).toHaveText('Graph strategy');
  await expect(page.locator('.tiptap strong')).toHaveText('Read the axes');
  await expect(page.locator('.tiptap h2')).not.toHaveAttribute('style');
  await expect(page.locator('.tiptap table')).toHaveCount(1);
  await expect(page.locator('.tiptap figure')).toHaveCount(0);
  await page.getByRole('textbox', { name: 'Article content' }).press('Control+End');
  const graph = await page.evaluate(() => {
    const canvas = document.createElement('canvas');
    canvas.width = 640; canvas.height = 360;
    const context = canvas.getContext('2d');
    context.fillStyle = '#fff'; context.fillRect(0, 0, 640, 360);
    context.strokeStyle = '#d8dfeb';
    for (let x = 40; x < 640; x += 40) { context.beginPath(); context.moveTo(x, 0); context.lineTo(x, 360); context.stroke(); }
    for (let y = 40; y < 360; y += 40) { context.beginPath(); context.moveTo(0, y); context.lineTo(640, y); context.stroke(); }
    context.strokeStyle = '#10234a'; context.lineWidth = 2;
    context.beginPath(); context.moveTo(40, 320); context.lineTo(600, 320); context.moveTo(80, 340); context.lineTo(80, 30); context.stroke();
    context.strokeStyle = '#2f5bea'; context.lineWidth = 4;
    context.beginPath(); context.moveTo(80, 300); context.quadraticCurveTo(300, 280, 560, 60); context.stroke();
    context.fillStyle = '#10234a'; context.font = '20px sans-serif'; context.fillText('SAT coordinate graph', 180, 35);
    return canvas.toDataURL('image/png').split(',')[1];
  });
  const graphFile = { ...imageFile, buffer: Buffer.from(graph, 'base64') };
  await page.locator('[data-thumbnail-file]').setInputFiles(graphFile);
  await expect(page.locator('[data-thumbnail-preview]')).toBeVisible();
  await page.fill('#blog-thumbnail-alt', 'Graph cover');
  await page.locator('[data-image-file]').setInputFiles(graphFile);
  await expect(page.locator('.tiptap figure')).toHaveCount(1);
  await page.getByRole('button', { name: 'Undo', exact: true }).click();
  await expect(page.locator('.tiptap figure')).toHaveCount(0);
  await page.getByRole('button', { name: 'Redo', exact: true }).click();
  await expect(page.locator('.tiptap figure')).toHaveCount(1);
  await page.locator('.tiptap figure').click();
  await page.fill('#blog-image-alt', 'A coordinate graph');
  await page.fill('#blog-image-caption', 'Compare both axes.');
  await page.getByRole('button', { name: 'Apply image details' }).click();
  await expect(page.locator('.tiptap figcaption')).toHaveText('Compare both axes.');

  await page.getByRole('button', { name: 'Insert formula', exact: true }).click();
  await page.fill('#blog-latex', '\\frac{1}{2}x^2');
  await page.selectOption('#blog-math-type', 'block');
  await page.getByRole('button', { name: 'Apply formula' }).click();
  await page.locator('.tiptap [data-blog-math]').press('Enter');
  await page.fill('#blog-latex', '\\frac{1}{2}x^2 + 1');
  await page.getByRole('button', { name: 'Apply formula' }).click();
  await expect(page.locator('.tiptap .katex')).toBeVisible();
  await page.getByRole('button', { name: 'Insert video', exact: true }).click();
  await page.fill('#blog-url', 'https://youtu.be/dQw4w9WgXcQ');
  await page.locator('[data-url-dialog]').getByRole('button', { name: 'Apply', exact: true }).click();
  if (process.env.CAPTURE_BLOG_UI) {
    await page.locator('.blog-editor-toolbar').scrollIntoViewIfNeeded();
    await page.screenshot({ path: testInfo.outputPath('editor-desktop.png'), fullPage: true, animations: 'disabled' });
  }
  for (const width of [320, 390, 768, 1280]) {
    await page.setViewportSize({ width, height: 800 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    if (width <= 640) await expect.poll(async () => {
      const bounds = await page.locator('.icon-rail').boundingBox();
      return bounds.x + bounds.width;
    }).toBeLessThanOrEqual(1);
    if (width === 390 && process.env.CAPTURE_BLOG_UI) {
      await page.locator('.blog-editor-toolbar').scrollIntoViewIfNeeded();
      await page.screenshot({ path: testInfo.outputPath('editor-mobile.png'), fullPage: true, animations: 'disabled' });
    }
  }
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  const preview = page.locator('[data-preview-dialog]');
  await expect(preview).toBeVisible();
  await expect(preview.locator('figcaption')).toHaveText('Compare both axes.');
  await expect(preview.locator('iframe')).toHaveCount(0);
  await page.route('https://www.youtube-nocookie.com/embed/**', (route) => route.fulfill({ contentType: 'text/html', body: '<p>Video player</p>' }));
  await preview.getByRole('button', { name: 'Load YouTube player' }).click();
  await expect(preview.locator('iframe')).toHaveAttribute('src', /autoplay=0/);
  await page.getByRole('button', { name: 'Close preview' }).click();
  await expect(page).toHaveURL(/\/blog\/create$/);
  await page.getByRole('button', { name: 'Publish', exact: true }).click();
  await page.waitForURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
  const articleUrl = page.url();
  await expect(page.locator('.community-prose .katex')).toBeVisible();
  await expect(page.locator('.community-prose figcaption')).toHaveText('Compare both axes.');
  await expect(page.locator('.community-prose iframe')).toHaveCount(0);
  const imageUrl = await page.locator('.blog-cover').getAttribute('src');
  await page.locator('.community-prose figure img').press('Enter');
  await expect(page.getByRole('dialog', { name: 'Enlarged article image' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('.community-prose figure img')).toBeFocused();

  const student = await browser.newPage();
  await login(student, 'student1@gmail.com');
  expect((await student.request.get(imageUrl)).status()).toBe(200);
  await student.goto('/home');
  await expect(student.locator('.home-feature-link__image')).toHaveCSS('object-fit', 'cover');
  await student.goto('/blog');
  await expect(student.locator('.blog-featured-card .blog-card-thumbnail')).toBeVisible();
  await page.getByRole('link', { name: 'Edit article' }).click();
  await expect(page.locator('.tiptap figure')).toHaveCount(1);
  await expect(page.locator('.tiptap [data-blog-math]')).toHaveAttribute('data-latex', '\\frac{1}{2}x^2 + 1');
  await page.getByRole('button', { name: 'Move to draft', exact: true }).click();
  await page.waitForURL(articleUrl);
  expect((await student.request.get(imageUrl)).status()).toBe(403);
  await student.close();
  await deleteArticle(page);
});

test('upload retry retains text and anchors follow edits; clipboard and drop insert one image each', async ({ page }) => {
  test.setTimeout(90000);
  await write(page);
  let release;
  const gate = new Promise((resolve) => { release = resolve; });
  let attempts = 0;
  await page.route('**/blog/media', async (route) => {
    attempts++;
    if (attempts === 1) return route.fulfill({ status: 503, contentType: 'text/html', body: '<html>Temporary failure</html>' });
    if (attempts === 2) await gate;
    return route.continue();
  });
  await page.locator('[data-image-file]').setInputFiles(imageFile);
  await expect(page.locator('[data-upload-list]')).toContainText('Your article is still here');
  await expect(page.getByRole('button', { name: 'Save draft', exact: true })).toBeDisabled();
  await page.locator('[data-upload-list]').getByRole('button', { name: 'Retry', exact: true }).click();
  const editor = page.getByRole('textbox', { name: 'Article content' });
  await editor.press('Control+Home');
  await page.keyboard.type('Added while uploading. ');
  release();
  await expect(page.locator('.tiptap figure')).toHaveCount(1);
  await expect(editor).toContainText('Added while uploading.');
  await page.evaluate((base64) => {
    const bytes = Uint8Array.from(atob(base64), (character) => character.charCodeAt(0));
    const clipboard = new DataTransfer();
    clipboard.items.add(new File([bytes], 'pasted.png', { type: 'image/png' }));
    document.querySelector('.tiptap').dispatchEvent(new ClipboardEvent('paste', { clipboardData: clipboard, bubbles: true, cancelable: true }));
  }, png.toString('base64'));
  await expect(page.locator('.tiptap figure')).toHaveCount(2);
  await page.evaluate((base64) => {
    const bytes = Uint8Array.from(atob(base64), (character) => character.charCodeAt(0));
    const data = new DataTransfer();
    data.items.add(new File([bytes], 'dropped.png', { type: 'image/png' }));
    const editor = document.querySelector('.tiptap');
    const bounds = editor.getBoundingClientRect();
    editor.dispatchEvent(new DragEvent('drop', { dataTransfer: data, clientX: bounds.x + 30, clientY: bounds.y + 20, bubbles: true, cancelable: true }));
  }, png.toString('base64'));
  await expect(page.locator('.tiptap figure')).toHaveCount(3);
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await page.waitForURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
  await expect(page.locator('.community-prose figure')).toHaveCount(3);
  await expect(page.locator('.community-prose')).toContainText('Added while uploading.');
  await deleteArticle(page);
});

test('removed failed uploads recover through Undo and Redo before retrying and saving', async ({ page }) => {
  await write(page);
  await page.route('**/blog/media', (route) => route.fulfill({ status: 503, json: { message: 'Upload failed.' } }));
  const list = page.locator('[data-upload-list]');
  const save = page.getByRole('button', { name: 'Save draft', exact: true });
  await page.locator('[data-image-file]').setInputFiles(imageFile);
  await expect(list.getByRole('button', { name: 'Retry', exact: true })).toBeVisible();
  await list.getByRole('button', { name: 'Remove', exact: true }).click();
  await expect(page.locator('.tiptap [data-blog-upload]')).toHaveCount(0);
  await expect(save).toBeEnabled();
  await page.getByRole('button', { name: 'Undo', exact: true }).click();
  await expect(page.locator('.tiptap [data-blog-upload]')).toHaveCount(1);
  await expect(list.getByRole('button', { name: 'Retry', exact: true })).toBeVisible();
  await expect(save).toBeDisabled();
  await expect(page.getByRole('button', { name: 'Preview', exact: true })).toBeDisabled();
  await page.getByRole('button', { name: 'Redo', exact: true }).click();
  await expect(list).toBeHidden();
  await expect(save).toBeEnabled();
  await page.getByRole('button', { name: 'Undo', exact: true }).click();
  await expect(save).toBeDisabled();
  await page.unroute('**/blog/media');
  await list.getByRole('button', { name: 'Retry', exact: true }).click();
  await expect(page.locator('.tiptap figure')).toHaveCount(1);
  await expect(save).toBeEnabled();
  await save.click();
  await page.waitForURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
  await expect(page.locator('.blog-prose figure')).toHaveCount(1);
  await expect(page.locator('.blog-prose')).not.toContainText('Image upload:');
  await deleteArticle(page);
});

test('signing in again refreshes CSRF for uploads, preview and saving without losing the draft', async ({ page, context }) => {
  await write(page);
  const formToken = page.locator('[data-blog-editor-form] input[name="_token"]');
  const originalToken = await formToken.inputValue();
  const logout = await context.request.post('/logout', { form: { _token: originalToken }, headers: { Accept: 'application/json' } });
  expect(logout.ok()).toBe(true);
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(page.locator('[data-editor-errors]')).toContainText('another tab');
  const signIn = await context.newPage();
  await login(signIn);
  expect(await signIn.locator('meta[name="csrf-token"]').getAttribute('content')).not.toBe(originalToken);
  await signIn.close();
  await expect(formToken).toHaveValue(originalToken);
  let checked = 0;
  await page.route(/\/blog(?:\/media|\/preview)?$/, async (route) => {
    const request = route.request();
    if (request.method() !== 'POST') return route.continue();
    const headers = await request.allHeaders();
    const cookie = (headers.cookie || '').split('; ').find((value) => value.startsWith('XSRF-TOKEN='));
    expect(Boolean(cookie)).toBe(true);
    expect(headers['x-xsrf-token']).toBe(decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)));
    expect(request.postData()).not.toContain('name="_token"');
    checked++;
    return route.continue();
  });
  await page.locator('[data-image-file]').setInputFiles(imageFile);
  await expect(page.locator('.tiptap figure')).toHaveCount(1);
  await page.getByRole('button', { name: 'Preview', exact: true }).click();
  await expect(page.locator('[data-preview-content]')).toContainText('Start with the graph.');
  await page.getByRole('button', { name: 'Close preview' }).click();
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await page.waitForURL(/\/blog\/[0-9A-HJKMNP-TV-Z]{26}$/);
  expect(checked).toBe(3);
  await page.unroute(/\/blog(?:\/media|\/preview)?$/);
  await expect(page.locator('.blog-prose')).toContainText('Start with the graph.');
  await deleteArticle(page);
});

test('session and validation failures retain HTML; leaving a dirty editor asks for confirmation', async ({ page }) => {
  await write(page);
  await page.route('**/blog', (route) => route.request().method() === 'POST'
    ? route.fulfill({ status: 419, contentType: 'text/html', body: '<html>Expired</html>' }) : route.continue());
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(page.locator('[data-editor-errors]')).toContainText('another tab');
  await expect(page.getByRole('textbox', { name: 'Article content' })).toContainText('Start with the graph.');
  await page.unroute('**/blog');
  await page.route('**/blog', (route) => route.request().method() === 'POST' ? route.abort('failed') : route.continue());
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(page.locator('[data-editor-errors]')).toContainText('Connection failed');
  await expect(page.getByRole('textbox', { name: 'Article content' })).toContainText('Start with the graph.');
  await page.unroute('**/blog');
  await page.route('**/blog', (route) => route.request().method() === 'POST'
    ? route.fulfill({ status: 422, json: { errors: { body: ['An image is unavailable.'] } } }) : route.continue());
  await page.getByRole('button', { name: 'Save draft', exact: true }).click();
  await expect(page.getByRole('textbox', { name: 'Article content' })).toHaveAttribute('aria-invalid', 'true');
  await expect(page.locator('[data-editor-errors]')).toContainText('An image is unavailable.');
  const confirmation = page.waitForEvent('dialog');
  const clicking = page.getByRole('link', { name: 'Cancel', exact: true }).click();
  await (await confirmation).dismiss();
  await clicking;
  await expect(page).toHaveURL(/\/blog\/create$/);
});
