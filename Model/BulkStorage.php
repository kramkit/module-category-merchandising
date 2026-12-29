<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * Keep target maps off the job list. Store changes and worker progress in the native transaction.
 */
class BulkStorage
{
    private const TABLE = 'kramkit_merch_bulk';
    private const HISTORY = 'kramkit_merch_change';

    /**
     * @param ResourceConnection $resource
     * @param AuditHistory $audits
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly AuditHistory $audits
    ) {
    }

    /**
     * Save decisions only after confirming a complete, changed review.
     *
     * @param Selection $scope
     * @param array $plan
     * @param int $actor
     * @param string $reason
     */
    public function create(Selection $scope, array $plan, int $actor, string $reason): int
    {
        $before = array_column($plan['products'], 'position', 'id');
        $writes = count(array_diff_assoc($plan['targets'], $before));
        if (!$writes) {
            throw new LocalizedException(__('The order is already in place.'));
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $db->insert($table, [
            'category_id' => $scope->categoryId, 'store_id' => $scope->storeId,
            'admin_id' => $actor, 'actor_id' => $actor, 'reason' => $reason,
            'revision' => $plan['revision'], 'baseline' => $plan['baseline'],
            'targets' => json_encode($plan['targets'], JSON_THROW_ON_ERROR),
            'total' => count($before), 'writes' => $writes, 'state' => 'queued',
            'detail' => (string)__('Waiting for the next bulk order worker.')
        ]);
        return (int)$db->lastInsertId($table);
    }

    /**
     * Read a scoped job after acquiring the category lock.
     *
     * @param Selection $scope
     * @param int $id
     */
    public function job(Selection $scope, int $id): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::TABLE))
                ->where('job_id = ?', $id)->where('category_id = ?', $scope->categoryId)
                ->where('store_id = ?', $scope->storeId)->forUpdate(true)
        );
        if (!$row) {
            throw new LocalizedException(__('Reload this category and check the job number.'));
        }
        return $row;
    }

    /**
     * Keep the latest reversible change visible even after many cancelled jobs.
     *
     * @param Selection $scope
     * @param int $last
     */
    public function recent(Selection $scope, int $last): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::TABLE), [
                'job_id', 'state', 'reason', 'created_at', 'total', 'writes', 'detail', 'change_id', 'restore_id'
            ])->where('category_id = ?', $scope->categoryId)->where('store_id = ?', $scope->storeId)
                ->order(new \Zend_Db_Expr("CASE WHEN state IN ('queued','restoring','refreshing') THEN 0 "
                    . "WHEN change_id = " . $last . " THEN 1 ELSE 2 END"))
                ->order('job_id DESC')->limit(10)
        );
    }

    /**
     * A deleted category can no longer provide a row lock. Keep its history out of the live queue.
     *
     * @param int $category
     * @param int $id
     */
    public function stopIfDeleted(int $category, int $id): void
    {
        $db = $this->resource->getConnection();
        $exists = $db->select()->from($this->resource->getTableName('catalog_category_entity'), ['entity_id'])
            ->where('entity_id = ?', $category);
        if (!$db->fetchOne($exists)) {
            $db->update($this->resource->getTableName(self::TABLE), [
                'state' => 'blocked', 'detail' => (string)__('The category was deleted. This job has stopped.')
            ], [
                'job_id = ?' => $id, 'category_id = ?' => $category,
                'state IN (?)' => ['queued', 'restoring', 'refreshing']
            ]);
        }
    }

    /**
     * Limit each cron dispatch to a small number of jobs.
     */
    public function due(): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::TABLE), ['job_id', 'category_id', 'store_id'])
                ->where('state IN (?)', ['queued', 'restoring', 'refreshing'])
                ->order(['updated_at ASC', 'job_id ASC'])->limit(10)
        );
    }

    /**
     * Compare the expected state when completing work outside the native transaction.
     *
     * @param int $id
     * @param string $expected
     * @param array $data
     */
    public function update(int $id, string $expected, array $data): void
    {
        $db = $this->resource->getConnection();
        if ($db->update($this->resource->getTableName(self::TABLE), $data, [
            'job_id = ?' => $id, 'state = ?' => $expected
        ]) !== 1) {
            throw new LocalizedException(__('The bulk job changed. Refresh the job list.'));
        }
    }

    /**
     * Make a terminal worker state and its audit obligation visible in a single commit.
     *
     * @param int $id
     * @param string $expected
     * @param array $data
     */
    public function finish(int $id, string $expected, array $data): void
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $this->update($id, $expected, $data);
            $job = $db->fetchRow($db->select()->from($this->resource->getTableName(self::TABLE), [
                'job_id', 'category_id', 'store_id', 'change_id', 'restore_id', 'total', 'actor_id'
            ])->where('job_id = ?', $id));
            $this->audits->capture($job, $data['state'], $expected);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Get the original native map and the exact IDs requiring refresh, including tied positions.
     *
     * @param array $job
     */
    public function original(array $job): array
    {
        $db = $this->resource->getConnection();
        $before = $db->fetchOne(
            $db->select()->from($this->resource->getTableName(self::HISTORY), ['before_positions'])
                ->where('change_id = ?', $job['change_id'])->where('bulk_id = ?', $job['job_id'])
                ->where('category_id = ?', $job['category_id'])
        );
        if (!$before) {
            throw new LocalizedException(__('The original change record is missing.'));
        }
        return json_decode($before, true, 4, JSON_THROW_ON_ERROR);
    }

    /**
     * Join each bounded set of ID and position pairs by primary key. Never insert or delete a link.
     *
     * @param array $job
     * @param array $before
     * @param array $after
     */
    public function publish(array $job, array $before, array $after): int
    {
        $changes = array_diff_assoc($after, $before);
        if (array_diff_key($before, $after) || array_diff_key($after, $before)
            || count($changes) !== (int)$job['writes'] || !$changes
        ) {
            throw new LocalizedException(__('The assignment set or the reviewed order changed.'));
        }
        $db = $this->resource->getConnection();
        $batch = new \Zend_Db_Expr(
            "JSON_TABLE(?, '$[*]' COLUMNS(product_id INT UNSIGNED PATH '$[0]', target INT PATH '$[1]'))"
        );
        $select = $db->select()->joinInner(
            ['batch' => $batch],
            'links.product_id = batch.product_id AND links.category_id = ?',
            ['position' => 'target']
        );
        $sql = $db->updateFromSelect($select, ['links' => $this->resource->getTableName('catalog_category_product')]);
        foreach (array_chunk($changes, 2000, true) as $chunk) {
            $pairs = array_map(null, array_keys($chunk), array_values($chunk));
            $written = $db->query($sql, [json_encode($pairs, JSON_THROW_ON_ERROR), (int)$job['category_id']]);
            if ($written->rowCount() !== count($chunk)) {
                throw new LocalizedException(__('The assignments changed during publication.'));
            }
        }
        $table = $this->resource->getTableName(self::HISTORY);
        $db->insert($table, [
            'category_id' => $job['category_id'], 'store_id' => $job['store_id'], 'bulk_id' => $job['job_id'],
            'admin_id' => $job['actor_id'], 'undo_of' => $job['change_id'],
            'settings' => json_encode(['action' => $job['state']], JSON_THROW_ON_ERROR),
            'review' => json_encode([
                'approvedBy' => $job['admin_id'], 'revision' => $job['revision'], 'reason' => $job['reason']
            ], JSON_THROW_ON_ERROR),
            'before_positions' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_positions' => json_encode($after, JSON_THROW_ON_ERROR)
        ]);
        return (int)$db->lastInsertId($table);
    }
}
