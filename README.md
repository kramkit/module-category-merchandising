# KramKit Category Merchandising

> [Guided demo](https://kramkit.com/extensions/category-merchandising/#demo) · [Screenshots](https://kramkit.com/extensions/category-merchandising/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/category-merchandising/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=category-merchandising)

**Release 1.0.0.** The reviewed Composer profile uses Magento Open Source 2.4.8-p5, Inventory Sales API 1.2.5 and Adobe’s maintained JWT package `magento/magento-jwt-framework:2.0.3`. Verify your platform dependency lock with security checks enabled and apply the applicable Adobe security patches before use.

Arrange products, rank by recent sales, schedule campaigns and check imported orders from Magento Admin. Review changes against the guest listing for each affected store view. Publication uses Magento's existing category links and positions. The module adds no shopper-side scripts or per-request ranking service.

Earlier application checks on Magento Open Source 2.4.9 used PHP 8.4 and 8.5, MySQL 8.4, OpenSearch, Magento Inventory Management and the standard category index. See [Deployment and recovery](docs/Deployment.md) for those tested combinations and limits.

## Installation

Use the Magento filesystem owner and start in a staging installation that satisfies the [Composer manifest](composer.json). For Composer installation, require the package from the Magento root. For an archive installation, extract the module to `app/code/KramKit/CategoryMerchandising`. Install a single copy.

```sh
composer require kramkit/module-category-merchandising:1.0.0
```

Then complete the Magento setup and deployment.

```sh
bin/magento module:enable KramKit_CategoryMerchandising
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f --area adminhtml --theme Magento/backend en_US
bin/magento cache:clean
bin/magento setup:db:status
```

Back up the database before upgrading. Replace the module files, run the steps above and review indexer status. Upgrading from 0.2 adds a rule table and optional change-history columns. Existing drafts, positions and prior restoration checks remain available. Upgrading from 0.3 adds campaign and activity tables and an optional campaign ID on position changes. A campaign runs only after explicit approval and scheduling. Upgrading from 0.4 adds a bulk job table, a history reference and larger before and after position columns. Check the upgrade duration on a copy of a large history table first. Bulk writes require database support for JSON_TABLE. The tested database is MySQL 8.4. Allow enough PHP and web server request space for multipart forms. For 8 MiB CSV files use a POST limit of at least 10 MiB.

Upgrading from 0.5.0-alpha.1 adds the import audit table, a default-group cron task, and two Admin permissions. Include the Magento Inventory Indexer package. Review the two permissions on existing roles after the upgrade. Checks start when a bulk job finishes on this version. Older completed jobs have no retroactive audit.

Upgrading from 0.5.0-alpha.2 adds three role permissions, sales as a module dependency, and indexes on the job and history tables. Plan time for index creation. Keep existing tables and records. Refresh open previews and re-save reviewed drafts before publication because approvals now include assignment link identities. Open CSV jobs keep their approved bulk fingerprints. Review pending jobs before restarting cron.

## Permissions

Assign the minimum permissions under **Catalog → Inventory**. Sign out and back in after changing roles.

| Task | Required permissions |
| --- | --- |
| Browse categories, inspect products and compare store views | Preview Category Merchandising |
| Rank visual orders by net units and sales | Preview plus Rank by Store Sales |
| Plan and analyze aggregate experiments | Preview plus Analyze Merchandising Experiments |
| Monitor work across categories | All history permissions plus Monitor Bulk Orders across Categories |
| Read notes and previous versions, create drafts, save copies and rebase | Preview plus Edit and Review Category Drafts |
| Publish a direct preview or restore | Preview plus Publish and Restore Global Category Positions and Magento Categories |
| Approve and publish a saved version | Draft editing plus direct publication. Sales strategies also require Rank by Store Sales |
| Export, preview CSV and inspect bulk jobs | Preview plus Review and Export Bulk Category Orders |
| Queue, cancel, restore or retry a bulk change | Bulk review plus Queue and Recover Bulk Category Orders, Publish and Restore Global Category Positions and Magento Categories |
| Inspect import issues and all checks | Bulk review including Preview, plus View Import Audit History |
| Request a fresh read-only check | All history permissions plus Request Import Rechecks |
| View rules and preview membership | Preview plus Review and Manage Category Rules |
| Publish a rule, pause it or restore assignments | Both rule preview permissions plus Publish and Restore Global Category Positions and Magento Categories |
| Read the calendar and inspect saved orders and activity | Preview plus View Category Campaigns |
| Design and save a campaign | Calendar access plus Design Category Campaigns |
| Approve a draft and reserve the window | Calendar access plus Approve Category Campaigns |
| Schedule an approved campaign | Calendar access plus Schedule Category Campaigns, Publish and Restore Global Category Positions and Magento Categories |
| Cancel a pending campaign | Calendar access plus Cancel Pending Category Campaigns |
| Stop, release a conflict or retry listing checks | Calendar access plus Stop and Recover Category Campaigns, Publish and Restore Global Category Positions and Magento Categories |

Preview gives access to catalog details across active views. Drafts are shared with authorized editors in the same category and preview store. Assign these permissions only to staff who may see this information.

## First use

1. Open **Catalog → Category Merchandising**. Choose one active store view and a test category. Select **Load category** to inspect direct products, or open **Bulk order · CSV** to work with a larger list.
2. Try a single pin, then compare the proposed order with the guest results for every affected view. An unavailable product can keep a pin. Read the warnings before approving.
3. Save a draft to hand the review to a colleague. Confirm the exact change count and store scope before publishing. Publishing writes the shared category positions. Check the signed-out listing and try a restoration on the test installation.
4. For CSV jobs, check **Operations queue** and **Import audit history**. Keep Magento cron running. Verify a normal change, a refused stale approval and a rollback before opening access to a wider team.

## Rank by store sales

With **Rank by Store Sales**, open a visual category and choose **Net units sold · 30 days** or **Net sales · 30 days**. The card for each direct product shows retained units, net sales in the store's base currency and refunded units. The date range uses the last 30 complete days in the selected store's time zone. The displayed UTC start is inclusive and the end is exclusive. Only orders placed in that view during the window contribute. The order can include sales from any browsing path or channel that produced an eligible Magento order in the view.

The calculation reads current invoice and credit memo counters on the order items. Canceled orders are excluded. Invoiced units are capped at ordered units less canceled units. Refunded units reduce the retained count, with a floor of zero. Revenue starts with the base merchandise amount invoiced, subtracts the invoiced discount and adds the corresponding discount tax compensation. It subtracts the analogous net refunded amount. Shipping, tax totals and order-level adjustments are excluded. A late refund can change an earlier cohort. This is a merchandising signal. It cannot establish settled payments, accounting profit or sales attribution to this category.

Configurable sales belong to the parent. Fixed-price bundles use parent values. Component-priced bundles use component amounts and the minimum fraction of complete bundle quantities across their components. A base currency discrepancy blocks the preview. Missing sales count as zero. Values are ranked at four decimal places. **Available first** groups products before ranking within each group, and pins reserve absolute slots. Ties keep their native order. Without eligible sales the current order remains intact unless you use pins or availability grouping.

The preview and publication recalculate the same totals. A changed input requires a fresh review. A sales draft stores the strategy and proposed slots. Reopening it requires sales access and refreshes the figures. Raw sales totals are excluded from stored drafts, native change records and shared listing observations. Use a different strategy to schedule a campaign. Commercial ranking runs on explicit visual requests only.

## Review the operations queue

Choose a store view and expand **Operations queue**. **Open bulk jobs** shows current work, interrupted refreshes and actionable failures under the selected root. **Unresolved audit checks** shows the latest applicable attempt for the current published revision. A queued recheck of an issue stays visible. A later pass clears the issue from this queue. Older attempts remain in category history. The category link opens a separate tab with the view and category preselected. It never submits an action. The two lists have independent cursors and show up to 20 entries per page.

## Measure a merchandising experiment

Use **Measure a merchandising experiment** with one category, one store view and totals from your own analytics. The module accepts aggregate counts only. It collects no storefront events, assigns no shoppers and stores no uploaded audience. Use a stable external 50/50 split, consent-aware collection, a single exposure per eligible shopper, deduplicated outcomes and the same attribution and return windows. Exclude bots and remove withdrawn observations upstream. A global reordering in this module cannot itself present two different orders to simultaneous visitors.

- Enter the expected purchase rate and an absolute minimum detectable lift in percentage points before launch. The equal-group estimate uses 80% power and a two-sided 5% significance level. A baseline of 5% and lift of 2 percentage points require 2,213 exposed shoppers per group.
- Enter unique exposures, clickers, shoppers adding to cart, buyers and buyers with a return in each group. Set the maximum acceptable increase in returned buyers per exposed shopper. Only confirm the decision date and return follow-up after both windows close.
- The randomized analysis compares purchase and return rates using 95% Newcombe intervals from Wilson bounds. The split check flags imbalance at p below 0.01. Low sample size, unfinished follow-up and uncertain guardrails prevent a positive conclusion. A breached return threshold prompts review. An operator decides whether to restore an order.
- For a before-and-after report, select the historical comparison. It describes observed differences only. Export a CSV before changing the inputs. Editing the numbers invalidates the previous result.

## Change many positions with CSV

1. Open **Catalog → Category Merchandising**. Choose a store view and a category below its root. Expand **Bulk order · CSV** directly. There is no need to load the visual editor. Use this path for 1 to 50,000 direct assignments.
2. Choose **Export current order**. Keep the SKU column as text when opening the file in spreadsheet software. A slot counts from one in the direct assignment list, with ties resolved by product ID. It may differ from the stored position. Preserve leading zeroes, case, punctuation and spaces in SKUs.
3. Edit the complete order or keep only the rows to pin. For example, the following file places a travel bag first and a messenger bag third. The remaining products fill the gaps in their current relative order.

```csv
sku,slot
FIELD-00072,1
FIELD-00003,3
```

4. Upload the UTF-8 file or paste the text. Use the exact header, comma separators, decimal whole numbers and LF or CRLF line endings. Double embedded quotes inside a quoted field. A byte order mark is optional. The limit is 8 MiB and 50,000 data rows. Control characters in SKUs are unsupported. Export stops for formula-like SKU prefixes to protect spreadsheet users.
5. Choose **Preview CSV order**. The preview writes no positions. Review any line errors, correct them and repeat. Unknown SKUs, duplicate slots, duplicate SKUs and out-of-range slots block the entire proposal. The interface lists up to 100 errors. Editing the text, selecting a file or changing the category or store clears approval.
6. Compare old and new slots, raw positions and source lines. Pages show 50 rows. Search and filters apply to the entire proposal. **Moved products** tracks slot changes. **Position writes** includes renumbering after gaps or ties. A changed order receives consecutive positions. An unchanged order leaves the original numbers intact.
7. Enter a single-line reason, confirm the global scope and choose **Queue position changes**. The server rebuilds the complete proposal and verifies the reviewed revision. A concurrent edit requires a fresh preview. Bulk orders change positions for all views sharing the category. They preserve membership and do not evaluate the eligibility of products for a particular shopper.
8. Use **Refresh jobs** in the original store view. Check **Applied** or **Restored** and the indexing message. Verify the signed-out page after indexing. Filters, inherited products, stock, customer groups, third-party ranking and shopper-selected sorting can change the visible order.

### Job controls

- The default Magento cron group runs `kramkit_merch_bulk` every minute. It considers up to ten jobs per dispatch. Keep Magento cron active. The worker rechecks the actor, native assignments, link IDs, SKUs, positions, history and competing automation. Pause automatic category rules and resolve campaign reservations before submission.
- **Cancel job** withdraws a pending order or restoration. Once the worker acquires its database locks, an in-progress commit can finish before cancellation. Refresh the job list before deciding what to do next.
- **Blocked** or **Failed** requires inspecting the detail and any later edits. A failed position transaction rolls back the entire write. Once a change is committed, an indexing problem appears as **Needs attention**. Correct the indexer problem and use **Retry index refresh**. A retry never republishes positions.
- **Restore positions** queues the exact previous native values, including gaps and ties. The worker checks for changes again. A later edit prevents restoration. Use the bulk job list for this action. The visual editor has its own undo history.
- Back up `kramkit_merch_bulk` together with `kramkit_merch_change`. The stored job includes the approved position map, the reason, actor IDs and a revision digest. The original uploaded file is not retained. Establish retention and access policies before rollout.

### Verify an import

Select the category and the store view used for the CSV review. Open **Import audit history**. The **Issues** filter keeps earlier problems visible even after a later check passes. Use **All checks** to see the newest outcome, expand **Store-view details** and compare counts. **Load older** retrieves another 20 checks. Changing categories or store views clears the previous results. A role that can publish needs a separate history grant to see this panel.

After a bulk apply, restore or successful index retry, the worker saves the final job state and the audit request in one transaction. A blocked or failed job and a refresh needing attention leave an issue. This feature covers this module's CSV workflow. It does not subscribe to unrelated Magento product imports. The audit updates its own history only. It cannot change positions, reindex products, retry publication or repair data.

The default cron group runs `kramkit_merch_audit` every minute. A dispatch considers up to 12 due checks and stops taking more after 20 seconds. A check already running can finish. The worker validates the requesting account and permissions, current publication and indexer status before scanning. A backlog can delay checks even for other categories. Temporary problems allow four retries after 1, 2, 4 and 8 minutes. Actual times depend on cron.

| Status | What to do |
| --- | --- |
| Queued | Wait for the next cron run, then refresh history. |
| Waiting | Inspect the indexers, Magento cron, inventory and search. The previous attempt remains in history when a retry runs. |
| Passed | Review the checked counts and the guest sample. Check the storefront separately for promotions and custom experiences. |
| Needs review | Inspect the account grants, category settings and store results. Resolve the cause, then choose **Recheck order** on the newest eligible check under **All checks**. |
| Failed | Check the bulk job and its recovery controls. A failed refresh can follow an already committed write. |
| Superseded | Review the current category and any later assignment, SKU or position changes. |

Each complete check compares all direct link IDs, product IDs, SKUs and positions with the committed revision. It checks the expected direct category index rows for each active store view sharing the category, including website assignment, product status, visibility and position. Store-specific status and visibility use the scoped comparison. The additional guest check reads up to 12 results per view from the native listing. It accepts tied positions and requires a nonempty matching sample. An empty listing, custom provider or different default sort can require review. This observation does not cover every search result, customer context, custom theme, external cache or future stock change.

Keep `kramkit_merch_audit` in backups and include it in your retention policy. It records attempts, administrative IDs, scope, counts, status and guidance. The history response omits the requesting user ID, approval reason, SKU list, raw exceptions, saved position maps and revision digest.

## Arrange a category

1. Open **Catalog → Category Merchandising** and select an active preview store view. Search by name or ID, browse the category tree, or enter a category ID below the store root. Choose **Load category**.
2. Review the direct assignments and product status. Switch between **Cards** and **Compact list**. Each page shows up to 24 products. Filter by name or SKU across all pages to locate an item. Pins survive page changes. Each slot refers to the entire list.
3. Choose current position, newest first or product name. **Available first** groups eligible unpinned products before unavailable products. A pin always wins. Availability uses the preview website's indexed stock, status, visibility and website assignment. Delayed indexing and reservations can affect checkout separately.
4. Drag a card onto a slot, enter a slot and choose **Pin**, use **Move up** or **Move down**, or press Alt + Up or Alt + Down on a product control. If a slot is occupied, unpin the named item or select a different slot. Adjusting the preview leaves the storefront unchanged.

## Save and review

Enter a draft name and an optional operator note, then choose **Save draft**. Each save appends a version with the editor ID, UTC time, controls and assignment snapshot. The picker lists the 100 most recently saved drafts in this scope. **Previous version** opens an older snapshot with its controls reapplied to current data. Compare saved and proposed slots, inspect removed items and unavailable pins, then open the latest version or save a separate copy.

If another editor saves first, the older request is rejected. Reopen the latest version or save your work as a copy. If the catalog or observed listing changes, reopen the draft, review differences and use **Review and rebase**. Confirm the new version before publication. Pins for missing products or impossible slots drop from the working controls. The original snapshot remains available.

### Check each affected view

**Guest listing · First 12 products** shows the current native Magento results beside a projection for each active store view sharing this category. A SKU below the first page can move into the first 12. Check products leaving those places, inherited results, excluded assignments, pinned products and unavailable configurable options. The context line shows the website, inventory stock and default sort.

While you adjust pins or ranking, the board can reuse a recent native listing for up to 60 seconds. It rereads direct product data and stock on each preview. Use **Refresh listings** to request a fresh comparison without losing your arrangement. Draft saves and publication always request fresh listings. If the inputs have changed, check the new results before retrying.

- Position sorting uses proposed values for direct products and existing indexed positions for inherited products. Ties preserve observed order in the projection and carry a warning. A different default sort retains the observed order.
- The comparison uses Magento's guest catalog layer, default ascending sort and current search results. It cannot predict custom filters, signed-in prices, personalized search or future index and stock changes. A missing or partial result suppresses the projected order when the native query fails or exceeds 500 rows. Variant checks cover up to 2,000 child links per view.
- The checker flags an unexpected collection, search engine or enabled Live Search listing module. For other services set **Stores → Configuration → Catalog → Catalog → Category Merchandising → External Provider Controls Category Listings** to **Yes** in the affected scope. Test the provider's storefront separately.
- Inspect and acknowledge each affected view with warnings before publication. A fresh preview resets these acknowledgements. Resolve stale indexes and check the actual listing first when verification is incomplete.

## Publish or restore

**Publication changes native category positions across all store views.** Save pending draft edits and choose **Approve and publish**, or leave the draft name and note empty for **Publish order**. Approval records the publishing administrator's decision. The module allows the same user to edit and publish with the required permissions. Confirm the number of changed values, check the change number and refresh status, then verify a signed-out storefront page.

Use **Preview previous order** to inspect the latest publication and **Restore order** to reinstate its exact raw positions. Restoration requires the same assignment IDs and position values as the last publication. It records a new event. There is no automatic redo.

## Build a category rule

1. Load the destination category in the store view that will supply product values and indexed stock. Expand **Merchandising rule**. One definition controls direct assignments and positions for the entire category across store views. Only the chosen view can edit an existing rule.
2. Name the rule and choose another category under the same store root. The selector suggests up to 100 categories and also accepts an ID. Only products directly assigned to that source can enter the destination automatically.
3. Choose whether all or any of 1–12 conditions must match. SKU and name support case-insensitive equality, containment and prefix matching. Enter a Magento product type code or choose a configured single-select manufacturer, color or size. Price compares the stored catalog price in base currency before discounts. Creation dates are inclusive UTC days. Availability uses website stock. Add **Available on website** equal to **Yes** to require salability. Disabled, hidden, off-website and unknown-stock candidates cannot enter.
4. Optionally require a minimum percentage of enabled, website-assigned and salable children for configurable products. Coverage uses all linked children as the denominator and rounds down. A simple product ignores this threshold. Rule evaluation stops above 2,000 child links.
5. Enter one exact, case-sensitive SKU per line in the optional lists. **Keep** protects an existing assignment even after it stops matching. **Exclude** prevents a rule match. A manual assignment survives an exclusion. New matches follow existing products in source order. Higher, normal and lower priority groups keep their relative order. Locked slots take precedence and require a product in the result.
6. Choose **Preview rule changes**. Check the affected views, added, removed, held and moved totals, then filter by change, SKU, product or reason. **Held** means the same ordinal slot. **Skipped** explains a candidate outside both sets. Review pages contain up to 50 rows. The rule review compares direct assignments. Use the board and a signed-out storefront to check actual listing visibility after indexing.
7. Resolve blocked changes, acknowledge warnings and confirm **Publish rule**. A changed definition with identical positions records a revision without refreshing the listing. A repeated, identical rule produces no revision.

For example, select a stockroom category, require an SKU starting with `TRAIL-` and website availability, then lock `TRAIL-115` at slot 1. Verify the lock, moved products and affected views before publication. If that SKU leaves the eligible set, the next run stops for review.

### Protecting manual work

The first run treats existing destination products as manual. A rule owns only links it introduces. A manually removed link stays suppressed until someone directly assigns that product again. A recreated link becomes manual. A scheduled run stops when it detects an external change to destination links or positions. Review the current state and publish a fresh rule revision to accept those edits. A board publication can also trigger this check.

Rules refuse an empty source, an empty result, a missing locked slot, a circular source chain and removals above the larger of one product and one quarter of the current assignments rounded down. Missing stock data for an evaluated rule-owned product blocks a removal. Pause the schedule before importing a partial catalog. The removal limit applies to each publication.

### Scheduling and recovery

Enable **Apply this rule automatically on schedule** and publish to opt in. Magento's default cron group runs `kramkit_merch_reconcile` every 15 minutes. Each run checks the approving account and current permissions. Revoked access, blocked decisions and refresh errors are logged. A blocked category does not stop later categories. Scheduling can be paused without changing assignments. The editor shows a scheduled timestamp when cron made the latest change. Unchanged runs leave no history.

After a rule publication use **Preview previous assignments** and **Restore assignments**. This restores the immediately preceding membership, raw positions and definition with scheduling switched off. Restoring the first rule returns the category to manual management. The operation requires the latest recorded revision and the same native link identities and positions. Deleting the underlying products can prevent recovery. Order-only restoration and rule restoration are separate actions. Preserve database backups for older history.

## Run a campaign

A campaign temporarily changes the order of products already assigned to a category. The same native positions apply to every store view. Choose the store view whose website stock should determine which SKU takes the first slot. A product available there can be unavailable on another website. In that case the shared order may need review because the first item cannot be confirmed everywhere. The calendar shows reservations in every affected view. Open the original evaluation view to manage a reservation.

1. Load the category and set the desired board strategy, available-first grouping and pins. Open **Campaign calendar** and **New campaign**. Give the campaign a name and a reason that other editors can read.
2. Enter start and end in the displayed store timezone. Use future times, leaving enough time for approval and scheduling. The preview shows the corresponding UTC interval. A local minute that is missing or repeated during a daylight-saving transition is rejected. Pick an unambiguous time.
3. Enter an exact primary SKU and optionally a backup SKU. Both must already be directly assigned. Slot one belongs to the primary or its substitute. Keep both SKUs free of other pins. Other pins retain their absolute slots. At least one of the two choices must currently be available.
4. Choose **Preview campaign**. Check the two proposed orders, stock warnings, affected views and UTC window. Search the comparison by name or SKU. An edit to the form or board invalidates this preview. Choose **Save campaign draft** to retain these decisions. To revise a proposal, create a replacement and cancel the obsolete draft.
5. Use **Inspect saved order** to review the original decisions and up to 20 recent changes. **Approve** reserves the category across store views. **Schedule** enables automatic publication. The same administrator may perform both steps if granted both permissions. Assign separate roles when independent review is required.
6. **Refresh calendar** shows the current state. On launch, verify the applied SKU and the listing status, then check the signed-out page. The order uses the approved product sequences. Later changes to product names or ranking inputs do not cause a fresh sort. Stock can switch the first slot between the two approved sequences.

### Execution and intervention

- Run Magento cron normally. The default group checks `kramkit_merch_campaigns` every minute. Start is inclusive and end is exclusive. A late worker launches within the window and skips an entirely missed campaign. Actual visibility depends on cron and indexing latency.
- Approved, scheduled and active windows cannot overlap for a category. Adjacent windows may share a boundary. Pause any automatic membership rule first. Approval and scheduling permissions are checked again when the worker runs. If access is lost before launch, the campaign is blocked. If access is lost while active, automatic changes pause. An authorized operator must inspect the conflict and restore or release the order.
- The backup takes over when the primary becomes unavailable in the evaluation store. A restocked primary returns on the next check. If neither choice is available at launch, the campaign is blocked. If both become unavailable during the campaign, Magento restores the prior order and stops. With no backup, loss of the primary has the same effect.
- **Cancel campaign** cancels a pending reservation. **Stop and restore** ends an active campaign early. Normal expiry and early stop restore the original native values, including gaps and ties. A later change to assignments, link identities, positions or conflicting publication history prevents unattended restoration. Inspect the category before using **Release conflict**, which keeps the current order.
- Publication and verification are separate. **Verified** means the module observed the expected native guest listing and first SKU when applicable in every reviewed view at the check time. An alternate sort or external provider can require manual review. This check does not inspect page caches, theme markup, customer-specific results or subsequent changes.
- A pending check is retried at one-minute intervals for up to three automatic attempts including the first. Check indexer health, price data, cron and search when a check fails. **Retry verification** refreshes affected product indexes and checks the listing again without writing positions. A failed check leaves the committed revision visible in the calendar.
- Back up `kramkit_merch_campaign` and `kramkit_merch_campaign_event` with the existing history. The tables include operator IDs, reasons and reviewed orders. Restrict access and establish retention locally. Stop active campaigns before disabling the module or retiring an evaluation store.

## Scope and limits

- The visual editor, campaigns and rule workflows are limited to 500 direct assignments per category. Bulk CSV ordering has a separate limit of 50,000. The order board preserves membership. Only the rule workflow can add and remove direct links. Campaigns change positions only. Inherited products may appear between direct assignments.
- The editor breaks equal native positions by product ID. Equal ranking values retain their prior order. Product names use Unicode case folding and byte order. Newest uses product creation time.
- A changed order receives consecutive native values starting at 1. An unchanged order preserves ties, gaps and zero values. There is no write for an unchanged order.
- Pins and ranking criteria apply once when published. Drafts persist for reuse. Recurring rules have their own persistent slots. Nested condition groups, recurring campaign dates and independent per-view positions are outside the supported scope.
- Use a staging store with standard Magento Open Source category tables. Commerce staging, B2B permissions, third-party ordering, additional stock topologies, alternate themes and headless clients need separate validation. Measure preview time with your own catalog and view count before wider use.

## Operation and recovery

Preview reads the catalog. Saving a draft writes only to `kramkit_merch_draft` and `kramkit_merch_draft_version`. Visual order publication rechecks the listing before acquiring database locks, then rechecks category inputs, assignments, history and the selected draft version inside the transaction. External search and inventory services can change outside that transaction. Rule publication rechecks the source, target, applicable product facts and revision inside the transaction. It updates only changed native links in `catalog_category_product` and records ownership in `kramkit_merch_rule`. A full Magento category save and its event sequence do not run.

Each publication adds an entry in `kramkit_merch_change` with the category, store, administrator, time, settings, before and after positions, optional restore source, reviewed warnings and any approved draft version. Restrict access to historical notes, include these tables in backups and plan retention before a wider rollout.

After commit, the Product Categories and Catalog Search processors receive changed product IDs. The category path supplies cache tags. Scheduled indexers need working cron. A processor can return normally while category or search indexing remains invalid. Check the indexer state and verify the affected pages. A refresh warning means the database change is already recorded. Check the latest change before attempting another publication. Inspect Magento logs, repair the indexer problem and follow the installation's normal reindex and cache procedure. On a disposable site the relevant commands are

```sh
bin/magento indexer:status
bin/magento indexer:reindex catalog_category_product catalog_product_category catalogsearch_fulltext
bin/magento cache:clean block_html full_page
```

Disabling the module leaves published Magento assignments and positions in place. **Running `setup:upgrade` with the module disabled can drop all eight module tables**, including restoration data. See [deployment and recovery](docs/Deployment.md) for the drain check, backups and removal steps.

## Tests

From the test Magento root, with development dependencies installed, run

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php app/code/KramKit/CategoryMerchandising/Test/Unit
vendor/bin/phpcs --standard=Magento2 --extensions=php,phtml app/code/KramKit/CategoryMerchandising
```

Run dependency injection compilation first so Magento's generated factories are available. Run `Test/Integration` with Magento's integration framework and an isolated integration database. It exercises immutable versions, competing edits, rebase, store boundaries, native link history, campaign reservations, audit versions, bulk writes, exact restoration and scheduler pagination.

For an application smoke test, prepare a category with tied and sparse positions, one disabled product, a hidden product and an unavailable product. Warm the signed-out category page. Open the same category in two Admin sessions, publish a different first product in one session and attempt the older publication in the other. Confirm rejection, exact membership, default order, shopper price sort, cache refresh and restoration of the original raw positions. Repeat with scheduled indexing after processing the relevant changelogs.

See the [change history](CHANGELOG.md) and [license](LICENSE).
