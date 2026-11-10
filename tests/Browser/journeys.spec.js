import { test, expect } from '@playwright/test';

async function loginStudent(page) {
  await page.goto('/signin');
  await page.fill('#email', 'student1@gmail.com');
  await page.fill('#password', 'password');
  await page.click('#submitBtn');
  await page.waitForURL((url) => !url.pathname.includes('/signin'), { timeout: 15000 });
}

async function loginTeacher(page) {
  await page.goto('/signin');
  await page.fill('#email', 'teacher@gmail.com');
  await page.fill('#password', 'password');
  await page.click('#submitBtn');
  await page.waitForURL((url) => !url.pathname.includes('/signin'), { timeout: 15000 });
}

async function loginAdmin(page) {
  await page.goto('/signin');
  await page.fill('#email', 'admin@gmail.com');
  await page.fill('#password', 'password');
  await page.click('#submitBtn');
  await page.waitForURL((url) => !url.pathname.includes('/signin'), { timeout: 15000 });
}

test.describe('Digital SAT Browser Journeys', () => {

  test('Public landing, trial index, and responsive screen-size restriction', async ({ page }) => {
    // Desktop view: landing page renders successfully
    await page.setViewportSize({ width: 1280, height: 800 });
    const response = await page.goto('/');
    expect(response?.status()).toBe(200);
    await expect(page).toHaveTitle(/SAT|Digital/i);

    // Public trial page
    const trialRes = await page.goto('/try');
    expect(trialRes?.status()).toBe(200);

    // Mobile viewport restriction on trial screen size guidance
    await page.setViewportSize({ width: 375, height: 667 });
    await page.goto('/try/screen-size');
    await expect(page.locator('body')).toContainText(/screen|device|desktop|computer|mobile/i);
  });

  test('Guest auth, recovery, and account linking flows render without crash', async ({ page, browser }) => {
    test.setTimeout(60000);
    await page.setViewportSize({ width: 1280, height: 800 });

    // Signin
    const signinRes = await page.goto('/signin');
    expect(signinRes?.status()).toBe(200);
    await expect(page.locator('input[name="email"], input[name="login"]')).toBeVisible();

    // Signup
    const signupRes = await page.goto('/signup');
    expect(signupRes?.status()).toBe(200);
    await expect(page.locator('input[name="email"]')).toBeVisible();

    // Forgot password & delivery recovery flow
    const forgotRes = await page.goto('/forgot');
    expect(forgotRes?.status()).toBe(200);
    await expect(page.locator('input[name="email"]')).toBeVisible();

    // 1. Valid request shows delivery feedback
    await page.fill('input[name="email"]', 'student1@gmail.com');
    await page.click('button[type="submit"]');
    await expect(page.locator('#successMessage, .alert-success').first()).toContainText(/link|email|sent/i, { timeout: 15000 });

    // 2. Retry with invalid input shows validation error feedback
    await page.fill('input[name="email"]', '');
    await page.click('button[type="submit"]');
    await expect(page.locator('#email-error, #errorMessage, .invalid-feedback').first()).toBeVisible();

    // Teacher sets up an exam session for guest candidate join
    const teacherContext = await browser.newContext();
    const teacherPage = await teacherContext.newPage();
    await loginTeacher(teacherPage);
    await teacherPage.goto('/teacher/exam-sessions');

    const testOptionVal = await teacherPage.evaluate(() => {
      const opt = document.querySelector('select[name="test_id"] option:not([value=""])');
      return opt ? opt.value : '4';
    });

    const teacherCsrf = await teacherPage.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));
    const sessionRes = await teacherPage.request.post('/teacher/exam-sessions', {
      headers: { 'X-CSRF-TOKEN': teacherCsrf, 'Accept': 'application/json' },
      form: {
        test_id: testOptionVal,
        title: 'Browser Journey Exam Session',
      },
    });
    expect([200, 302]).toContain(sessionRes.status());

    // Locate the newly created session and extract the share code
    await teacherPage.goto('/teacher/exam-sessions');
    const sessionLink = teacherPage.locator('a:has-text("Browser Journey Exam Session")').first();
    await sessionLink.click();
    await teacherPage.waitForSelector('.exam-hero__code', { timeout: 10000 });
    const sessionCode = (await teacherPage.locator('.exam-hero__code').innerText()).trim();
    expect(sessionCode).toHaveLength(6);

    // 1. Exam session guest join code entry as an unauthenticated guest
    await page.goto('/exam-join');
    await expect(page.locator('body')).toContainText(/code|exam/i);
    await page.fill('input[name="code"]', sessionCode);
    await page.click('button[type="submit"]');

    // 2. Join session form: Enter display name and provision guest attempt
    await page.waitForURL((url) => url.pathname.includes(`/exam-join/${sessionCode}`), { timeout: 15000 });
    await page.fill('#display_name', 'Guest Student Browser');
    await page.click('#examJoinSubmit');

    // Confirm in modal dialog
    await page.locator('button:has-text("I\'m Ready — Start Exam")').click();

    // Guest is redirected into the engine session with active guest attempt
    await page.waitForURL((url) => url.pathname.includes('/engine/session/'), { timeout: 15000 });
    expect(page.url()).toContain('/engine/session/');

    const engineUrl = new URL(page.url());
    const attemptUlid = engineUrl.searchParams.get('attempt');
    expect(attemptUlid).toBeTruthy();

    // 3. Initiate account linking from exam-join to signin
    const linkRes = await page.goto('/exam-join/link-account/signin');
    expect([200, 302]).toContain(linkRes?.status());
    await page.waitForURL((url) => url.pathname.includes('/signin'), { timeout: 15000 });
    expect(page.url()).toContain('/signin');

    // 4. Complete account link by signing into dedicated student account
    await page.fill('#email', 'student2@gmail.com');
    await page.fill('#password', 'password');
    await page.click('#submitBtn');
    await page.waitForURL((url) => !url.pathname.includes('/signin'), { timeout: 15000 });
    expect(page.url()).not.toContain('/signin');

    // 5. Verify transferred ownership on student practice and scores
    const resumedAttemptRes = await page.goto(`/student/practice/${attemptUlid}`);
    expect([200, 302]).toContain(resumedAttemptRes?.status());

    const studentScoresRes = await page.goto('/student/scores');
    expect(studentScoresRes?.status()).toBe(200);

    // Verify teacher exam session roster tracks the candidate attempt
    await teacherPage.reload();
    await expect(teacherPage.locator('.exam-candidate')).toBeVisible();

    // Conclude candidate attempt so teacher-led session does not lock practice attempts
    const forceSubmitForm = teacherPage.locator('form[action*="force-submit"]').first();
    await expect(forceSubmitForm).toHaveCount(1);
    await teacherPage.evaluate(() => {
      const form = document.querySelector('form[action*="force-submit"]');
      if (form) {
        form.dataset.confirmed = 'true';
        form.submit();
      }
    });
    await teacherPage.waitForURL((url) => url.pathname.includes('/teacher/exam-sessions/'), { timeout: 10000 });
    await expect(teacherPage.locator('.exam-candidate')).toContainText('Completed');
    await teacherContext.close();

    // 6. Verify transferred ownership in student scores report for student2
    const scoresReportRes = await page.goto(`/student/scores/${attemptUlid}`);
    expect(scoresReportRes?.status()).toBe(200);
    await expect(page.locator('body')).toBeVisible();

    // Reflection & Score Export PDF download endpoint (verifying HTTP 200, application/pdf, and %PDF magic bytes)
    const exportPdfRes = await page.request.get(`/student/scores/${attemptUlid}/export-pdf`);
    expect(exportPdfRes.status()).toBe(200);
    expect(exportPdfRes.headers()['content-type']).toContain('application/pdf');
    const pdfBytes = await exportPdfRes.body();
    expect(pdfBytes.toString('utf8', 0, 4)).toBe('%PDF');
    expect(pdfBytes.length).toBeGreaterThan(100);

    // Mistake reflection mutation on missed/omitted answer: require answer fixture and assert persistence
    const reviewBtn = page.locator('.js-review-btn[data-answer-id]').first();
    await expect(reviewBtn).toBeVisible();
    const answerId = await reviewBtn.getAttribute('data-answer-id');
    expect(answerId).toBeTruthy();

    const studentCsrf = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));
    const reviewRes = await page.request.patch(`/student/scores/${attemptUlid}/answers/${answerId}/review`, {
      headers: { 'X-CSRF-TOKEN': studentCsrf, 'Accept': 'application/json' },
      data: { error_type: 'conceptual_gap' },
    });
    expect(reviewRes.status()).toBe(200);
    const reviewJson = await reviewRes.json();
    expect(reviewJson.effective_error_type).toBe('conceptual_gap');

    // Reload score report and verify persisted classification in payload and modal
    await page.goto(`/student/scores/${attemptUlid}`);
    const persistedClassification = await page.evaluate((id) => {
      const raw = document.getElementById('score-question-data')?.textContent;
      const map = raw ? JSON.parse(raw) : {};
      return map[id]?.student_error_type;
    }, answerId);
    expect(persistedClassification).toBe('conceptual_gap');

    await page.locator(`.js-review-btn[data-answer-id="${answerId}"]`).first().click();
    await expect(page.locator('#modalErrorType')).toBeVisible();
    await expect(page.locator('#modalErrorType')).toHaveValue('conceptual_gap');

    // 7. Verify unlinked student account (student1) cannot access student2's transferred attempt
    const otherStudentContext = await browser.newContext();
    const otherStudentPage = await otherStudentContext.newPage();
    await loginStudent(otherStudentPage);
    const forbiddenRes = await otherStudentPage.goto(`/student/scores/${attemptUlid}`);
    expect(forbiddenRes?.status()).toBe(403);
    await otherStudentContext.close();
  });

  test('KaTeX safe rendering without trusted HTML execution (F01)', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await loginTeacher(page);
    await page.goto('/admin/teacher/test-builder');

    // Wait until KaTeX runtime is loaded
    await page.waitForFunction(() => typeof window.katex !== 'undefined', { timeout: 15000 });

    // Verify evaluate strictly blocks dangerous script injection via KaTeX
    const result = await page.evaluate(() => {
      return window.katex.renderToString('\\href{javascript:alert(1)}{click me}', { trust: false });
    });

    expect(result).not.toContain('<a ');
    expect(result).not.toContain('href="javascript:');
    expect(result).toContain('#cc0000');
  });

  test('Keyboard navigation and form submission flow', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto('/signin');

    // Tab into email input
    await page.focus('#email');
    await page.keyboard.type('student1@gmail.com');
    await page.keyboard.press('Tab');

    // Focused element must now be password input
    const isPasswordFocused = await page.evaluate(() => document.activeElement?.id === 'password');
    expect(isPasswordFocused).toBe(true);
    await page.keyboard.type('password');

    // Tab through intermediate controls until submit button is focused
    for (let i = 0; i < 5 && await page.evaluate(() => document.activeElement?.id !== 'submitBtn'); i++) {
      await page.keyboard.press('Tab');
    }
    const isSubmitFocused = await page.evaluate(() => document.activeElement?.id === 'submitBtn');
    expect(isSubmitFocused).toBe(true);
    await page.keyboard.press('Enter');

    // Verifies navigation successfully completed purely via keyboard
    await page.waitForURL((url) => url.pathname.includes('/home'), { timeout: 15000 });
    expect(page.url()).toContain('/home');
  });

  test('Admin workflows, question repository, and test builder import views', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await loginAdmin(page);

    // Questions list in admin
    const questionsRes = await page.goto('/admin/questions/list');
    expect(questionsRes?.status()).toBe(200);
    await expect(page.locator('body')).toBeVisible();

    // Test builder view and snapshot endpoint
    const builderRes = await page.goto('/admin/teacher/test-builder');
    expect(builderRes?.status()).toBe(200);

    const snapshotRes = await page.request.get('/admin/teacher/test-builder/snapshot');
    expect([200, 404]).toContain(snapshotRes.status());

    // Recycle bin management endpoint
    const recycleRes = await page.request.get('/admin/recycle-bin');
    expect(recycleRes.status()).toBe(200);
    const recycleData = await recycleRes.json();
    expect(recycleData).toHaveProperty('data');

    // Teacher approvals ledger: require seeded pending teacher, approve, and verify ledger state change
    const appsRes = await page.goto('/admin/teacher-applications');
    expect(appsRes?.status()).toBe(200);

    // Require the seeded pending applicant row
    const pendingRow = page.locator('tr:has-text("teacher_pending@gmail.com")').first();
    await expect(pendingRow).toBeVisible();

    const approveForm = pendingRow.locator('form[action*="/teacher-applications/"]');
    await expect(approveForm).toBeVisible();
    const formAction = await approveForm.getAttribute('action');
    expect(formAction).toBeTruthy();

    const adminCsrf = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));
    const decideRes = await page.request.post(formAction, {
      headers: { 'X-CSRF-TOKEN': adminCsrf, 'Accept': 'application/json' },
      form: { decision: 'approved' },
    });
    expect([200, 302]).toContain(decideRes.status());

    // Persisted result: reload ledger and verify applicant row has left the pending/rejected ledger
    await page.goto('/admin/teacher-applications');
    await expect(page.locator('tr:has-text("teacher_pending@gmail.com")')).toHaveCount(0);
  });

  test('Test engine submission, pause/resume, and deleted-source recovery', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await loginStudent(page);

    // 1. Deleted-source recovery resolves seeded alias with 200 and completed payload (not 404)
    const recoveryRes = await page.request.get('/engine/submit-status/01AN4Z07BY79KA1307SR9X4M88?module_id=1');
    expect(recoveryRes.status()).toBe(200);
    const recoveryJson = await recoveryRes.json();
    expect(recoveryJson.status).toBe('success');
    expect(recoveryJson.test_completed).toBe(true);
    expect(recoveryJson.results_url).toBeDefined();

    const csrfToken = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));

    // 2. Discover available test from practice page
    await page.goto('/student/practice');
    await page.waitForSelector('button[data-test-id]', { timeout: 10000 });
    const testId = await page.locator('button[data-test-id]').first().getAttribute('data-test-id');

    // Start fresh practice attempt
    const startRes = await page.request.post(`/engine/test/start/${testId}`, {
      data: { mode: 'fresh', confirm_fresh: true },
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
    });
    expect(startRes.status()).toBe(200);

    const startData = await startRes.json();
    expect(startData.user_test_id).toBeDefined();
    expect(startData.redirect_url).toBeDefined();

    const userTestId = startData.user_test_id;
    const userTestUlid = startData.user_test_ulid;

    const moduleId = startData.module_id || 4;

    // 3. Claim attempt control
    const claimRes = await page.request.post('/engine/test/control', {
      data: { user_test_id: userTestId, module_id: moduleId, action: 'claim' },
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
    });
    expect(claimRes.status()).toBe(200);
    const claimData = await claimRes.json();
    const token = claimData.token;

    // 4. Test Pause via engine control
    const pauseRes = await page.request.post('/engine/test/control', {
      data: { user_test_id: userTestId, module_id: moduleId, action: 'pause' },
      headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Attempt-Control': token, 'Accept': 'application/json' },
    });
    expect(pauseRes.status()).toBe(200);
    const pauseData = await pauseRes.json();
    const nextToken = pauseData.token || token;

    // 4b. Submitting while paused must be rejected with 409 practice_paused
    const pausedSubmitRes = await page.request.post('/engine/test/submit-module', {
      data: {
        user_test_id: userTestId,
        module_id: moduleId,
        answers: {},
        question_times: {},
        timed_out: false,
      },
      headers: {
        'X-CSRF-TOKEN': csrfToken,
        'X-Attempt-Control': nextToken,
        'Accept': 'application/json',
      },
    });
    expect(pausedSubmitRes.status()).toBe(409);
    const pausedJson = await pausedSubmitRes.json();
    expect(pausedJson.error).toBe('practice_paused');

    // 5. Test Resume via student practice endpoint
    const resumeRes = await page.request.post(`/student/practice/${userTestUlid}/resume`, {
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
    });
    expect([200, 302]).toContain(resumeRes.status());

    // 5b. Resume attempt control in the test engine
    const resumeControlRes = await page.request.post('/engine/test/control', {
      data: { user_test_id: userTestId, module_id: moduleId, action: 'resume' },
      headers: { 'X-CSRF-TOKEN': csrfToken, 'X-Attempt-Control': nextToken, 'Accept': 'application/json' },
    });
    expect(resumeControlRes.status()).toBe(200);
    const resumeControlData = await resumeControlRes.json();
    const resumedToken = resumeControlData.token || nextToken;

    // 6. Test Actual module submission
    const submitRes = await page.request.post('/engine/test/submit-module', {
      data: {
        user_test_id: userTestId,
        module_id: moduleId,
        answers: {},
        question_times: {},
        timed_out: false,
      },
      headers: {
        'X-CSRF-TOKEN': csrfToken,
        'X-Attempt-Control': resumedToken,
        'Accept': 'application/json',
      },
    });
    expect(submitRes.status()).toBe(200);

    // 7. Verify status polling resolves to successful progression or completion
    let pollJson = null;
    for (let i = 0; i < 20; i++) {
      const pollRes = await page.request.get(`/engine/submit-status/${userTestUlid}?module_id=${moduleId}`);
      expect(pollRes.status()).toBe(200);
      pollJson = await pollRes.json();
      if (pollJson.status !== 'scoring') {
        break;
      }
      await page.waitForTimeout(500);
    }
    expect(pollJson.status).toBe('success');
    expect(Boolean(pollJson.next_module_id || pollJson.next_module_url || pollJson.test_completed)).toBe(true);

    // 8. Session page renders cleanly
    await page.goto(startData.redirect_url);
    await expect(page.locator('body')).toBeVisible();
  });

  test('Student Home, practice library, assignments, progress, and empty states (F02)', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });

    // Sign in as student
    await loginStudent(page);
    expect(page.url()).toContain('/home');

    // Student Home renders cleanly
    await expect(page.locator('body')).toContainText(/Practice|SAT|Score/i);

    // Practice Library
    await page.goto('/student/practice');
    expect(page.url()).toContain('/student/practice');
    await expect(page.locator('body')).toBeVisible();

    // Assignments ledger page and empty state guard (F02)
    const assignmentsRes = await page.goto('/student/assignments');
    expect(assignmentsRes?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(/Assignment|Classes|total/i);

    // Classroom filter on assignments (F02: empty classroom filter renders successfully)
    const filteredRes = await page.goto('/student/assignments?classroom=all');
    expect(filteredRes?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(/Assignment|total/i);

    // Student Classroom index
    const classesRes = await page.goto('/student/classes');
    expect(classesRes?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(/Class|Enroll/i);

    // Student Classroom join mutation check
    const studentCsrf = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));
    const joinRes = await page.request.post('/student/classes/join', {
      headers: { 'X-CSRF-TOKEN': studentCsrf, 'Accept': 'application/json' },
      form: { join_code: 'INVALIDX' },
    });
    expect([200, 302, 422]).toContain(joinRes.status());

    // Progress analytics & dossier export
    const progressRes = await page.goto('/student/progress-analytics');
    expect(progressRes?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(/Progress|Score|Goal/i);

    // Progress analytics PDF export with byte verification
    const progressPdfRes = await page.request.get('/student/progress-analytics/export-pdf');
    expect(progressPdfRes.status()).toBe(200);
    expect(progressPdfRes.headers()['content-type']).toContain('application/pdf');
    const progressBytes = await progressPdfRes.body();
    expect(progressBytes.toString('utf8', 0, 4)).toBe('%PDF');
    expect(progressBytes.length).toBeGreaterThan(100);

    // Assignment launch and retry flow
    await page.goto('/student/assignments');
    const assignmentLink = page.locator('a[href*="/student/assignments/"]')
      .filter({ hasText: 'Math Section Homework' }).first();
    await expect(assignmentLink).toBeVisible();
    const assignmentHref = await assignmentLink.getAttribute('href');
    expect(assignmentHref).toBeTruthy();

    const detailRes = await page.goto(assignmentHref);
    expect(detailRes?.status()).toBe(200);
    await expect(page.locator('body')).toContainText('Math Section Homework');

    // 1. Launch or resume Attempt 1
    const startBtn = page.locator('button:has-text("Start attempt 1"), button:has-text("Resume attempt")').first();
    await expect(startBtn).toBeVisible();
    await startBtn.click();
    await expect(page.locator('#global-ready-modal')).toBeVisible();
    await page.locator('#global-ready-modal button[type="submit"]').click();

    // 2. Wait for test engine session to open
    await page.waitForURL((url) => url.pathname.includes('/engine/session/'), { timeout: 15000 });
    const firstAttemptUrl = new URL(page.url());
    const firstAttemptUlid = firstAttemptUrl.searchParams.get('attempt');
    expect(firstAttemptUlid).toBeTruthy();

    const engineState = await page.evaluate(() => ({
      userTestId: window.userTestId,
      userTestUlid: window.userTestUlid,
      moduleId: window.currentModuleId,
    }));
    expect(engineState.userTestId).toBeGreaterThan(0);
    expect(engineState.moduleId).toBeGreaterThan(0);

    // 3. Claim control and complete module submission for Attempt 1
    const engineCsrf = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));
    const claimRes = await page.request.post('/engine/test/control', {
      data: { user_test_id: engineState.userTestId, module_id: engineState.moduleId, action: 'takeover' },
      headers: { 'X-CSRF-TOKEN': engineCsrf, 'Accept': 'application/json' },
    });
    expect(claimRes.status()).toBe(200);
    const claimToken = (await claimRes.json()).token;

    const submitRes = await page.request.post('/engine/test/submit-module', {
      data: {
        user_test_id: engineState.userTestId,
        module_id: engineState.moduleId,
        answers: {},
        question_times: {},
        timed_out: false,
      },
      headers: {
        'X-CSRF-TOKEN': engineCsrf,
        'X-Attempt-Control': claimToken,
        'Accept': 'application/json',
      },
    });
    expect(submitRes.status()).toBe(200);

    // 4. Poll submit status until completed
    for (let i = 0; i < 20; i++) {
      const pollRes = await page.request.get(`/engine/submit-status/${engineState.userTestUlid}?module_id=${engineState.moduleId}`);
      const pollJson = await pollRes.json();
      if (pollJson.status !== 'scoring') {
        expect(pollJson.status).toBe('success');
        expect(pollJson.test_completed).toBe(true);
        break;
      }
      await page.waitForTimeout(500);
    }

    // 5. Return to assignment detail page and verify Attempt 1 completed & retry available
    await page.goto(assignmentHref);
    await expect(page.locator('.status-pill.ok').first()).toContainText('Completed');
    await expect(page.locator('body')).toContainText('Start attempt 2');

    // 6. Launch retry (Attempt 2)
    const retryBtn = page.locator('button:has-text("Start attempt 2")');
    await expect(retryBtn).toBeVisible();
    await retryBtn.click();
    await expect(page.locator('#global-ready-modal')).toBeVisible();
    await page.locator('#global-ready-modal button[type="submit"]').click();

    // 7. Assert the resulting retry Attempt
    await page.waitForURL((url) => url.pathname.includes('/engine/session/'), { timeout: 15000 });
    const retryEngineUrl = new URL(page.url());
    const retryAttemptUlid = retryEngineUrl.searchParams.get('attempt');
    expect(retryAttemptUlid).toBeTruthy();
    expect(retryAttemptUlid).not.toBe(firstAttemptUlid);

    const retryState = await page.evaluate(() => ({
      userTestId: window.userTestId,
      userTestUlid: window.userTestUlid,
    }));
    expect(retryState.userTestUlid).toBe(retryAttemptUlid);
    expect(retryState.userTestId).not.toBe(engineState.userTestId);

    // 8. Return to assignment detail and assert history table lists both Attempt 1 and Attempt 2
    await page.goto(assignmentHref);
    await expect(page.locator('body')).toContainText('Attempt 1');
    await expect(page.locator('body')).toContainText('Attempt 2');

    // Scores history
    const scoresRes = await page.goto('/student/scores');
    expect(scoresRes?.status()).toBe(200);

    // Engine desktop-only restriction page renders for authenticated user
    await page.goto('/engine/unavailable');
    expect(page.url()).toContain('/engine/unavailable');

    // Access restriction: student attempting to access teacher routes must be rejected
    const restrictedRes = await page.goto('/teacher/classes');
    expect([403, 302]).toContain(restrictedRes?.status());
  });

  test('Teacher classroom management, exam sessions, mutations, and authoring runtime (F08, F09)', async ({ page, browser }) => {
    await page.setViewportSize({ width: 1280, height: 800 });

    // Sign in as teacher
    await loginTeacher(page);

    // Teacher classes workspace
    const classesRes = await page.goto('/teacher/classes');
    expect(classesRes?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(/Classroom|Students|Code/i);

    const csrfToken = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));

    // 1. Classroom creation mutation
    const createRes = await page.request.post('/teacher/classes', {
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
      form: { name: 'Browser Journey Class', description: 'Created in browser journey' },
    });
    expect([200, 302]).toContain(createRes.status());

    await page.goto('/teacher/classes');
    await expect(page.locator('body')).toContainText('Browser Journey Class');

    const classLink = page.locator('a.card-title:has-text("Browser Journey Class")').first();
    const classHref = await classLink.getAttribute('href');
    const classUlidMatch = classHref?.match(/\/classes\/([A-Za-z0-9]+)/);
    const classUlid = classUlidMatch ? classUlidMatch[1] : null;

    if (classUlid) {
      // 2. Classroom update mutation
      const updateRes = await page.request.post(`/teacher/classes/${classUlid}`, {
        headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
        form: { _method: 'PUT', name: 'Browser Journey Class Updated', description: 'Updated in browser journey' },
      });
      expect([200, 302]).toContain(updateRes.status());

      // 3. Rotate classroom join code mutation
      const rotateRes = await page.request.post(`/teacher/classes/${classUlid}/rotate-code`, {
        headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
      });
      expect([200, 302]).toContain(rotateRes.status());

      // Visit classroom show page
      await page.goto(`/teacher/classes/${classUlid}`);
      expect(page.url()).toContain(`/teacher/classes/${classUlid}`);
      await expect(page.locator('body')).toContainText('Browser Journey Class Updated');

      const assignableTestId = await page.evaluate(() => {
        const option = document.querySelector('select[name="test_id"] option:not([value=""])')
          || document.querySelector('#assign_test_id option:not([value=""])');
        return option ? option.value : '4';
      });

      // 4. Create class assignment
      const assignRes = await page.request.post(`/teacher/classes/${classUlid}/assignments`, {
        headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
        form: {
          test_id: assignableTestId,
          title: 'Browser Journey Assignment',
          attempt_limit: 2,
        },
      });
      expect([200, 302]).toContain(assignRes.status());

      // 4b. Create classroom announcement mutation
      const annRes = await page.request.post(`/teacher/classes/${classUlid}/announcements`, {
        headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
        form: { body: 'Please review guidelines before starting.' },
      });
      expect([200, 302]).toContain(annRes.status());

      await page.goto(`/teacher/classes/${classUlid}`);
      await expect(page.locator('body')).toContainText('Please review guidelines before starting.');

      // 4c. Create classroom document link mutation with persisted assertion
      const docRes = await page.request.post(`/teacher/classes/${classUlid}/documents`, {
        headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
        form: {
          source_type: 'link',
          title: 'Course Syllabus Link',
          external_url: 'https://example.com/syllabus',
        },
      });
      expect([200, 302]).toContain(docRes.status());

      await page.goto(`/teacher/classes/${classUlid}`);
      await expect(page.locator('body')).toContainText('Course Syllabus Link');
    }

    // Teacher exam sessions
    const examSessionsRes = await page.goto('/teacher/exam-sessions');
    expect(examSessionsRes?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(/Exam Session|Session/i);

    // Teacher assignments
    const teacherAssignmentsRes = await page.goto('/teacher/assignments');
    expect(teacherAssignmentsRes?.status()).toBe(200);

    // Authoring runtime & test builder (F09 Vite bundle initialization)
    const builderRes = await page.goto('/admin/teacher/test-builder');
    expect(builderRes?.status()).toBe(200);

    const snapshotRes = await page.request.get('/admin/teacher/test-builder/snapshot');
    expect(snapshotRes.status()).toBe(200);

    // Verify no dependency initialization error banner is displayed
    const errorBanner = page.locator('#heavyDepsInitError');
    await expect(errorBanner).toHaveCount(0);

    // Delayed-response out-of-order search regression (F08 / dashboard-data.js)
    let resolveFirstSearch = null;
    const firstSearchPending = new Promise(resolve => { resolveFirstSearch = resolve; });

    await page.route('**/admin/questions/list**', async (route) => {
      const url = route.request().url();
      if (url.includes('q=first_slow')) {
        await firstSearchPending;
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: [{ id: 8881, stem: 'Older Stale Question Stem', section_type: 'math', question_type: 'multiple_choice' }],
            last_page: 1,
            total: 1,
          }),
        });
      } else if (url.includes('q=second_fast')) {
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            data: [{ id: 9991, stem: 'Newer Fast Question Stem', section_type: 'math', question_type: 'multiple_choice' }],
            last_page: 1,
            total: 1,
          }),
        });
      } else {
        await route.continue();
      }
    });

    // Switch to questions tab
    await page.click('button[data-bs-target="#questions"]');
    await page.waitForSelector('#questionsTableFilter', { timeout: 10000 });

    // 1. Trigger older slow search
    await page.fill('#questionsTableFilter', 'first_slow');
    await page.click('#questionsTableFilterBtn');

    // 2. Trigger newer fast search immediately
    await page.fill('#questionsTableFilter', 'second_fast');
    await page.click('#questionsTableFilterBtn');

    // Wait for the newer fast search to render in the table
    await expect(page.locator('#questionsTableBody')).toContainText('Newer Fast Question Stem');

    // 3. Resolve older slow search out of order
    resolveFirstSearch();
    await page.waitForTimeout(600);

    // Assert that the newer rows and loading state survived, and stale rows were rejected
    await expect(page.locator('#questionsTableBody')).toContainText('Newer Fast Question Stem');
    await expect(page.locator('#questionsTableBody')).not.toContainText('Older Stale Question Stem');
    const latestJsonStem = await page.evaluate(() => window.__tdLatestListJson?.data?.[0]?.stem);
    expect(latestJsonStem).toBe('Newer Fast Question Stem');

    await page.unroute('**/admin/questions/list**');

    // 5. Content import, publication, and immutable-version behavior
    const generateRes = await page.request.post('/admin/tests/generate-full', {
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
      data: { title: 'Authoring Browser Journey Draft', test_type: 'module_only' },
    });
    expect([200, 201]).toContain(generateRes.status());
    const generateData = await generateRes.json();
    const draftTestId = generateData.data.id;
    const draftModuleId = generateData.data.sections[0].modules[0].id;

    // Content import via bulk questions endpoint
    const importRes = await page.request.post('/admin/questions/bulk', {
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
      data: {
        module_id: draftModuleId,
        items: [
          {
            question_type: 'multiple_choice',
            difficulty: 'medium',
            skill_domain: 'craft_and_structure',
            skill_subdomain: 'words_in_context',
            stem: 'The experimental design proved remarkably ______ in subsequent trials.',
            passage: 'Researchers repeated the procedure five times with identical precision.',
            choices: { A: 'consistent', B: 'ambiguous', C: 'temporary', D: 'sporadic' },
            correct_choice: 'A',
            explanation: 'Consistent aligns with repeating with precision.',
          },
        ],
      },
    });
    expect([200, 201]).toContain(importRes.status());

    // Publish the draft test into a versioned immutable release
    const publishRes = await page.request.put(`/admin/tests/${draftTestId}`, {
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
      data: { status: 'active', is_public: true },
    });
    expect(publishRes.status()).toBe(200);
    const publishData = await publishRes.json();
    expect(publishData.status).toBe('success');
    expect(publishData.data).toBeDefined();
    expect(publishData.data.version_number).toBe(1);

    const publishedTestId = publishData.data.id;
    const publishedModuleId = publishData.data.sections[0].modules[0].id;
    const snapshotQuestionId = publishData.data.sections[0].modules[0].questions[0].id;

    // Immutable version behavior: direct update to published test rejected with 409
    const mutatePublishedRes = await page.request.put(`/admin/tests/${publishedTestId}`, {
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
      data: { title: 'Illegal Mutate' },
    });
    expect(mutatePublishedRes.status()).toBe(409);

    // Immutable version behavior: attaching question to published module rejected with 422
    const attachPublishedRes = await page.request.post('/admin/questions/attach', {
      headers: { 'X-CSRF-TOKEN': csrfToken, 'Accept': 'application/json' },
      data: { question_id: snapshotQuestionId, module_id: publishedModuleId },
    });
    expect(attachPublishedRes.status()).toBe(422);

    // Published test versions list check
    const versionsRes = await page.request.get(`/admin/tests/${draftTestId}/versions`, {
      headers: { 'Accept': 'application/json' },
    });
    expect(versionsRes.status()).toBe(200);

    // 6. Candidate attempt and asynchronous terminal scoring on the newly published release
    const candidateContext = await browser.newContext();
    const candidatePage = await candidateContext.newPage();
    await loginStudent(candidatePage);

    const candidateCsrf = await candidatePage.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'));
    const attemptRes = await candidatePage.request.post(`/engine/test/start/${publishedTestId}`, {
      data: { mode: 'fresh', confirm_fresh: true },
      headers: { 'X-CSRF-TOKEN': candidateCsrf, 'Accept': 'application/json' },
    });
    expect(attemptRes.status()).toBe(200);
    const attemptData = await attemptRes.json();
    const candidateAttemptId = attemptData.user_test_id;
    const candidateAttemptUlid = attemptData.user_test_ulid;

    // Claim controller
    const candidateClaimRes = await candidatePage.request.post('/engine/test/control', {
      data: { user_test_id: candidateAttemptId, module_id: publishedModuleId, action: 'claim' },
      headers: { 'X-CSRF-TOKEN': candidateCsrf, 'Accept': 'application/json' },
    });
    expect(candidateClaimRes.status()).toBe(200);
    const candidateToken = (await candidateClaimRes.json()).token;

    // Terminal module submission: dispatches ScoreModuleJob to background queue
    const termSubmitRes = await candidatePage.request.post('/engine/test/submit-module', {
      data: {
        user_test_id: candidateAttemptId,
        module_id: publishedModuleId,
        answers: {},
        question_times: {},
        timed_out: false,
      },
      headers: {
        'X-CSRF-TOKEN': candidateCsrf,
        'X-Attempt-Control': candidateToken,
        'Accept': 'application/json',
      },
    });
    expect(termSubmitRes.status()).toBe(200);

    // Verify background queue worker resolves terminal scoring to completed status
    let candidatePoll = null;
    for (let i = 0; i < 20; i++) {
      const pollRes = await candidatePage.request.get(`/engine/submit-status/${candidateAttemptUlid}?module_id=${publishedModuleId}`);
      expect(pollRes.status()).toBe(200);
      candidatePoll = await pollRes.json();
      if (candidatePoll.status !== 'scoring') {
        break;
      }
      await candidatePage.waitForTimeout(500);
    }
    expect(candidatePoll.status).toBe('success');
    expect(candidatePoll.test_completed).toBe(true);
    await candidateContext.close();

    // Authoring recycle bin
    const recycleRes = await page.request.get('/admin/recycle-bin');
    expect(recycleRes.status()).toBe(200);
    const recycleData = await recycleRes.json();
    expect(recycleData).toHaveProperty('data');
  });

  test('Profile, Notifications, Blog, Forum, and responsive keyboard operation', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });

    // Sign in as student
    await loginStudent(page);

    // Profile page
    const profileRes = await page.goto('/profile');
    expect(profileRes?.status()).toBe(200);
    await expect(page.locator('#name')).toBeVisible();

    // Notifications page
    const notifRes = await page.goto('/notifications');
    expect(notifRes?.status()).toBe(200);

    // Blog
    const blogRes = await page.goto('/blog');
    expect(blogRes?.status()).toBe(200);

    // Forum
    const forumRes = await page.goto('/forum');
    expect(forumRes?.status()).toBe(200);

    // Responsive layout test on tablet viewport
    await page.setViewportSize({ width: 768, height: 1024 });
    await page.goto('/home');
    await expect(page.locator('body')).toBeVisible();

    // Keyboard navigation: Tab focuses interactive elements
    await page.keyboard.press('Tab');
    const focusedTag = await page.evaluate(() => document.activeElement?.tagName);
    expect(['A', 'BUTTON', 'INPUT', 'SELECT', 'BODY']).toContain(focusedTag);
  });
});
