import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

let fixture;

test.beforeAll(() => {
    const script = String.raw`
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('testing') || Illuminate\Support\Facades\DB::connection()->getDatabaseName() !== 'sat_app_testing') {
    throw new RuntimeException('Commerce browser fixtures require the isolated testing database.');
}
Illuminate\Support\Facades\DB::beginTransaction();
App\Models\CommerceOffer::whereHas('test', fn ($query) => $query->where('title', 'like', 'Commerce %'))->update(['listed' => false, 'is_free' => false]);
$admin = App\Models\User::where('email', 'admin@gmail.com')->firstOrFail();
$student = App\Models\User::factory()->create(['role' => 'student', 'email' => 'commerce.'.Illuminate\Support\Str::uuid().'@example.test', 'email_verified_at' => now()]);
$offers = [];
foreach (['Commerce practice A', 'Commerce practice B', 'Commerce replacement', 'Commerce free practice', 'Commerce replacement second'] as $index => $title) {
    $test = Tests\Support\ScoringFormBuilder::normalFull($title);
    $test->forceFill(['is_public' => true, 'created_by' => $admin->id])->save();
    $ids = $test->sections()->with('modules.questions')->get()->flatMap->modules->flatMap->questions->pluck('id')->unique();
    $passage = App\Models\Passage::create(['content' => 'This is the source passage for the isolated browser practice fixture.']);
    Illuminate\Support\Facades\DB::table('questions')->whereIn('id', $ids)->update(['is_complete' => true, 'skill_domain' => 'algebra']);
    Illuminate\Support\Facades\DB::table('questions')->whereIn('id', $ids)->where('section_type', 'reading_writing')->update(['passage_id' => $passage->id, 'skill_domain' => 'craft_and_structure']);
    Illuminate\Support\Facades\DB::table('question_explanations')->insert($ids->map(fn ($id) => ['question_id' => $id, 'explanation' => 'A worked explanation for this practice item.', 'created_at' => now(), 'updated_at' => now()])->all());
    $offers[] = App\Models\CommerceOffer::create(['test_id' => $test->id, 'listed' => true, 'is_free' => $index === 3])->id;
}
App\Models\CommercePlan::query()->update(['listed' => true]);
App\Models\CommerceRelease::updateOrCreate(['month' => now()->format('Y-m')], ['offer_ids' => array_slice($offers, 0, 2), 'replacement_offer_ids' => [$offers[2]], 'published' => true]);
$completed = App\Models\CommerceOrder::where('status', 'paid')->whereNotNull('fulfilled_at')->where('fulfilled_at', '>=', today()->subDays(29))->where('fulfilled_at', '<', today()->addDay());
$baselinePayments = (clone $completed)->where('method', 'payos')->sum('amount_vnd');
$baselinePurchases = (clone $completed)->where('kind', '!=', 'topup')->count();
$baselineReviews = App\Models\CommerceOrder::where('status', 'review')->whereNull('fulfilled_at')->count();
$monitor = App\Models\User::factory()->create(['name' => 'Dashboard Buyer', 'role' => 'student', 'email_verified_at' => now(), 'token_balance' => 51]);
foreach ([['topup', 'payos', 'paid', 100], ['lifetime', 'tokens', 'paid', 49], ['topup', 'payos', 'review', 777]] as [$kind, $method, $status, $tokens]) {
    $order = App\Models\CommerceOrder::create(['ulid' => (string) Illuminate\Support\Str::ulid(), 'user_id' => $monitor->id, 'kind' => $kind, 'method' => $method, 'status' => $status, 'tokens' => $tokens, 'amount_vnd' => $tokens * 1000, 'idempotency_key' => (string) Illuminate\Support\Str::uuid(), 'snapshot' => ['title' => 'Dashboard '.$kind], 'offer_id' => $kind === 'lifetime' ? $offers[0] : null, 'fulfilled_at' => $status === 'paid' ? now() : null, 'review_reason' => $status === 'review' ? 'Isolated payment review fixture' : null]);
    if ($status === 'paid') Illuminate\Support\Facades\DB::table('commerce_token_entries')->insert(['user_id' => $monitor->id, 'order_id' => $order->id, 'tokens' => $kind === 'topup' ? 100 : -49, 'balance_after' => $kind === 'topup' ? 100 : 51, 'reason' => 'Isolated dashboard fixture', 'created_at' => now()]);
    if ($kind === 'lifetime') Illuminate\Support\Facades\DB::table('commerce_accesses')->insert(['user_id' => $monitor->id, 'order_id' => $order->id, 'offer_id' => $offers[0], 'created_at' => now()]);
}
Illuminate\Support\Facades\DB::table('commerce_tutor_requests')->insert(['user_id' => $monitor->id, 'contact' => 'dashboard.parent@example.test', 'message' => 'SAT tutoring support', 'status' => 'new', 'created_at' => now()]);
Illuminate\Support\Facades\DB::commit();
echo json_encode(['offers' => $offers, 'student' => $student->id, 'email' => $student->email, 'monitorEmail' => $monitor->email, 'payments' => $baselinePayments + 100000, 'purchases' => $baselinePurchases + 1, 'reviews' => $baselineReviews + 1]);
`;
    fixture = JSON.parse(execFileSync('php', ['-r', script], {
        encoding: 'utf8',
        env: {
            ...process.env, APP_ENV: 'testing', APP_KEY: process.env.APP_KEY || 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            DB_CONNECTION: 'mysql', DB_DATABASE: 'sat_app_testing', DB_HOST: '127.0.0.1', DB_PORT: '3306',
            DB_USERNAME: process.env.DB_USERNAME || 'root', DB_PASSWORD: process.env.DB_PASSWORD || '',
            COMMERCE_ENABLED: 'true', COMMERCE_PAYMENTS_ENABLED: 'false',
        },
        timeout: 60000,
    }));
});

async function login(page, email) {
    await page.goto('/signin');
    await page.fill('#email', email);
    await page.fill('#password', 'password');
    await page.click('#submitBtn');
    await page.waitForURL((url) => !url.pathname.includes('/signin'));
}

async function capture(page, testInfo, name, focus = null, widths = [1440, 390]) {
    for (const width of widths) {
        await page.setViewportSize({ width, height: 960 });
        if (focus) await focus.scrollIntoViewIfNeeded();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
        await page.screenshot({ path: testInfo.outputPath(`${name}-${width}.png`), animations: 'disabled' });
    }
}

test('public catalog and dynamic free selection work at desktop and phone widths', async ({ page }, testInfo) => {
    await page.goto('/store');
    await expect(page.getByRole('heading', { name: 'SAT practice, your way.' })).toBeVisible();
    await expect(page.locator(`#offer-${fixture.offers[0]}`)).toContainText('49 tokens');
    await expect(page.locator(`#offer-${fixture.offers[0]}`)).toContainText('20 tokens');
    await expect(page.locator(`#offer-${fixture.offers[0]}`)).toContainText('Repeat attempts: 10 tokens each.');
    expect(await page.locator('#plans').evaluate((el) => el.getBoundingClientRect().top)).toBeLessThan(await page.locator('#tests').evaluate((el) => el.getBoundingClientRect().top));
    await capture(page, testInfo, 'store', null, [1440, 900, 768, 390]);
    await capture(page, testInfo, 'store-prices', page.locator(`#offer-${fixture.offers[0]}`));
    await page.setViewportSize({ width: 1440, height: 960 });
    await page.goto('/');
    await expect(page.locator('header').getByRole('link', { name: 'Practice store', exact: true })).toHaveCount(0);
    const rwHeight = await page.locator('.public-device').evaluate((el) => el.getBoundingClientRect().height);
    await page.getByRole('tab', { name: 'Math', exact: true }).click();
    const mathHeight = await page.locator('.public-device').evaluate((el) => el.getBoundingClientRect().height);
    await page.getByRole('button', { name: /B\s*20 practice packets/ }).click();
    const mathFeedbackHeight = await page.locator('.public-device').evaluate((el) => el.getBoundingClientRect().height);
    expect(Math.abs(rwHeight - mathHeight)).toBeLessThanOrEqual(1);
    expect(Math.abs(rwHeight - mathFeedbackHeight)).toBeLessThanOrEqual(1);
    await expect(page.locator('.public-device__feedback')).toContainText('Choice B is correct');
    await page.getByRole('button', { name: 'Mark for Review' }).click();
    await expect(page.getByRole('button', { name: 'Marked for Review' })).toHaveAttribute('aria-pressed', 'true');
    await capture(page, testInfo, 'landing', page.locator('.public-hero'), [1440, 390]);
    await page.goto('/classes');
    await expect(page.getByRole('heading', { name: 'SAT Foundation', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'SAT Intensive', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: '1-on-1 Tutoring', exact: true })).toBeVisible();
    await capture(page, testInfo, 'classes', page.locator('#tracks'), [1440, 768, 390]);
    await page.goto('/try');
    await expect(page.locator('body')).toHaveClass('public-site');
    await expect(page.getByRole('heading', { name: 'Commerce free practice' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Commerce practice A', exact: true })).toHaveCount(0);
    await capture(page, testInfo, 'trial');
});

test('administrator grants audited tokens and learner purchases lifetime access and a plan', async ({ browser }, testInfo) => {
    test.slow();
    const admin = await browser.newPage();
    await login(admin, 'admin@gmail.com');
    await admin.goto('/admin/commerce');
    await expect(admin.getByRole('heading', { name: 'Commerce overview', exact: true })).toBeVisible();
    const metrics = admin.locator('.commerce-metrics');
    await expect(metrics.getByRole('link', { name: 'Completed online payments', exact: true }).locator('..').locator('..').locator('dd').first()).toHaveText(fixture.payments.toLocaleString('en-US') + ' VND');
    await expect(metrics.getByRole('link', { name: 'Completed product purchases', exact: true }).locator('..').locator('..').locator('dd').first()).toHaveText(String(fixture.purchases));
    await expect(admin.getByRole('heading', { name: 'Manual token adjustment', exact: true })).toHaveCount(0);
    await capture(admin, testInfo, 'admin-overview');
    await capture(admin, testInfo, 'admin-overview-metrics', metrics);
    await capture(admin, testInfo, 'admin-overview-chart', admin.locator('.commerce-chart-panel'));
    await metrics.getByRole('link', { name: 'Completed online payments', exact: true }).click();
    await expect(admin).toHaveURL(/basis=completed/);
    await admin.getByRole('searchbox', { name: 'Search', exact: true }).fill(fixture.monitorEmail);
    await admin.getByRole('button', { name: 'Apply filters', exact: true }).click();
    await expect(admin.locator('.commerce-table tbody tr')).toHaveCount(1);
    await expect(admin.locator('.commerce-table')).toContainText('Dashboard topup');
    await expect(admin.locator('.commerce-table')).not.toContainText('Dashboard lifetime');
    await capture(admin, testInfo, 'admin-orders', admin.locator('.commerce-filters'));
    await admin.getByRole('combobox', { name: 'Reporting period', exact: true }).selectOption('custom');
    await admin.getByLabel('From', { exact: true }).click();
    const fromPopover = admin.locator('#commerce-from-popover');
    await expect(fromPopover).toBeVisible();
    await fromPopover.getByRole('button', { name: 'Previous month', exact: true }).click();
    const fromDay = fromPopover.locator('.ds-datepicker__day:not(.is-outside)').first();
    const targetIso = await fromDay.getAttribute('data-date');
    await fromDay.click();
    await admin.getByLabel('Through', { exact: true }).click();
    const toPopover = admin.locator('#commerce-to-popover');
    await expect(toPopover).toBeVisible();
    for (let i = 0; i < 3; i++) {
        if (await toPopover.locator(`[data-date="${targetIso}"]`).count()) break;
        await toPopover.getByRole('button', { name: 'Previous month', exact: true }).click();
    }
    await toPopover.locator(`[data-date="${targetIso}"]`).click();
    await admin.getByRole('button', { name: 'Apply filters', exact: true }).click();
    await expect(admin.locator('.commerce-table')).toContainText('No orders match these filters.');
    await expect(admin.locator('.commerce-attention').getByRole('link', { name: /payments? to review/ })).toContainText(String(fixture.reviews));
    await admin.goto('/admin/commerce?section=tokens');
    const adjustment = admin.getByRole('heading', { name: 'Manual token adjustment' }).locator('..');
    await adjustment.getByLabel('Account ID', { exact: true }).fill(String(fixture.student));
    await adjustment.getByLabel('Token change').fill('600');
    await adjustment.getByLabel('Reason', { exact: true }).fill('Isolated browser acceptance credit');
    await adjustment.getByRole('button', { name: 'Record adjustment' }).click();
    await expect(admin.getByText('Balance adjusted and recorded in the token ledger.')).toBeVisible();
    await capture(admin, testInfo, 'admin');
    await admin.goto('/admin/commerce?section=offers');
    const offer = admin.locator(`#admin-offer-${fixture.offers[0]}`);
    await offer.locator('summary').click();
    await offer.locator('form').evaluate((form) => { form.noValidate = true; });
    await offer.getByLabel('Lifetime price (tokens)').fill('0');
    await offer.getByRole('button', { name: 'Save offer', exact: true }).click();
    const invalid = admin.locator(`#admin-offer-${fixture.offers[0]}`).getByLabel('Lifetime price (tokens)');
    await expect(invalid).toHaveValue('0');
    await expect(invalid).toHaveAttribute('aria-invalid', 'true');
    await expect(invalid).toBeFocused();
    const errorId = await invalid.getAttribute('aria-describedby');
    await expect(admin.locator(`[id="${errorId}"]`)).toContainText('must be between 1 and 100000');
    await expect(admin.locator('[aria-invalid="true"]')).toHaveCount(1);
    await capture(admin, testInfo, 'admin-errors');
    await admin.goto('/admin/commerce?section=releases#releases');
    const primaryA = admin.locator('#releases input[name="offer_ids[]"][value="' + fixture.offers[0] + '"]');
    const primaryB = admin.locator('#releases input[name="offer_ids[]"][value="' + fixture.offers[1] + '"]');
    await primaryB.uncheck();
    await admin.getByRole('button', { name: 'Save release', exact: true }).click();
    await expect(primaryA).toBeChecked();
    await expect(primaryB).not.toBeChecked();
    await expect(primaryA).toHaveAttribute('aria-invalid', 'true');
    await primaryB.check();
    const replacements = admin.locator('[data-commerce-replacements]');
    await replacements.locator('input[value="' + fixture.offers[4] + '"]').check();
    const moveUp = replacements.locator('input[value="' + fixture.offers[4] + '"]').locator('..').locator('..').getByRole('button', { name: 'Move Commerce replacement second up', exact: true });
    await moveUp.click();
    await admin.getByRole('button', { name: 'Save release', exact: true }).click();
    await expect(admin.getByText('Release saved. Pending deliveries will be retried by the scheduler.')).toBeVisible();
    const saved = admin.locator('[data-commerce-replacements] input:checked');
    await expect(saved.nth(0)).toHaveValue(String(fixture.offers[4]));
    await expect(saved.nth(1)).toHaveValue(String(fixture.offers[2]));
    await capture(admin, testInfo, 'admin-release', admin.locator('#releases'));
    await admin.close();

    const page = await browser.newPage();
    await page.goto('/store');
    await page.locator(`#offer-${fixture.offers[0]}`).getByRole('link', { name: 'Choose lifetime access', exact: true }).click();
    await expect(page).toHaveURL(/signin/);
    await login(page, fixture.email);
    await expect(page).toHaveURL(/checkout\?.*kind=lifetime/);
    await expect(page.getByRole('heading', { name: 'Commerce practice A', exact: true })).toBeVisible();
    await expect(page.getByText('Current balance', { exact: true }).locator('..').getByText('600 tokens', { exact: true })).toBeVisible();
    await expect(page.getByText('551 tokens', { exact: true })).toBeVisible();
    await capture(page, testInfo, 'checkout');
    await page.getByRole('button', { name: 'Confirm purchase' }).click();
    await expect(page.getByRole('heading', { name: 'Payment complete' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Open this test' })).toHaveAttribute('href', /test_id=/);
    await capture(page, testInfo, 'order');
    await page.getByRole('link', { name: 'View wallet and purchases' }).click();
    await expect(page.getByText('551 tokens', { exact: true })).toBeVisible();
    await expect(page.getByText('Lifetime access · Unlimited retakes')).toBeVisible();
    await capture(page, testInfo, 'wallet', null, [1440, 900, 768, 390]);
    await page.goto('/store');
    await page.getByRole('heading', { name: 'Three-month practice plan' }).locator('..').getByRole('link', { name: 'Choose this plan' }).click();
    await page.getByRole('button', { name: 'Confirm purchase' }).click();
    await expect(page.getByRole('heading', { name: 'Payment complete' })).toBeVisible();
    await page.getByRole('link', { name: 'View wallet and purchases' }).click();
    await expect(page.getByText('302 tokens', { exact: true })).toBeVisible();
    await expect(page.getByText('Commerce replacement second', { exact: true })).toBeVisible();
    await expect(page.getByText('2 tests · Delivered')).toBeVisible();
    await page.close();
});

test('wallet keeps direct payments disabled and validates the top-up minimum and step', async ({ page }, testInfo) => {
    await login(page, 'student2@gmail.com');
    await page.goto('/store');
    await page.locator(`#offer-${fixture.offers[0]}`).getByRole('link', { name: 'Choose lifetime access', exact: true }).click();
    await expect(page.getByText('You need 49 more tokens.', { exact: false })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Continue to secure payment' })).toBeDisabled();
    await capture(page, testInfo, 'checkout-shortfall');
    await page.goto('/wallet');
    await expect(page.locator('#topup-unavailable')).toBeVisible();
    await expect(page.locator('.commerce-topup-controls')).toHaveAttribute('disabled', '');
    const amount = page.getByLabel('Top-up amount (VND)');
    await expect(amount).toHaveAttribute('min', '20000');
    await expect(amount).toHaveAttribute('step', '10000');
    await expect(amount).toBeDisabled();
    await expect(page.getByRole('button', { name: '100k VND', exact: true })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Review top-up' })).toBeDisabled();
    await capture(page, testInfo, 'wallet-topup', page.locator('#topup'), [1440, 900, 768, 390]);
});
