# Live Session Board (minhdev — updated 2026-12-06 by Codex)

## Active Streams

### 1. blog-forum-redesign-and-polish [ready-for-review]
- **Touched scope**: Existing Blog/Forum controllers, models/policies/notification, renderer, seeder, navigation, Community Blade/CSS, Home feeds, pagination, design docs and PHP/browser tests.
- **Uncommitted / Local-only**: Community and the HTML/media extension are included together in the user-requested commit on `minhdev`; no push or deployment.
- **State**: Product UI across all roles; Blog authoring/drafts; Forum search/sort, moderation, accepted solutions, editing/deletion and page-aware notifications; sanitized Markdown and author fallbacks preserved.
- **Env / DB Sync**: Community migration `2026_11_27_000001_enhance_blog_and_forum_features` was already applied to local `digital_sat` and `sat_app_testing`.
- **State & verified**: Covered by the full-tree PHP and Chromium verification below. Engine files and Forum authoring behavior were not changed by the media extension.
- **Next**: Await merge/push/deployment instructions.

### 2. blog-html-editor-and-private-media [ready-for-review]
- **Touched scope**: Blog controller/model, new BlogMedia/controller, Blog-specific renderer entry points, additive migration, console/scheduler/routes, Tiptap package/lock changes, Blog editor/reader JS and views, shared SVG/button components, Community/Home thumbnail CSS, `public/.user.ini`, tests and `docs/blog-authoring.md`.
- **Uncommitted / Local-only**: All reviewed changes and fixes are included in the user-requested commit on `minhdev`; sibling worktree untouched, no push or deployment.
- **Env / DB Sync**: Run `npm ci`, `php artisan migrate`, and `npm run build` after pulling. Migration `2026_12_05_000001_add_blog_html_and_media` is applied to both local `digital_sat` and `sat_app_testing`.
- **Env / DB Sync**: Local Blog table was MyISAM; the resumable migration converted it to InnoDB and restored the author FK without clearing records. Article count/body checksum were unchanged. Regression fixture verifies partial-DDL recovery and content preservation.
- **Env / DB Sync**: PHP upload/post limits are now 8M/16M locally, with matching `public/.user.ini` for compatible cPanel/PHP-FPM hosts. Verify host settings, writable private storage and the existing scheduler cron at rollout.
- **State**: Tiptap OSS 3.35.1 persists sanitized HTML; old Markdown converts only on successful save. Supports tables, uploaded images/cover/captions, inline/block LaTeX using existing KaTeX, YouTube click-to-load, preview, draft-first manual saves and retained contents on errors.
- **State**: Editor formatting and contextual table actions use SVG icon buttons with native tooltips, accessible names and 44px targets. Underline and Ctrl/Cmd+K are available; selection survives toolbar actions, dialogs return focus to the editor, and active styles are visible despite important utilities. Blog-only list markers render in editor/preview/articles. History controls wrap together.
- **State**: Toolbar now refreshes on transactions, including stored-mark changes at an empty cursor; B/I/U show on/off immediately before typing. Dirty/body updates remain document-change-only. Blog quotes use an indented muted block with a thin leading rule; Enter splits at the cursor into a normal paragraph, Shift+Enter stays quoted, and Enter exits an empty quote.
- **State**: Added Align left/Align center/Align right for paragraphs/headings, including selected text blocks and quote text, with Ctrl/Cmd+Shift+L/E/R. A small core extension persists only canonical `data-blog-align="center|right"`; the Blog sanitizer accepts these values on text blocks and drops arbitrary styles/values. No new dependency. Alignment survives paste, Preview, save/edit and has separate Undo history.
- **State**: Fixed the extra document scrollbar: the absolutely positioned screen-reader-only Text style label escaped the content scroller and inflated root height from 882px to 943px. Positioning its toolbar relatively establishes the correct containing block; no global overflow hiding or shell/Engine change.
- **State**: Cover input is a keyboard-accessible picker/drop area with a 16:9 preview, replace/remove controls, local upload errors/retry and a description shown after upload. Removing a cover clears its description.
- **State & verified**: All 15 Blog/Forum/media/rail Chromium scenarios passed across the suite (14) and focused CSRF rerun (1, 12.9s). Includes alignment, quotes, upload Undo/Redo/retry, real logout/login token rotation, upload/Preview/save recovery and private media access. Root/body bounds pass at widths 1543/1280/768/390/320; desktop/mobile inspected. Vite passed (129 modules, 58.94s); diff checks passed.
- **State**: Review findings fixed: editor requests use the current XSRF cookie for upload/Preview/save after login in another tab; Undo restores removed unfinished uploads with Retry and blocks saving, and Redo removes them again. Community category/pin/hover/danger colors now use existing semantic roles.
- **State**: Private images follow article permissions. Signed per-form batches isolate uploads; transactional attachment updates defer file deletion until commit. Hourly `blog-media:prune` handles expired/detached/cascade-orphan files and retries failures; `--dry-run` is available.
- **State**: Upload/create/manage/preview rate limits are isolated. Async anchors and Undo/Redo retain correct images. Removed replaced Markdown-help/visibility CSS. An existing paired-passage test fixture now includes its required `passage_id`; importer/engine behavior is unchanged.
- **State & verified**: Latest full PHP + PCOV `--coverage --min=80`: 888/888, 4,922 assertions, 83.9% line coverage (293.15s), including the Unit suite. Artifacts regenerated: `coverage/php/clover.xml`, `coverage/php/html/`.
- **State & verified**: Latest JS coverage 68/68 (14.63% lines/statements, 31.57% functions, 57.25% branches); floors passed. Full configured PHPStan level 6 scope passed with `--memory-limit=512M`. Scoped Pint test passed for all 14 new PHP files; shared dirty PHP edits were styled manually.
- **State & verified**: Latest `npm audit` exits 1 with four existing moderate dev-tool advisories (zero high/critical). `composer audit --locked` exits 1 with seven existing advisories across four Laravel/Symfony packages. No dependency manifests or lockfiles were changed by alignment; the earlier compatible cross-spawn fix remains locked.
- **Local preview**: Assets rebuilt locally. Preserve any unsaved draft before reloading an older open tab. No application server restart, authenticated browser inspection or user-draft modification was performed in this follow-up; Chromium tests used an isolated testing server.
- **Next**: Await merge/push/deployment instructions; dependency-audit follow-up remains. See `docs/blog-authoring.md` for API/rollout details.

## Earlier Committed Work / Deployment Carry-Forward
- Earlier branding/auth/reporting, timing/scoring, Content Suite, library, PDF, practice-slot and rail changes are already in local Git history. Prior local commits remain unpushed/undeployed unless the user says otherwise; do not resume old next-actions automatically.
- Public trials: preserve the 49 reviewed/published local questions; configure `PUBLIC_TRIAL_*` content ULIDs per environment. Review prepare/publish and retention initialization/dry-runs in `docs/public-trial.md`; cleanup remains disabled until scheduler/proxy checks and explicit enablement.
- Timing: the additive control migration is applied locally. No local attempt-clock conversion or trial purge was performed. Follow `docs/test-timer-hardening-plan.md` for maintenance/backfill/finalization rollout; historical attempt snapshots remain immutable.
- Versioning: apply additive version migrations and review `tests:backfill-families-and-versions --dry-run` before bounded maintenance backfill. Merge aliases use migration `2026_11_09_000001_create_user_test_merge_aliases_table`; review `attempts:backfill-merge-aliases --dry-run` before writes.
- Library curation/order migrations (2026-11-18/19) and active practice-slot migration (2026-11-23) were applied locally/testing. Other machines need locked dependencies, additive migrations and a Vite build.
- PDF/queue: keep `storage/fonts/`, `storage/app/temp/` and `storage/logs/` writable; preserve hourly `pdf:prune-temp`, queue workers and existing scheduler jobs. Browser tests explicitly bootstrap only `sat_app_testing`.

## Off-Limits State
- Community and HTML/media changes are committed together at the user's explicit request; no push or production deployment.
- Leave sibling worktree `codex/score-timer-production-fix` (previously at `417a439`) untouched.
- Never track or delete `storage/backup_digital_sat_20261027.sql`; it was absent when checked during this commit preparation.
- Keep Test Engine JS/layout, shared question typography, scoring/timing and historical snapshots isolated from product UI work.
