# Deployment and recovery

Use this checklist with the [merchant guide](../README.md) and [change history](../CHANGELOG.md). The 1.0.0 archive contains an app/code module with a Composer manifest at its root.

## Tested scope

| Magento Open Source | PHP | Checks |
| --- | --- | --- |
| 2.4.9 | 8.4.18 | Upgrade from 0.5.0-alpha.2, dependency injection compilation, en_US Admin and Luma static deployment, cron, Admin, native listings, unit and database tests |
| 2.4.9 | 8.5.3 | Fresh installation, database status, worker status, unit and database tests, removal rehearsal on an empty installation |

The fixtures used MySQL 8.4.8, OpenSearch 2.12.0, Magento Inventory Management and native category indexing. The upgraded catalog used two active views on one website. The manifest states dependency constraints. Test the exact store stack separately, including search, caches, PHP limits, order volume and extensions. This matrix does not establish compatibility with Commerce staging, alternative search, headless listings, other Magento versions or multi-stock routing.

## Install or upgrade

1. Take a consistent database backup and preserve matching code, configuration and deployment assets. Test the restore on a separate instance. Include assignment IDs, SKU data and all module tables. History alone cannot restore an installation.
2. Rehearse the deployment on a copy. Record the last approved jobs, campaigns and automatic rules. Block new approvals during the cutover. Let active workers finish and coordinate a pause in the site's normal cron runner before changing code or schema. For an upgrade from the previous pilot, inspect pending work in Admin. The status command first ships in 1.0.0.
3. Deploy a single copy of the module and follow the [installation commands](../README.md#installation). Allow for sales module dependencies, new database indexes and recompilation. Deploy the site's usual frontend assets as part of the Magento build. Set PHP and web server request limits for the intended file size. An 8 MiB CSV needs at least 10 MiB of POST space.
4. Confirm that the schema is current. Review the altered roles and sign in again. Reopen saved visual drafts, refresh their reviews and save new versions before approval. A bulk job approved under 0.5.0-alpha.2 can still run. Inspect those jobs before resuming cron.
5. Set **External Provider Controls Category Listings** for views with a custom ordering provider. The configuration path is `kramkit_merch/listing/external`. Test the actual signed-out listing for each view and any non-native client.
6. Resume the normal scheduler and check status after the four jobs have run. Use a small disposable category for the [first-use exercise](../README.md#first-use). Confirm the catalog order, next page, alternate sort, latest check and exact reversal before widening access.

## Monitor

Run as the Magento filesystem owner. The command reads status without running a worker, changing a job or publishing an order.

```sh
bin/magento kramkit:merchandising:status
bin/magento kramkit:merchandising:status --json
bin/magento kramkit:merchandising:status --drain --json
```

Exit 0 means the selected check passed. Exit 1 means a check failed or the status could not be read. Treat an unavailable report as a failure. The JSON output contains aggregate counts, job names and UTC times. It excludes SKUs, account details and sales amounts.

| Signal | Action |
| --- | --- |
| Unknown, missed, failed or old cron result | Check Magento's default cron group. Bulk orders, audit and campaigns run every minute with a five-minute freshness limit. Reconciliation runs every 15 minutes with a 35-minute limit. A new installation can report unknown until each worker finishes. |
| Index pending | Check category, product category, search, price, stock and inventory indexers and their scheduled backlogs. Repair the cause before requesting another check. |
| Audit more than five minutes overdue or pending bulk job unchanged for over 15 minutes | Inspect the operations queue, category history and Magento logs. Confirm the last committed change before recovery. |
| Healthy workers with an open incident | Inspect the affected store and category. A completed check can request human review while worker health is green. A refresh failure can follow a successful write. Use the appropriate retry or restoration control. |

The native audit covers the entire direct revision, relevant store indexes and a guest sample of up to 12 results per view. Check rendered pages and cache behavior separately. Keep the right to recheck independent from publication and recovery rights.

## Retention and recovery

Record a retention period, owner and restore test schedule before rollout. Restrict access to notes, version snapshots, operator IDs and order history. Preserve the links between change history, drafts, campaigns, job baselines and audit attempts. There is no automatic purge. Avoid deleting individual rows or resetting counters. Export aggregate experiments separately if required. Their inputs are supplied by the operator and the calculator keeps no experiment archive.

For a wrong order, review the latest change and its current ownership. Use a guarded restore while the module is enabled. If the category has changed again, review a new plan. Check all affected listings after indexing. For a failed upgrade, stop new writes, preserve evidence and use the site's tested recovery plan with matched code and data. Coordinate any database recovery with the owners of live orders and inventory.

## Remove an app/code installation

**Running schema updates with this module disabled can permanently delete its data.** On the disposable test installation the eight module tables were dropped. Enabling the module again cannot recover earlier history. Native catalog assignments and positions are separate from module storage.

1. Freeze new requests. Pause automatic rules, cancel or finish reserved campaigns, resolve conflicts, and allow pending restores, refreshes and audits to complete. Review blocked jobs and earlier incidents in Admin. Restore any native order or membership you want to keep before removing the controls.
2. Check `--drain`. It counts queued, refreshing or restoring jobs, checks with a due time, reserved or active campaigns including conflicts, automatic rules and running workers. It does not count historical failures or prevent new submissions.
3. Coordinate a scheduler pause, wait for running jobs to finish and repeat the drain check. Require exit 0 and a verified backup. Keep the module enabled if you need its history. For a temporary pause, suspend automation and restrict permissions without disabling the module.
4. Only for deliberate data removal, with module files still present, run the following in the maintenance window.

```sh
bin/magento module:disable KramKit_CategoryMerchandising
bin/magento setup:upgrade
bin/magento setup:db:status
```

5. Verify the intended schema changes and catalog state. Remove the disabled app/code package from the next build. Recompile, refresh deployed assets and caches, resume scheduling and confirm signed-out category pages. Retire any module-specific monitoring and configuration through the site's configuration workflow.

This procedure covers the archive installation. Composer removal and public registry distribution are outside the tested path.
