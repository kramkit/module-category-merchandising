# Change history

## 1.0.0 · 2026-12-30

- Accept the verified Magento Inventory Sales API 1.2.5 contract used by the Magento Open Source 2.4.8-p5 Composer profile.
- Confirm the package installs through Composer and passes platform requirements and module registration on that profile with the Adobe-maintained JWT package.
- Publish the reviewed visual ordering, commercial ranking, campaign and bulk audit features described in the release candidate. Review the deployment guide and recompile dependencies when upgrading.

## 1.0.0-rc.1 · 2026-12-30

- Public release candidate for evaluation in an isolated Magento store. Review the platform dependency advisories with security checks enabled before installation.
- Rank visual category orders by net invoiced units or net merchandise sales from the last 30 complete store days. Show the cohort, currency and per-product contributions to authorized reviewers.
- Plan a two-group experiment, inspect purchase and return uncertainty, distinguish historical comparisons and export aggregate results. No tracking code is installed.
- Monitor outstanding CSV jobs and current audit issues across categories in a store. Open one category in a new tab without changing a work in progress.
- Add the read-only `kramkit:merchandising:status` command for health monitoring and pre-removal checks. Add scoped queue indexes and three independent permissions.
- Revalidate each scheduled rule owner, campaign approver and scheduler with isolated Magento role checks. Detect replaced assignment links in the visual approval fingerprint. Reopen and save reviewed drafts before publication after upgrading.
- Skip unnecessary sorting and case folding, omit thumbnails from secondary view reads and restrict native position lookups to observed product IDs.

## 0.5.0-alpha.2 · 29 December 2026

Local pilot for verifying bulk imports.

- Review issues and all checks by category and store view. Inspect store counts and keep prior issues after recovery. Grant read access and permission to request a check separately.
- Schedule a read-only check with each completed bulk apply, restore or index recovery. Verify the full native revision, direct category indexes and a guest sample of up to 12 results per view.
- Defer work during indexing, stream the approved order comparison and share SQL reads across up to four views of the same website. Preserve store-specific visibility and status checks.
- Isolate runtime permissions for each bulk and audit worker decision. Reject stale scopes and duplicate rechecks. Bound automatic retries and keep publication separate from verification.

## 0.5.0-alpha.1 · 29 December 2026

Local pilot for bulk category ordering.

- Export the direct order and preview complete or sparse CSV changes for up to 50,000 assignments. Inspect line errors, search by SKU and distinguish moved products from raw position writes.
- Approve a revision, queue an atomic position update and recover the exact previous order. Recheck administrator access and protect later edits. Retry a refresh independently of publication.
- Page the visual editor in groups of 24 cards while retaining pins and search across the 500-product visual workspace.
- Add job permissions and storage, extend history capacity and register a default-group cron worker. Bulk updates use JSON_TABLE and were tested on MySQL 8.4.

## 0.4.0-alpha.1 · 29 December 2026

Local pilot for scheduled category campaigns.

- Save primary and backup arrangements, review the local and UTC schedule and inspect recent activity.
- Separate design, approval, scheduling, cancellation and recovery permissions. Reject overlapping reservations and ambiguous local times.
- Launch and restore reviewed orders through Magento cron. Preserve manual changes, cover stock loss and skip missed windows.
- Verify native guest listings independently of publication. Retry a failed listing check without applying positions twice.
- Read only the two first-slot stock candidates during routine active checks while retaining the complete native assignment guard.

## 0.3.0-alpha.1 · 29 December 2026

Local pilot for recurring category membership and ordering.

- Preview all or any conditions against another category. Inspect added, removed, held, moved and skipped products with per-SKU reasons, variant coverage, search and paged filters.
- Preserve manual assignments and external exclusions. Apply keep and exclude lists, stable boosts, demotions and locked slots.
- Verify the reviewed inputs before publishing. Record native membership, positions and ownership in a single transaction. Restore the latest rule change with scheduling off.
- Opt in to a 15-minute Magento cron job. Recheck owner permissions, reject conflicting edits and avoid writing unchanged results.
- Load scoped product values in bulk. Skip thumbnails during rule evaluation and omit interactive comparison rows during scheduled checks.

## 0.2.0-alpha.1 · 29 December 2026

Local pilot for shared drafts and guest listing verification.

- Save named drafts and notes in a dedicated permission scope. Reopen prior versions, compare snapshots, save copies and explicitly rebase changed catalog inputs.
- Reject competing revisions and stale publications. Record the approved draft version, publisher and view warnings with the position change.
- Search the selected category tree, switch between cards and a compact list, move items by keyboard and identify conflicting pins.
- Compare the first 12 native and projected products by store view. Flag inherited results, alternate sorts, index inconsistencies, missing items, unavailable variants and external listing providers.
- Reuse a recent listing while moving products. Force fresh results on demand and before every save or publication. Warn if an index remains invalid after publication.
- Refresh the shared category index by changed product IDs and invalidate page tags for the category path.
- Upgrade existing publication history in place. Run the schema upgrade and deploy updated Admin assets before use.

## 0.1.0-alpha.1 · 29 December 2026

First local pilot for Magento Open Source.

- Preview up to 500 direct category assignments with store-specific product and stock context.
- Arrange unpinned products by position, creation date or name. Optionally put available products first.
- Pin individual products by drag or numbered slot and review changes before global publication.
- Record the change and prior positions in one transaction. Reject stale previews and restore the latest unchanged publication.
- Refresh category and search indexes according to their configured mode and invalidate affected page cache tags.

This build is intended for isolated evaluation. Persistent campaign rules, independent store orders and automated publication are outside its scope.
