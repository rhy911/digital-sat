# Blog HTML authoring and media

Blog authoring uses Tiptap OSS 3.35.1 with vanilla JavaScript, bundled by Vite.
Approved teachers manage their own articles; admins can manage any article.
Forum and the Test Engine retain their existing editors and renderers.

## Authoring

- New articles start as drafts. Choose **Save draft** or **Publish** explicitly.
- Published articles use **Save changes**; **Move to draft** removes reader access.
- Preview renders unsaved content without creating or updating the article.
- The toolbar supports headings, bold/italic/underline, lists, links, quotes, tables, images,
  inline/block LaTeX formulas, and YouTube videos. It does not expose raw HTML.
- Formatting applies to the current selection or subsequent typing. Ctrl/Cmd+B,
  I and U toggle emphasis; Ctrl/Cmd+K inserts or edits a link. Tab/Shift+Tab
  nest and lift list items. Closing an editing dialog returns to the document.
- Bold, italic and underline buttons show their on/off state immediately, even
  at an empty cursor before typing. Moving the cursor updates the active style.
- Align left, Align center and Align right apply to the current paragraph or heading, or
  all text blocks in a selection, including text inside quotes. The shortcuts are
  Ctrl/Cmd+Shift+L, Ctrl/Cmd+Shift+E and Ctrl/Cmd+Shift+R. Alignment survives Preview,
  saving and editing; Undo changes alignment without removing the typed text.
- Quotes use an indented block with a thin leading rule and a muted background
  in the editor, Preview and saved articles. Enter exits the quote, moving text
  after the cursor into a normal paragraph; Shift+Enter continues within it.
- Select an image to edit its description/caption; select a formula or video to
  edit it. Images also support clipboard paste and drag/drop.
- Image uploads accept JPEG, PNG, and WebP, up to 5 MiB each. Failed uploads must
  be retried or removed before saving. Uploading does not save the article.
- Undo restores removed unfinished uploads with Retry controls and blocks saving
  until they finish or are removed again. Redo removes them again.
- Covers are optional. Cards show a centered 16:9 crop; the article shows the
  original aspect ratio. Content images can be enlarged with keyboard access.
- Choose or drop a cover in the cover area, then replace or remove it there.
  Upload errors and retry controls appear beside the cover; its description
  appears after upload. Removing a cover also clears its description.
- Pasting Word/Google Docs content preserves supported structure and removes
  styling. Linked images must be uploaded separately. DOCX import and conversion
  of Word equations are outside this feature.
- YouTube links become video-ID placeholders. The player loads on click from
  youtube-nocookie.com with autoplay disabled; a YouTube link remains available.
- Save is manual. Errors retain the editor contents, and leaving with unsaved
  changes asks for confirmation. Upload sessions expire after 24 hours.
- After a session expires, sign in as the same author in another tab and retry.
  Editor requests use the current CSRF cookie without reloading the draft.

## Storage and compatibility

New saves persist sanitized HTML in `blog_posts.body`, with `body_format=html`
and plain text for search/excerpts/reading time. Existing records default to
`markdown`; viewing or opening the editor never rewrites their bodies. An old
article converts to HTML only after a successful save.

`QuestionContentRenderer` rebuilds Blog HTML with a separate allowlist. KaTeX
markup is not persisted: formula nodes retain escaped LaTeX, rendered with
`trust: false`. The installed KaTeX version is preserved.

Image files live on the private local disk under `blog-media/`. The `blog_media`
table records the owning article/uploader, upload batch, dimensions and expiry.
An image belongs to one article and may be both cover and content.

All endpoints require authentication and email verification:

| Endpoint | Contract |
| --- | --- |
| `POST /blog/media` | Multipart `image`, `upload_token`; returns `id` (ULID), `url`, `width`, `height` with status 201 |
| `GET /blog/media/{ulid}` | Authorizes the owning article, or uploader/admin for an unexpired pending image; private/no-store response |
| `POST /blog/preview` | `body`, `upload_token`, optional `thumbnail_media_id` (ULID); returns sanitized `html` and `thumbnail_url` |

Article saves send `body_format=html`, `upload_token`, and optional cover ULID
and description alongside existing fields. JSON saves return a `redirect` URL;
validation failures return field errors without navigation.

Tokens bind the editor user, article/create context and upload batch. Save locks
the article/media, attaches valid uploads, and detaches images no longer used by
either body or cover. Physical deletion runs after commit; failed cleanup keeps
a row for retry. Article/user deletion cannot leave readable orphan images.
Upload, preview, article creation and article management have separate rate-limit
budgets, so uploading images does not exhaust the article-save budget.

`php artisan blog-media:prune --dry-run` counts eligible images without deleting.
`php artisan blog-media:prune` removes expired pending uploads, detached images
and cascade orphans in batches. It prints deleted/failed counts and exits with
an error if cleanup fails. The existing scheduler runs it hourly.

## Rollout and verification

1. Install dependencies from the lockfiles with `composer install` and `npm ci`.
2. Verify the intended application connection and run `php artisan migrate`.
   The additive migration is `2026_12_05_000001_add_blog_html_and_media`; it does
   not rewrite article content. Do not replace the applied Community migration.
   Legacy MyISAM Blog tables are converted to InnoDB and the author foreign key
   is restored when absent. The migration can resume after partially applied
   MySQL DDL without dropping tables or clearing article data.
3. Run `npm run build`. Ensure private local storage is writable and the existing
   Laravel scheduler cron is active.
4. Set PHP `upload_max_filesize=8M` and `post_max_size=16M` for the web runtime.
   `public/.user.ini` supplies these settings on compatible PHP-FPM/cPanel hosts;
   check the hosting PHP configuration if per-directory settings are disabled.
5. Smoke-test upload → draft preview → publish → student image access → move to
   draft → denied student image access. Check `blog-media:prune --dry-run` and
   application logs for storage/cleanup failures.

Affected PHP suites include BlogFeatureTest, BlogMediaFeatureTest,
BlogHtmlRendererTest, ForumFeatureTest, StudentHomeDiscoveryHubTest and
TeacherHomeNavigationTest. PHPUnit supplies the `sat_app_testing` overrides;
Playwright config also explicitly selects that testing database. Run JavaScript
coverage, Vite, scoped PHPStan/Pint, the Blog/media/rail browser suites and the
full PHP coverage gate before handoff.
