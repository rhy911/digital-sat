# Live Session Board (main — updated 2026-11-20 by Antigravity)

## Active Streams

### 1. production-remediation-and-cleanup [ready-for-review]
- **Touched scope**: Engine timing/progression, scoring, uploads, assignments, product UI, PHPStan, CI, and `docs/production-remediation-handoff.md`.
- **Local-only**: Committed previously on `minhdev`; push and deployment pending.
- **State**: Break timing synchronizes with server state, retries failures, follows advancement/completion, and rechecks on browser wake. Select errors are visible; redundant model logic was removed.
- **Verification**: The full current tree passed 665 PHP tests (3,015 assertions), 28 JavaScript tests, and Vite (71 modules). Scoped PHPStan/Pint and diff checks passed. Browser/cPanel checks remain pending.
- **Next**: Await push/deployment instructions; use the remediation handoff checklist.

### 2. public-index-and-public-trial [ready-for-review]
- **Touched scope**: Public landing/trial UI, static demo, guest starts/results, auth handoff, shared trial validation, database command guards, and regression tests.
- **Local-only**: Included in the current local commit on `minhdev`; not pushed or deployed. The SQL backup remains untracked and excluded.
- **State**: Public trials provide RW/Math modules and adaptive full practice with strict structure validation, session/IP start locks, and forced continuation of active trials. Demo content contains 6 RW and 6 Math questions; trial titles are masked for guests.
- **State**: Snapshot-backed partial reports gate full analysis/export. Signup/signin merge valid results; signed verification links return to the report and recover expired results/mail failures. Guests cannot enter account dashboards.
- **UI**: Responsive public navigation, shared CTA tokens, realistic question/report examples, 900x500 engine requirement, entry confirmations, custom exit confirmations, disabled-until-selected module starts, keyboard access, and notification badge refinements.
- **Env / DB Sync**: Configure `PUBLIC_TRIAL_*` content ULIDs per environment. `public-trial:prepare-content` derives/validates draft modules; review and publish them separately. Local derived modules and all 49 questions were already reviewed and published; preserve them.
- **Verification**: Covered by the full-tree results above. Latest CSS-only refinement passed Vite and the UI detector. Production browser verification remains pending.
- **Next**: Await review/push instructions; content setup and rollout details are in `docs/public-trial.md`.

### 3. public-trial-retention [ready-for-review]
- **Touched scope**: UTC retention deadlines/index, attempt-specific renewal, guest cookies, IP creation budgets, bounded cleanup command, five-minute scheduler, auth expiry notices, and regression tests.
- **Local-only**: Included in the current local commit on `minhdev`; no application migration or purge performed.
- **State**: Guest trials expire after 30 minutes idle or 24 hours absolute. Browser-session cookies and session-storage backups limit persistence. New attempts share HMAC-keyed IP budgets of 10/10 minutes and 50/hour; resuming existing work uses no creation budget.
- **State**: Atomic renewal cannot shorten newer deadlines. Cleanup rechecks eligibility/locks, preserves shared content and protected identities, advances a bounded guest cursor, and removes expired caches and owned artifacts safely. Valid account merges clear deadlines.
- **Env / DB Sync**: Deploy the additive migration, review `public-trial:purge --initialize --dry-run`, initialize legacy deadlines, then review `public-trial:purge --dry-run` on the intended database. Verify trusted proxies and the five-minute scheduler before enabling `PUBLIC_TRIAL_CLEANUP_ENABLED=true` (default false).
- **Verification**: Included in the full-tree PHP/JS/build results above. Local `digital_sat` trial records were not purged.
- **Next**: Follow `docs/public-trial.md` rollout after deployment authorization.

### 4. test-timer-hardening [ready-for-review]
- **Touched scope**: Server timing/checkpoints, answer deadlines, controller leases/takeover, practice pauses, continuous assignment clocks, browser recovery, legacy conversion, and regression tests.
- **Local-only**: Included in the current local commit on `minhdev`; no migration/conversion applied to application data.
- **State**: Assigned/live exams advance continuously through modules and breaks while absent; only pre-deadline server answers count. Practice pauses and covers questions on hide/disconnect/exit and requires explicit Resume/Continue, including timeout and zero-length breaks.
- **State**: Single-controller tokens protect mutations. Takeover preserves engine initialization; stale heartbeat replies cannot erase rotated tokens. Storage failures cannot block autosave. Dead grace APIs, preview arguments, pause arithmetic, speculative indexes, and duplicate pause handling were removed.
- **Env / DB Sync**: Deploy the additive control migration during maintenance. Review `assignments:convert-paused-clocks --dry-run --max-assignments=100`, convert bounded batches, then review/run `assignments:finalize-expired` before reopening traffic. Resumed module clocks take precedence over historical break receipts; overdue schedules cascade without a reset to now.
- **Verification**: Full PHP 665/3,015 assertions; JavaScript 28; Vite 71 modules; scoped PHPStan 0 errors; scoped Pint and diff checks passed. PHPUnit used only `sat_app_testing`.
- **Next**: Follow `docs/test-timer-hardening-plan.md`; browser/cPanel validation and deployment remain pending.

### 5. dfet-sat-branding [ready-for-review]
- **Touched scope**: Existing brand SVG/PNG assets and manifest, visible Blade branding, public metadata, verification email copy, trial-content labels, and related test expectations.
- **Uncommitted / Local-only**: Branding changes remain uncommitted on `main`; no push or deployment.
- **State**: Brand is DFET SAT; logo tagline is Digital SAT Practice. Original DFET icon pixels are unchanged; PNGs are transparent 900x216. Web/PDF variants, accessible labels, navigation, and landing title/description are synchronized; obsolete split-wordmark CSS was removed.
- **Env / DB Sync**: None. Locked development dependencies were restored locally with `composer install`; dependency manifests are unchanged. No application data was migrated or renamed.
- **Verification**: PHP 34/34 (205 assertions, testing DB only); JavaScript 28/28; Vite 71 modules; scoped PHPStan 0 errors. Pint passed on two clean files; two string-only PHP edits retain identical baseline style findings. Six browser checks passed across landing/signin at 1440/390/320px; UI detector findings were pre-existing.
- **Next**: Await user review/commit.

### 6. unified-auth-experience [ready-for-review]
- **Touched scope**: Unified signin/signup and role routing, verification and password recovery, shared auth tokens/components, guest exam entry and result handoff, teacher application status, route/controller regressions, and auth JavaScript behavior tests.
- **Uncommitted / Local-only**: Auth work remains uncommitted on `main`; existing branding and unrelated dirty changes are preserved. The untracked SQL backup remains excluded.
- **State**: `/signin` is the canonical role-agnostic login and `/signin/form` redirects. Signup is one form with student default and teacher approval notice. Authenticated entry routes through `/dashboard`; verification has explicit Continue and no countdown redirect. AJAX and native forms retain field errors, safe response text, loading recovery, and server-owned resend cooldowns.
- **State**: Password recovery/reset and verification notices use persistent flash messages. Verification instructions remain accurate when mail delivery fails. Guest exam/trial merges and eligible result returns remain covered; pending teachers continue through the dashboard approval gate.
- **Verification**: Full PHP suite passed 672 tests / 3,051 assertions on the implementation state; the final signup delivery-failure copy regression passed separately (1 test / 8 assertions). JavaScript suite passed 34/34; Vite built 71 modules; scoped PHPStan reported no errors; scoped Pint and `git diff --check` passed. Signin, signup, and recovery were inspected at 320, 390, 768, and 1440px with no horizontal overflow; keyboard validation/focus, password toggle, reduced-motion preference, and a 200% CSS zoom simulation were checked. Full browser inspection of authenticated teacher-status and verification-result screens remains unverified. The one Impeccable detector warning is the requested Plus Jakarta Sans font being common.
- **Env / DB Sync**: PHPUnit used `sat_app_testing`; no migrations or application data changes were made. No engine files were intentionally changed.
- **Next**: Await review; do not commit or deploy without instruction.

### 7. guest-reports-and-host-attempt-deletion [ready-for-review]
- **Touched scope**: `GuestExamController`, `ScoreController`, `EnsureEmailIsVerified`, `ExamSessionController`, `ExamSessionService`, `routes/web.php`, `resources/views/guest/result.blade.php` (removed), `resources/views/student/scores/show.blade.php`, `resources/views/teacher/exam-sessions/partials/candidate-rows.blade.php`, `resources/css/shell.css`, and `tests/Feature/ExamSessionTest.php`.
- **Uncommitted / Local-only**: Changes remain uncommitted on `main`; sibling worktree and untracked SQL backup are preserved.
- **State**: Guest completion/result routes redirect directly to the shared detailed report with ownership checks and active-attempt resume preserved. Guests immediately see full question review, scores, analysis, correct answers, explanations, PDF export, and mistake reflection without signup. Navigation rail, score sidebar, and View Progress are hidden for guests, and optional account-link links (sign up/sign in) are surfaced. Attempt deletion replaces reset with `DELETE /teacher/exam-sessions/{examSession}/attempts/{userTest}`; host/admin authorization and session membership are validated; deletion adheres to the cleanup locking pattern with owned locks released; dependent records cascade while users and tests are preserved; and candidates may rejoin while open.
- **Verification**: `ExamSessionTest` passed 49/49 tests (218 assertions); `ScoreReportOverhaulTest` passed 31/31 (200 assertions); `PublicTrialTest` passed 22/22 (166 assertions); `UserTestAnswerReviewTest` passed 2/2 (16 assertions); Unit testsuite passed 129/129 (412 assertions); Node JS suite passed 34/34; Vite built 71 modules; scoped PHPStan reported 0 errors; `git diff --check` passed. Database operations used only `sat_app_testing`.
- **Next**: Await review; keep uncommitted.

### 8. exam-join-start-button-ux [ready-for-review]
- **Touched scope**: `resources/views/guest/join.blade.php`, `resources/css/auth.css`, and `tests/Feature/ExamSessionTest.php`.
- **Uncommitted / Local-only**: Changes remain uncommitted on `main`; sibling worktree and untracked SQL backup are preserved.
- **State**: In the exam join screen (`/exam-join/{code}`), `#examJoinSubmit` is dimmed (`opacity: 0.5`, `cursor: not-allowed`) with `aria-disabled="true"` when guest name input is required and empty. Dynamically toggles brightness and `aria-disabled` as the user types; submission attempts on an empty field focus the input and report validity without submitting. Active state renders at full brightness without `aria-disabled` when the candidate is signed in or initial input exists.
- **Verification**: `ExamSessionTest` passed 49/49 tests (218 assertions); Unit testsuite passed 129/129; Node JS suite passed 35/35; Vite built 71 modules cleanly; `git diff --check` passed. Tested with `sat_app_testing`.
- **Next**: Await review; keep uncommitted.

### 9. break-clock-sync-flash-fix [ready-for-review]
- **Touched scope**: `app/Services/AttemptEngine.php`, `resources/js/test/navigation.js`, and `tests/JavaScript/break.test.js`.
- **Uncommitted / Local-only**: Changes remain uncommitted on `main`; sibling worktree preserved.
- **State**: `scoreAndAdvance` computes and returns `remaining_break_seconds` alongside `break_ends_at`. `navigation.js` passes `remainingSeconds` directly to `showInterSectionBreak()`, eliminating the brief `SYNC` text flash on `#breakTimerDisplay` before the countdown begins.
- **Verification**: Node JS suite passed 35/35 (added immediate rendering assertion); Unit testsuite passed 129/129; scoped PHPStan 0 errors; Vite built 71 modules; `git diff --check` passed.
- **Next**: Await review; keep uncommitted.

### 10. guest-report-redirect-and-button-cleanup [ready-for-review]
- **Touched scope**: `app/Services/AttemptEngine.php`, `resources/js/test/navigation.js`, `resources/views/student/scores/show.blade.php`, and `resources/css/student/scores.css`.
- **Uncommitted / Local-only**: Changes remain uncommitted on `main`; sibling worktree preserved.
- **State**: Root-relative URLs in `completionDestination` (`route(..., false)`) and client-side URL normalization in `navigation.js` prevent host drift to `.env` `APP_URL` (`digital-sat.test`) when testing on localhost/127.0.0.1. Deduplicated report buttons to a single top-bar pair (`Sign Up` and `Sign In`) with inline links in the notice banner; styled `.sd-guest-btn-primary` in brand gold (`#f6b93b` on `#10234a`) and `.sd-guest-btn-secondary` in bordered white, eliminating invisible white-on-white text.
- **Verification**: `ExamSessionTest` passed 49/49 tests (218 assertions); Unit testsuite passed 129/129; Node JS suite passed 35/35; scoped PHPStan reported 0 errors; Vite built 71 modules cleanly; `git diff --check` passed.
- **Next**: Await review; keep uncommitted.

### 11. test-builder-remediation-and-published-versions [ready-for-review]
- **Touched scope**:
  - Models & Migrations: `TestFamily`, `Test`, `Question`, `Section`, `Module`, `ScoreConversionSet`, `Assignment`, `ExamSession`, `2026_11_05_000001_add_test_families_and_published_versioning.php`.
  - Services: `TestManagementService`, `RecycleBinService`, `FormScoringAuditService`, `AssignmentService`, `ExamSessionService`, `BulkQuestionImportService`, `TestStructureService`.
  - Controllers: `Admin\TestController`, `Admin\QuestionController`, `Admin\SectionController`, `Admin\ModuleController`, `Admin\TestBuilderController`, `Admin\ReusableContentController`, `Admin\ScoreConversionController`, `Engine\AttemptController`, `Public\PublicTrialController`, `Teacher\AssignmentController`, `Teacher\ExamSessionController`.
  - Console Commands: `BackfillTestFamiliesAndVersions`, `PurgeRecycleBin`, `NormalizeStoredLatex`, `ClassifyFullTests`.
  - Frontend & Views: `resources/js/test/dashboard/components/bulk-import.js`, `resources/js/test/dashboard/components/builder.js`, `resources/js/test/dashboard/components/sections.js`, `resources/js/test/dashboard/dashboard-data.js`, `resources/js/test/dashboard/index.js`, `resources/views/teacher/assignments/show.blade.php`, `resources/views/teacher/exam-sessions/show.blade.php`, `routes/web.php`.
  - Tests: `tests/Feature/PublishedVersionWorkflowTest.php`, `tests/Feature/TestBuilderAuditRemediationTest.php`, `tests/Feature/TestManagementServiceTest.php`, `tests/Feature/ScoreConversionWorkflowTest.php`, `tests/Feature/TeacherClassManagementTest.php`, `tests/JavaScript/bulk-import-roundtrip.test.mjs`.
- **Uncommitted / Local-only**: Included in the local Test Builder commit on `main`; not pushed or deployed. Sibling worktree preserved.
- **Env / DB Sync**: Deploy the additive versioning migration and review `tests:backfill-families-and-versions --dry-run` before bounded backfill during maintenance. No application database migration or backfill was performed here.
- **State**:
  - All 16 audit findings and frontend duplication resolved.
  - Final restoration fix: shared-module detachment/rehome runs only for permanent deletion. Ordinary soft deletion retains attachments for restoration, with regression coverage for both child-deletion options. Force deletion still preserves other tests' modules and submissions.
  - Relational publishing workflow: `TestFamily` groups mutable draft (`draft_test_id`) and immutable published versions (`version_number !== null`, `is_snapshot = true`), with monotonic version counter.
  - Retired `content_locked_at`, `isContentLocked()`, and `syncContentLock()`.
  - Scoring fingerprinting: `FormScoringAuditService::scoringFingerprint` normalizes form structure, item ordering, content, and IRT parameters independently of physical question IDs, enabling automatic score conversion inheritance upon republish.
  - Assignment & Exam Session `updateVersion` endpoint and service: updates test version only when 0 attempts exist of any status; rejects with 409 conflict when any candidate attempt exists.
  - 7-day UTC superseded retention cleanup in `RecycleBinService` (`--cleanup-superseded-versions`) preserving protected references (attempts, assignments, exam sessions, current published version).
  - Work Package A: Lossless preview-grid roundtrip via `structuredToFlat` and `flatToStructured`, preserved `'0'` and `,;|` separators in SPR, partial explanation update semantics, rejection of subject mismatch and non-Math SPR, question-readiness checks on publication.
  - Work Package B: Easy Builder safety: unsaved change guard on module switch, single save payload, disabled workspace during save, save only changed/new cards, single passage editor instance, reused remove-card binding, per-user/module draft recovery (`sat_builder_draft_${userId}_${moduleId}`), and AbortController request token dropping stale responses.
  - Work Package C: Server pagination for tests/sections/modules, direct section queries (`allSections`), remote searchable authoring selectors, 147 stored vs 98 candidate questions / 144 min, fresh duration calculation.
  - Work Package D: `deletion_batch_id` on tests, sections, modules, questions for scoped cascaded soft delete and scoped restore (legacy null batch restores parent only without guessing timestamps).
  - Idempotent bounded backfill command: `php artisan tests:backfill-families-and-versions {--dry-run} {--limit=100}`.
- **Verification**:
  - Full PHP suite before the final restoration fix: 704 passed (3,254 assertions).
  - Final affected PHP suites after the restoration fix: 43 passed (199 assertions), covering publishing, deletion/restoration, recycle bin, and audit remediation. Scoped PHPStan, Pint, and `git diff --check` passed; Standards and Spec rechecks found no blockers.
  - `PublishedVersionWorkflowTest`: 21 passed (96 assertions).
  - `TestBuilderAuditRemediationTest`: 5 passed (33 assertions).
  - `TestManagementServiceTest`: 12 passed (50 assertions).
  - `ScoreConversionWorkflowTest`: 6 passed (27 assertions).
  - `TeacherClassManagementTest`: 44 passed (233 assertions).
  - `ExamSessionTest`: 49 passed (218 assertions).
  - `RecycleBinTest`: 5 passed (20 assertions).
  - `DifficultyDistributionAdvisorTest`: 7 passed (14 assertions).
  - `PublicTrialTest`: 22 passed (166 assertions).
  - Unit test suite: 129 passed (412 assertions).
  - Node JS test suite: 37 passed.
  - Vite build: 71 modules built in 7.4s with zero errors.
  - Scoped PHPStan: 0 errors across all 15 touched files (resolved 22 reported findings).
  - Scoped Pint & `git diff --check`: clean (0 trailing whitespace).
  - Ponytail review: Removed 4 write-only `__td*Meta` globals from `dashboard-data.js` (-24 lines) and deleted nonexistent `#builderQuestionsNavigator` setup/teardown (-9 lines).
- **Next**: Await push/deployment instructions; application migration and backfill remain pending.

### 12. test-cleanup-and-coverage-improvement [ready-for-review]
- **Touched scope**: PHPUnit/Node tests, test fixtures, PHPStan, coverage commands/reports, CI, dependency lockfiles, `AGENTS.md`, and `docs/testing.md`.
- **Local-only**: Included in the local test-cleanup commit on `main`; not pushed or deployed. Sibling worktree and SQL backup preserved.
- **Env / DB Sync**: Run `composer install` and `npm ci` after pulling. No application migration required; coverage requires PCOV or Xdebug.
- **State**: Removed unused Pest scaffolding, simplified concurrency fixtures, restored failure-safe JS cleanup, retained select keyboard contracts, expanded behavior coverage, enabled PHPStan level 6 for tests/factories, and added enforced coverage gates with CI artifacts. Four transitive Symfony packages upgraded to `v7.4.23`; Composer audit reports zero advisories.
- **Verified**: Full randomized PHP suite: 764 passed / 3,555 assertions, 80.1% coverage, seed `1794080312`, 212.81s, testing database only, temporary 1 GB memory limit. JavaScript: 37 passed on Node 22, 13.04% line coverage; all seven files also pass independently. PHPStan: zero errors; Composer validate, Composer audit, Vite (71 modules), and diff checks passed. Pint passed on all 10 new PHP test files; unrelated legacy style drift remains unformatted.
- **Acceptance limits**: Runtime and reviewed changes passed. A complete suite-wide audit ledger and equivalent before/after full-suite benchmark remain unverified; browser automation stays deferred. NPM audit passes the configured high-severity gate, with four moderate development-dependency warnings.
- **Next**: Await push instructions; preserve the acceptance limits when reporting overall plan completion.

### 13. merge-recovery-and-browser-hardening [ready-for-review]
- **Touched scope**: `AttemptEngine`, `SubmissionController`, `AssignmentController`, `AssignmentReportService`, `UserTest`, `AnswerChoice`, `TestStructureService`, `BackfillMergeAliases`, `AttemptController`, `DigitalSatMockSeeder`, `UserTestSeeder`, `script-loader.js`, `journeys.spec.js`, `playwright.config.js`, `package.json`, `.github/workflows/ci.yml`, `UserSeeder.php`, `AuditResolutionsTest.php`, `SectionOnlyAssignmentTest.php`, `StudentHomeGuideTest.php`, `StudentHomeDiscoveryHubTest.php`, `ScoringFormBuilder.php`, `TestStructureServiceTest.php`.
- **Uncommitted / Local-only**: Reviewed changes included in the current commit on `main`; push pending. Sibling worktree and local database backup are preserved.
- **State**:
  - Concurrent scoring protection: `scoreAndAdvance()` uses `lockForUpdate()` on `UserTestModuleSubmission` and `UserTestMergeAlias`, establishing current reads under owner lock. Revalidates locked attempt status (`status === 'in_progress'` required for routing, `completed` returns durable receipt) and handles concurrent deletion/merge gracefully without `ModelNotFoundException`.
  - Pure provenance absorption: Removed chronological inference (`whereNotExists`) from `UserTest::scopeExcludingAbsorbedSections()`. Section attempts are only hidden when an explicit merge alias exists (`whereDoesntHave('mergeAliasAsSource')`). Legacy fixtures in `StudentHomeGuideTest` and `StudentHomeDiscoveryHubTest` updated with explicit `UserTestMergeAlias` provenance.
  - Merge entry point unification: Deleted test-only `autoMergeIfEligible()` duplicate path (-48 lines) from `AttemptEngine`; auto-merging is exercised strictly through the production `scoreAndAdvance()` entry point.
  - Strict backfill evidence verification: `BackfillMergeAliases` compares complete copied evidence: matches answer `created_at` timestamps against the source, verifies normalized submission receipts, and allows only destination-specific `redirect_url` and `results_url` diffs.
  - Complete browser journey coverage: `tests/Browser/journeys.spec.js` covers authentic deleted-source recovery (resolves seeded alias with 200 and completed payload), practice test start, control claim, pause (409 `practice_paused` rejection), resume, module submission, async submit status polling (background queue worker), guest exam session account linking with student ownership and negative 403 access checks, teacher classroom management (creation, update, join code rotation, announcement creation with persisted DOM assertion, document link creation with persisted DOM assertion), eligible assignment launch, module completion, retry launch, and resulting Attempt assertion, authoring test builder with delayed-response out-of-order search rejection, content bulk import, release publication and immutable version restrictions (409/422), admin teacher applications approval ledger mutation on seeded applicant with state transition verification (row leaving pending ledger), score and progress analytics PDF exports with exact `%PDF` byte headers, unconditional mistake reflection mutation (`PATCH` with `conceptual_gap`) verified on reload, and delivery/recovery error feedback (forgot password success alert and retry validation feedback).
  - CI artifact preservation: Added `Upload Playwright artifacts` step with `if: always()` in `.github/workflows/ci.yml` uploading `playwright-report/` and `test-results/`. Removed trailing blank line.
  - Ponytail line reductions: Deleted unused `autoMergeIfEligible()` (-48 lines), combined receipt update loops using single `whereIn()` query (-6 lines), deleted redundant numeric-string key lookup (-3 lines), consolidated browser database bootstrap in `playwright.config.js` (-45 lines from `global-setup.js`), and replaced duplicate comparators with native `Collection::sortBy` (-15 lines).
- **Env / DB Sync**:
  - Run migration `2026_11_09_000001_create_user_test_merge_aliases_table.php` (already executed on local `digital_sat` and `sat_app_testing`).
  - Dependencies: Run `npm ci` and `npx playwright install chromium` for browser tests.
  - Database bootstrap: Handled automatically by `playwright.config.js` webserver (`migrate --force && db:seed --force`).
  - Logging prerequisite: Ensure `storage/logs/` exists and is writable for `queue.log`.
  - Deployment instructions: Run `php artisan attempts:backfill-merge-aliases {--dry-run} {--cursor=0} {--limit=100}`.
- **Verification**:
  - Full PHP coverage suite: 791 passed / 3,656 assertions, **80.0% line coverage** meeting the CI requirement (`php artisan test --coverage --min=80`).
  - Probe tests (`AgyReviewSecondProbeTest`): 3 passed (6 assertions) confirming concurrent lock protection, receipt backfill rejection, and independent section visibility.
  - Legacy absorption fixtures: `StudentHomeGuideTest` (7 passed / 36 assertions) and `StudentHomeDiscoveryHubTest` verified with explicit alias provenance.
  - PHP Feature tests (`AuditResolutionsTest` & `SectionOnlyAssignmentTest`): 32 passed (124 assertions).
  - Browser (Playwright): 9 passed / 9 tests on `sat_app_testing` covering the full end-to-end journey matrix.
  - JavaScript: 40 tests passed across all suites on Node (`npm run test:coverage`).
  - PHPStan: 0 errors across touched files and whole project (level 6).
  - Scoped Pint: 0 formatting issues on clean touches (`vendor/bin/pint --test`).
  - Vite: 113 modules built cleanly in 5.66s.
- **Final review follow-up**: Correct-choice input is normalized before persistence; separator-only SPR input is rejected; readiness uses preserved or updated metadata; legacy polling without `module_id` reads the latest durable receipt; and historical backfill rejects missing snapshots or answer evidence. The browser seeder clears attempts only for its own seeded assignment, and the longer guest/PDF journey has a 60-second budget. Removed duplicate receipt/alias reads under the same owner lock and unreachable dashboard dependency retry UI (-43 lines).
- **Follow-up verification**: Full PHP suite passed 794 tests at 80.3% line coverage. `AuditResolutionsTest`: 29 passed / 112 assertions; `SubmitStatusResilienceTest`: 13 passed / 45 assertions. Playwright passed 9/9 twice on the reused `sat_app_testing` database; JavaScript coverage: 40/40; Vite and scoped PHPStan passed. Pint passes on clean touches; the existing import/FQCN style drift in `SubmitStatusResilienceTest.php` also predates this commit. `git diff --check` is clean.
- **Next**: Await push instructions.

### 14. auth-duplicate-alert-fix [ready-for-review]
- **Touched scope**: `app/Http/Controllers/Auth/LoginController.php`, `resources/js/auth.js`, `resources/css/auth.css`, `resources/css/student/profile.css`, `resources/views/components/layouts/auth.blade.php`, `resources/views/components/auth/alerts.blade.php`, `resources/views/auth/{signin,signup,forgot,reset-password}.blade.php`, `tests/JavaScript/auth.test.js`, and `tests/Feature/AuthRoleTest.php`.
- **Local-only**: Committed locally on `main` (`4a20994`); no push or deployment.
- **State**: `AuthForm` suppresses `#errorMessage` when all client or server validation errors render in visible inline field feedback (via shared `getFeedbackElement` / `markFieldError` return value), while falling back to `#errorMessage` for hidden inputs or unmapped/non-validation errors. `<x-auth.alerts>` excludes `inline-fields` from server-rendered validation errors so non-JS redirects do not duplicate inline field messages. `LoginController` restricts sign-in to non-guest accounts and distinguishes existing non-guest accounts (including unverified accounts) with `password` error `'Incorrect password. Please try again.'` (keeping typed password on AJAX error and focusing password) vs unknown/guest/soft-deleted emails with `email` error `'No account matches this email address.'`. `auth.css` also styles `[aria-invalid="true"]` inputs. Signup widens `.auth-container--wide` (`44rem`) with a 2-column `.auth-form-grid` at `>= 640px`, compacts `.role-option-card`, collapses role cards to 1 column at `<= 420px`, and adds `min-width: 0` across auth layout containers to prevent horizontal overflow and unnecessary desktop vertical scrolling. Both `auth.css` (`.password-field .form-control`) and `profile.css` (`.ps-password input`) hide browser-native `::-ms-reveal` / `::-ms-clear` controls so only the app's password toggle icon renders.
- **Verification**: Node JS tests 45/45 passed; `AuthRoleTest` 16/16 passed (102 assertions, `sat_app_testing`); Vite built 71 modules; PHPStan (`LoginController.php`, `AuthRoleTest.php`, 1G) 0 errors; Pint passed on `AuthRoleTest.php` (`LoginController.php` retains pre-existing untouched style drift); `git diff --check` passed.
- **Next**: Await push instructions.

### 15. test-library-admin-ui [ready-for-review]
- **Touched scope**: `database/migrations/2026_11_18_000001_add_library_curation_to_test_families_and_tests.php`, `database/migrations/2026_11_19_000001_add_featured_order_to_test_families_and_tests.php`, `app/Models/TestFamily.php`, `app/Models/Test.php`, `app/Services/TestManagementService.php`, `app/Support/NavRail.php`, `app/Console/Commands/BackfillTestFamiliesAndVersions.php`, `app/Http/Controllers/Admin/TestController.php`, `app/Http/Controllers/Student/PracticeController.php`, `app/Http/Controllers/Engine/AttemptController.php`, `app/Http/Controllers/Engine/SessionController.php`, `routes/web.php`, `resources/views/student/practice/index.blade.php`, `resources/views/student/practice/partials/test-card.blade.php`, `resources/css/product-ui.css`, `resources/css/student/practice.css`, `resources/js/student/practice-library.js`, `vite.config.js`, `tests/Feature/TestLibraryAdminTest.php`, `tests/JavaScript/practice-library.test.mjs`, and `tests/Browser/test-library-admin.spec.js`.
- **Local-only**: Committed locally on `main` (`f18b179`); no push or deployment.
- **Env / DB Sync**: Additive migrations `2026_11_18_000001_add_library_curation_to_test_families_and_tests` and `2026_11_19_000001_add_featured_order_to_test_families_and_tests` executed on local `digital_sat` and `sat_app_testing`. Run `php artisan migrate && php artisan migrate --env=testing` and `npm run build` on other machines.
- **State**: Added `Test Library` to `NavRail::admin()` between `Teacher applications` and `Test Builder`, and redesigned `/student/practice` with a collapsible group, spotlight curation, Quick Sort, and combinable Quick Filter architecture. Featured tests always render in the top `#libraryFeaturedSection` (`Featured tests`) ordered by independent `featured_order` (falling back to `library_order`) AND remain inside their group accordion section below (`4B` dual placement with synced cards via the shared `test-card` partial and `.product-ui .tests-grid` `auto-fill` width parity). Named string `library_category` groups (`#libraryGroupsContainer`) derive order from earliest `library_order`, show completion/in-progress progress pills, expand the first visible + any active `in_progress` group by default with `sat_library_accordions_${userId}` `localStorage` persistence and an `Expand all / Collapse all` toggle (`#libraryExpandAllBtn`), and place ungrouped tests last (`Other practice tests` / `More practice tests` / `Available tests`). Outside Manage mode, `#libraryFilterWrap` exposes combinable Group pills (`#libraryFilterBar`) and canonical **Test format** pills (`#libraryFormatFilterBar`: dynamically populated for `2+` formats even without custom groups, auto-expanding matching groups, with `#libraryResetFiltersBtn` on empty combinations). Admins get Manage Library mode (`#libraryManageToolbar`) with Quick Sort (`#openSortMenuBtn`: `Name A→Z/Z→A` natural numeric sort, `Date uploaded` newest/oldest via `Test::libraryUploadedAt()`, `Test format`, `Visibility` public-first, scoped to `All groups`, `Featured tests`, or one group via `#librarySortScopeSelect`, persisted via `POST /admin/test-library/reorder` with `#librarySortUndoBar` one-click undo and Manage-only `Added ...` upload dates on cards), multi-select bulk actions (`POST /admin/test-library/bulk` via `#libraryBulkBar`: move to group, create group, feature/unfeature, show/hide), drag-and-drop across groups & into Featured (`POST /admin/test-library/reorder` with `scope=library|featured`), a `#libraryGroupsModal` (create live empty dropzone group, reorder, rename, or ungroup preserving tests), and Quick-Edit (`PATCH /admin/test-library/{test}`) with structural `test_type` locks. Student visibility preserves started `in_progress` attempts (`can_start_fresh: false`) when hidden, while teachers see read-only `Hidden` pills on private/shared tests.
- **Verification**: PHP checks (after final PHP edit): `TestLibraryAdminTest` (`10/10`), `StudentPracticeVisibilityTest` (`3/3`), `ResumeConfirmationTest` (`3/3`), and `PublishedVersionWorkflowTest` (`21/21`) passed (`37 passed / 232 assertions` on `sat_app_testing`); Unit suite passed (`154 passed / 563 assertions`); PHPStan (`--memory-limit=1G`) `0` errors across touched PHP files; scoped Pint passed cleanly. Frontend & browser checks (after final JS/CSS edits): Vite built `72` modules; JS coverage suite passed `53/53` (`14.33%` lines, `58.93%` branches, `28.25%` functions); Playwright `tests/Browser/test-library-admin.spec.js` passed (`1 passed` across Quick Sort + Undo, Manage Groups, bulk move, `4B` dual placement, `<=2px` Featured/group card width parity at `1280px`, combinable Group + Test format filter pills & empty-state Reset filters, student accordion toggle, hidden isolation, and `390px` mobile overflow with open Sort menu); `git diff --check` clean.
- **Next**: Await push instructions.

### 16. exam-session-deletion [ready-for-review]
- **Touched scope**: `routes/web.php`, `app/Services/ExamSessionService.php`, `app/Console/Commands/PurgePublicTrials.php`, `app/Http/Controllers/Teacher/ExamSessionController.php`, `app/Http/Middleware/EnsureEmailIsVerified.php`, `resources/views/teacher/exam-sessions/show.blade.php`, `resources/css/teacher/exam-sessions.css`, and `tests/Feature/ExamSessionTest.php`.
- **Local-only**: Included in the current local commit on `main`; no push or deployment.
- **Env / DB Sync**: None (no migrations or application data changes; all feature tests ran on `sat_app_testing`).
- **State**: Added `DELETE /teacher/exam-sessions/{examSession}` (`teacher.exam-sessions.destroy`), authorized via `ExamSessionPolicy::manage` (hosting teacher + admins) in any session status (`active`, `paused`, `closed`). `ExamSessionService::deleteSession()` validates `attempt_policy` (`delete_all` | `keep_completed`), locks `ExamSession` -> sorted `User` -> sorted `UserTest` rows, shares `withAttemptSubmitLocks()` (batched `module_submit_lock_*` / `submitMarkerKey` checks + cache cleanup) with `deleteAttempt()`, deletes targeted attempts (cascading answers, submissions, reviews, destination merge aliases), permanently `forceDelete()`s the `ExamSession` row (detaching kept `completed` attempts via `nullOnDelete`), and hard-deletes orphaned `is_guest = true` accounts using locking current reads (`sharedLock()`) and shared `userForeignKeyReferences()` / `hasProtectedGuestReference()` / `purgeGuestArtifactsAndDelete()` helpers (also reused by `PurgePublicTrials`). Relaxed `EnsureEmailIsVerified` guest fallback (`where('is_public_trial', false)`) so unlinked guests with kept completed attempts still route cleanly to their report. On `teacher/exam-sessions/show.blade.php`, added a right-column `Danger zone` card and accessible `#deleteSessionModal` (`aria-describedby="deleteSessionSummary"`, `Tab`/`Shift+Tab` focus trap, `.product-ui .ui-card.exam-danger-card` specificity, `14px` `.exam-delete-option__desc`, `@media (hover: hover)`, and reduced-motion rules) with live `syncDeleteModal()` updates during the 4s poll (preserving radio selection unless transitioning `0 -> >=1` completed).
- **Verification**: Feature filter (`ExamSessionTest` `54`, `PublicTrialTest` `22`, `ConsoleCommandsTest` `13`, `GuestTrialRetentionTest` `4`) passed `93/93` (`529` assertions on `sat_app_testing`); Unit testsuite passed `154/154` (`563` assertions); PHPStan (`--memory-limit=1G`) reported `0` errors across all `5` touched PHP files; Pint passed on `ExamSessionService.php` and `EnsureEmailIsVerified.php` (`PurgePublicTrials.php`, `ExamSessionController.php`, and `ExamSessionTest.php` retain pre-existing untouched style drift while edited lines follow PSR-12); Vite built `72` modules cleanly; `git diff --check` passed.
- **Next**: Await push instructions.

## Off-Limits State
- Pre-existing edits to engine JS/layout, shared CSS/loading screen, and practice index are preserved; branding only adjusts the shared wordmark CSS and engine exit label.
- Sibling worktree on `codex/score-timer-production-fix` (at `417a439`) remains untouched.
- Local `digital_sat` has received the additive control migration (`2026_10_28_000001_add_attempt_control_state_to_user_tests`); no application-data conversion or cleanup was run.
- `storage/backup_digital_sat_20261027.sql` is a local database backup; leave untracked and do not delete.
- Earlier local commits, including `29d2f9e`, have not been pushed or deployed in this session.
