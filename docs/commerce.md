# Practice commerce

Commerce is an opt-in extension of the existing practice engine. It does not change scoring, timers, historical answer snapshots, assignments or teacher-led exams. `CommerceService` owns orders, the token ledger, access grants, practice passes and monthly deliveries; the existing practice-creation transaction consumes a pass only when it creates an attempt successfully.

## Initial products

One token is 1,000 VND. Defaults are 49 tokens for lifetime test access, 20 for the first full attempt and 10 for another full attempt. After a paid pass has been used for that same offer, lifetime access receives a 30% discount, rounded up to the next whole token (35 initially). Discounts do not accumulate and prior payments are not deducted. Deleting an attempt does not erase paid-use history.

Lifetime owners can retake and practice individual sections. A practice pass covers one full test only; continuing, viewing a report and merging existing section results do not consume another pass. An unused pass stays on the account; it is not automatically refunded or credited when the customer buys lifetime access. The upgrade UI discloses this and directs refund requests to the center.

The three-month plan starts at 249 tokens and delivers two tests immediately plus two at monthly anniversaries 1 and 2. The six-month plan starts at 449 tokens and delivers two immediately plus five subsequent two-test releases. Received tests remain owned permanently. Customers may have one active plan at a time, with no automatic renewal. Test offers and plan prices are editable; existing orders retain their quoted price and delivery count.

Token top-ups suggest 20k, 50k, 100k, 200k and 500k VND, accept multiples of 10k from 20k to 10m, and do not expire. Direct product purchases use the exact product price and do not need to satisfy top-up increments. Accounts do not transfer or withdraw tokens.

## Safe rollout

1. Install the locked dependencies with `composer install` and `npm ci`, run the additive `php artisan migrate`, and build with `npm run build`. Do not use destructive schema commands. PHPUnit uses only `sat_app_testing` through `phpunit.xml`.
2. Keep `COMMERCE_ENABLED=false` and `COMMERCE_PAYMENTS_ENABLED=false` initially. Legacy public access is unchanged in this state. An administrator can open `/admin/commerce` to prepare offers and releases. Nothing is automatically reclassified as paid.
3. Review the content, answers, explanations and publication readiness for each offer. Set prices, listing state and the Free practice tag. Free offerings are selected dynamically; there is no fixed free-test count. When commerce is enabled, the public trial selector uses these tags rather than configured trial ULIDs. The static interface demo remains available.
4. Prepare the current monthly release and an ordered replacement pool using reviewed, paid full tests. Make the release ready before listing plans. The center selects each month's two tests; future deliveries use the release for their due month, not the signup month's list.
5. Set `COMMERCE_ENABLED=true` after curation. Keep real payments disabled while checking the catalog, free tags, authorization, wallet and schedules. Clear/rebuild Laravel's configuration cache when changing environment settings.
6. Create and verify the center's payOS organization/individual and link its dedicated bank account. Store `PAYOS_CLIENT_ID`, `PAYOS_API_KEY` and `PAYOS_CHECKSUM_KEY` only in the hosting environment (and optionally set `COMMERCE_SUPPORT_ZALO`, `COMMERCE_SUPPORT_FACEBOOK`, `COMMERCE_SUPPORT_PHONE`, `COMMERCE_SUPPORT_EMAIL`, and `COMMERCE_REFERRAL_TOKENS` for direct support links and opt-in manual referral info). Configure the public HTTPS webhook as `/api/payments/payos/webhook`. Do not put secrets in Git, screenshots or support logs. See the [official setup documentation](https://payos.vn/docs/).
7. Enable `COMMERCE_PAYMENTS_ENABLED=true` only after validating the merchant account and webhook. Test a small real payment, duplicate delivery, pending-order recovery and a manual refund before general marketing. Provider fees and bank support must be checked in the merchant account; they are not assumed by the application.
8. Keep the existing cPanel scheduler cron running. `commerce:process` processes bounded batches every minute, delivers due releases and reconciles pending payments. Use `php artisan commerce:process --dry-run` to inspect without changing data or contacting payOS.

For full local coverage, raise memory for both the Artisan reporter and its PHPUnit child: `php -d memory_limit=512M artisan test --coverage --min=80 -d memory_limit=512M --coverage-clover=coverage/php/clover.xml --coverage-html=coverage/php/html`. Increasing only the child limit can finish all tests and write reports while the parent fails to render its console summary.

## Payments and support

All purchases require a verified non-guest account. One order has one product and a server-calculated price; checkout request keys prevent duplicate purchases. Token balance changes and their ledger entry commit together under a user lock. Provider notifications are verified with the official payOS PHP SDK. The customer's return URL never marks an order paid.

Pending orders are queried through payOS by the scheduled processor; customers can also explicitly check their order status. Duplicate callbacks are harmless. Wrong amounts, reused references, late payments for failed checkouts and fulfillment conflicts require review. Keep the order number when contacting support; customers should not pay again while review is pending.

The administrator can retry a reviewed order through verified reconciliation, record a manual bank refund, or make a separately audited token correction. Recording a refund does not send bank funds. Actual bank refunds and refund eligibility are handled by the center. Do not refund twice across bank and token corrections. Ledger entries retain the administrator and reason.

## Releases and retained access

Delivery dates use `Asia/Ho_Chi_Minh` and the original purchase day. A January 31 purchase is due February 28/29, then March 31; short months do not permanently move its anniversary. Missed cron runs catch up. Each enrollment-period pair is delivered at most once.

If a test is already owned, the release's replacement list is used in order. A release with insufficient eligible, unowned tests grants nothing and remains owed. It appears in the admin attention list and logs one warning when its error state first changes. Add replacement stock or publish the missing month, then rerun the processor. Pause plan sales when stock or editorial capacity is insufficient. Ending the plan does not erase undelivered obligations.

Commercial offers are stable across corrections of the same test family. Existing attempts keep their own snapshots. Managed content cannot be archived/deleted or unpublished out from under customers; stop new sales by unlisting its offer. The recycle-bin cleanup retains managed families. Legacy tests can be adopted without a global versioning backfill.

Catalog discovery is separate from Content Suite visibility. Listing an offer or buying practice access does not grant export, clone, question-bank or reuse rights. Existing author, administrator and explicit sharing permissions still apply. Paid content is protected even when its old public flags remain set.

Active commercial legacy tests retain their sections, modules, questions, timing and test type before the first attempt. Existing edit/import/delete boundaries share the same immutability check, including individual and batch question edits. Editing another question with a shared passage copies that passage before changing it. To revise a legacy offer, republish its unchanged source first; the new snapshot serves buyers and the family draft can then be edited and republished normally.

Removing the Free practice tag only changes future starts. Existing in-progress attempts and historical results remain available under their original ownership and retention rules. Guest sessions still have their existing retention/IP limits; signing up preserves results through the established account-linking flow.

## Interface direction

Store, purchase review, wallet, order and administration are Operate surfaces extending `DESIGN.md`: existing `.product-ui`, Jakarta Sans, navy/canvas surfaces, semantic colors and existing Blade buttons. Signed-out `/store` wraps `.product-ui` inside the public landing layout so it shares the public header/footer without exposing Store links on `/` or `/try`, while signed-in pages rely on the sidebar rail (`Store` / `Wallet and purchases` / `Commerce`) without a duplicate top link bar. Token prices lead, with their VND equivalent secondary. The store presents monthly plans before individual tests (highlighting best value and current monthly release titles when published), with both lifetime (primary) and single-attempt (secondary) choices visible alongside test specs and a shared comparison strip. Signed-in Test Library cards surface commerce access states (`Free`, `Owned`, `1 pass ready`, `Store`), and Score Report / low-count Progress views link quietly to `/store` when unowned paid tests exist. The dynamic free-trial selector uses the existing landing layout in `.public-site`. No engine CSS or question typography is reused or changed.

Choosing a product opens a read-only `/checkout` review; authentication retains that exact selection. The review uses the same price and eligibility calculation as purchase, shows any token shortfall (with a prefilled wallet top-up + return link when online payments are enabled) and the resulting balance, then requires an explicit confirmation. GET does not create an order or charge tokens. When direct payOS checkout succeeds in creating a payment link, `POST /checkout` redirects straight to `checkout_url` (falling back to `/orders/{ulid}` only if link creation fails). If a submitted quoted price changed, the purchase is rejected so the customer can review again. Successful individual purchases and plan-delivered tests link straight to the existing library flow for the current test via `test_id`. Top-up suggestions are clickable and preview both tokens and formatted VND before review.

Administration opens an Overview dashboard, with focused sections for orders, releases/deliveries, offers, plans/enrollments, tutor requests and the token ledger/corrections. Refresh is a normal page load or the explicit Refresh link, with a displayed update time. Live review/pending payment counts, due/blocked deliveries and uncontacted tutor requests ignore the reporting range. Expired plans retain their owed deliveries. An order's detail page owns its resolution form and returns administrators to commerce orders.

Business reporting defaults to the last 30 calendar days in the application timezone, with today, seven-day, month-to-date and custom presets. Custom ranges include the whole final day and are limited to 366 days. Comparisons use the immediately preceding equal-length period. Completed online payment value includes fulfilled paid payOS top-ups and direct purchases; completed product purchases exclude top-ups and include both methods. Token spending is separate and must never be added to online payment value. Successful reporting uses `fulfilled_at`, not order creation or reconciliation updates. These figures are checkout values, not bank-net receipts or profit. Active plans are a current snapshot; new tutor requests in the business summary count creation during the selected period, while the live attention count means requests still marked new.

The online payment trend groups by day, week or month as the range grows, includes zero-activity intervals, has a native data-table alternative, and links each interval to its completed orders. Summary links preserve the relevant range and filters. Orders support customer/reference search, creation/completion date basis, status, product kind and payment method; paginated results preserve these filters. Live queue links explicitly use all dates. Tutor requests and token entries support date/customer search, and delivery and enrollment monitors have state filters. No schema change or new chart dependency is required.

Release selection retains checkbox lists and explicit move buttons; replacement order is submitted in the displayed order. Wallet, orders and administration retain labeled forms and accessible tables; mobile preserves DOM reading order.

Signed-out visitors see lifetime, first-attempt and repeat-attempt prices. Failed form submissions retain the submitted form's values and show a shared error summary; JavaScript associates field errors with that form's controls, opens its disclosure and focuses the first invalid field. Repeated administrator forms have separate recovery scopes. Checkout conflicts return to the originating page without charging again.

Tutor requests are contact leads for the center, with new/contacted/closed states. They do not send messages to tutors, reserve times or charge tutoring fees.

## UI acceptance checklist

Use a curated local catalog and test accounts. Keep real payments disabled until the merchant setup is complete.

1. At desktop and phone widths, check that the landing header has no Store link. Open `/store`: plans come first; token prices lead; lifetime and single-attempt options are both visible.
2. Choose a product while signed out or using a temporary trial account. Sign in, or verify a new account's email, and return to that product's review. Opening the review must leave the wallet and order history unchanged.
3. With sufficient tokens, check the total and resulting balance. Confirm once, verify one debit and one order, then open the purchased test. With insufficient tokens, check the exact shortfall and disabled token payment.
4. In the wallet, try the fixed amounts and a custom amount. Reject amounts below 20,000 VND or outside 10,000 VND increments. A 100,000 VND selection previews 100 tokens; review precedes payment.
5. Open administration: verify the Overview metrics, previous-period comparison, payment trend/table and manual Refresh. Change dates; live attention counts must still include older issues. Click a summary, search/filter orders and move between pages; the filters must persist. Use the focused offer/release sections to check invalid-price recovery and saved replacement priority.
6. Open an order's detail page to handle review or refund records. Check wallet ownership, delivery dates and order status afterward; bank refund recording does not move money.
