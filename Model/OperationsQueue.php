<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/** Read scalar summaries only; publication maps and operator-provided text stay private. */
class OperationsQueue
{
    public const PAGE_SIZE = 20;

    /**
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $stores
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * Use independent descending ID cursors for jobs and current unresolved checks.
     *
     * Counts describe the complete selected store tree, independently of the cursor.
     *
     * @param int $storeId
     * @param string $kind
     * @param int $before
     */
    public function page(int $storeId, string $kind, int $before = 0): array
    {
        if (!in_array($kind, ['jobs', 'audits'], true) || $before < 0 || $storeId < 1) {
            throw new LocalizedException(__('Choose an active store view and queue.'));
        }
        $store = $this->stores->getStore($storeId);
        if (!$store->isActive()) {
            throw new LocalizedException(__('Choose an active store view and queue.'));
        }
        $db = $this->resource->getConnection();
        $rootPath = $db->fetchOne($db->select()->from(
            $this->resource->getTableName('catalog_category_entity'),
            ['path']
        )->where('entity_id = ?', (int)$store->getRootCategoryId()));
        if (!is_string($rootPath) || !preg_match('/^[0-9]+(?:\/[0-9]+)*$/D', $rootPath)) {
            throw new LocalizedException(__('The selected store category tree is unavailable.'));
        }
        $jobs = $this->jobs($storeId, $rootPath);
        $audits = $this->audits($storeId, $rootPath);
        $counts = ['jobs' => $this->count($jobs), 'audits' => $this->count($audits)];
        $query = $kind === 'jobs' ? $jobs : $audits;
        $id = $kind === 'jobs' ? 'j.job_id' : 'a.audit_id';
        $query->columns($kind === 'jobs' ? [
            'id' => 'j.job_id', 'category_id' => 'j.category_id', 'state' => 'j.state',
            'created_at' => 'j.created_at', 'updated_at' => 'j.updated_at',
            'total' => 'j.total', 'progress' => 'j.progress', 'writes' => 'j.writes'
        ] : [
            'id' => 'a.audit_id', 'category_id' => 'a.category_id', 'state' => 'a.state',
            'created_at' => 'a.created_at', 'total' => 'a.total', 'checked' => 'a.checked', 'job_id' => 'a.job_id'
        ]);
        if ($before) {
            $query->where($id . ' < ?', $before);
        }
        $rows = $db->fetchAll($query->order($id . ' DESC')->limit(self::PAGE_SIZE + 1));
        $more = count($rows) > self::PAGE_SIZE;
        $items = [];
        $now = time();
        foreach (array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            $item = [
                'id' => (int)$row['id'], 'category' => (int)$row['category_id'], 'state' => $row['state'],
                'created' => $row['created_at'], 'age' => $this->age($row['created_at'], $now),
                'total' => (int)$row['total'], 'guidance' => $this->guidance($kind, $row['state'])
            ];
            if ($kind === 'jobs') {
                $item['idle'] = $this->age($row['updated_at'], $now);
                $item['refreshTotal'] = (int)$row['writes'];
                $item['progress'] = min((int)$row['writes'], (int)$row['progress']);
            } else {
                $item['jobId'] = (int)$row['job_id'];
                $item['checked'] = min((int)$row['total'], (int)$row['checked']);
            }
            $items[] = $item;
        }
        return [
            'kind' => $kind, 'store' => $storeId, 'counts' => $counts, 'items' => $items,
            'next' => $more ? $items[self::PAGE_SIZE - 1]['id'] : 0,
            'checkedAt' => gmdate('Y-m-d H:i:s', $now)
        ];
    }

    /**
     * Select pending work and unresolved stops for the current native revision.
     *
     * @param int $storeId
     * @param string $rootPath
     */
    private function jobs(int $storeId, string $rootPath): Select
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_merch_bulk');
        $newer = $db->select()->from(['nj' => $table], ['job_id'])
            ->where('nj.category_id = j.category_id')->where('nj.store_id = j.store_id')
            ->where('nj.job_id > j.job_id');
        $effectiveChange = 'COALESCE(NULLIF(j.restore_id,0), j.change_id, 0)';
        $newerChange = $this->newerChange('j', $effectiveChange);
        $query = $db->select()->from(['j' => $table], [])
            ->where('j.store_id = ?', $storeId)
            ->where('j.state IN (?)', ['queued', 'restoring', 'refreshing', 'attention', 'blocked', 'failed'])
            ->where("j.state IN ('queued','restoring','refreshing') OR "
                . "(j.state IN ('attention','blocked','failed') AND " . $effectiveChange . ' > 0 AND NOT EXISTS ('
                . $newerChange . ')) OR '
                . "(j.state IN ('blocked','failed') AND " . $effectiveChange . ' = 0 '
                . 'AND NOT EXISTS (' . $newer . '))');
        return $this->tree($query, 'j', $rootPath);
    }

    /**
     * Keep only the latest issue for a currently published revision.
     *
     * @param int $storeId
     * @param string $rootPath
     */
    private function audits(int $storeId, string $rootPath): Select
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('kramkit_merch_audit');
        // A newer attempt replaces the older row. Pending rechecks retain an unresolved obligation.
        // A failed unpublished request has change_id=0 and must not mask a live revision.
        $newer = $db->select()->from(['na' => $table], ['audit_id'])
            ->where('na.category_id = a.category_id')->where('na.store_id = a.store_id')
            ->where('na.change_id = a.change_id')->where('na.audit_id > a.audit_id');
        $previousIssue = $db->select()->from(['pa' => $table], ['issue'])
            ->where('pa.category_id = a.category_id')->where('pa.store_id = a.store_id')
            ->where('pa.change_id = a.change_id')->where('pa.audit_id < a.audit_id')
            ->order('pa.audit_id DESC')->limit(1);
        $query = $db->select()->from(['a' => $table], [])
            ->joinInner(
                ['j' => $this->resource->getTableName('kramkit_merch_bulk')],
                'j.job_id = a.job_id AND j.category_id = a.category_id AND j.store_id = a.store_id',
                []
            )
            ->joinInner(
                ['ch' => $this->resource->getTableName('kramkit_merch_change')],
                'ch.change_id = a.change_id AND ch.category_id = a.category_id',
                []
            )
            ->where('a.store_id = ?', $storeId)
            ->where("a.issue = 1 OR (a.state = 'queued' AND (" . $previousIssue . ') = 1)')
            ->where('a.state IN (?)', ['waiting', 'review', 'failed', 'superseded', 'queued'])
            ->where('j.state IN (?)', ['applied', 'restored', 'attention', 'blocked', 'failed'])
            ->where('a.change_id = COALESCE(NULLIF(j.restore_id,0), j.change_id, 0)')
            ->where('NOT EXISTS (' . $newer . ')')
            ->where('NOT EXISTS (' . $this->newerChange('a', 'a.change_id') . ')');
        return $this->tree($query, 'a', $rootPath);
    }

    /**
     * Detect later native changes using the category and change index.
     *
     * @param string $alias
     * @param string $change
     */
    private function newerChange(string $alias, string $change): Select
    {
        return $this->resource->getConnection()->select()->from(
            ['nc' => $this->resource->getTableName('kramkit_merch_change')],
            ['change_id']
        )->where('nc.category_id = ' . $alias . '.category_id')->where('nc.change_id > ' . $change);
    }

    /**
     * Exclude deleted categories and categories outside the selected store tree.
     *
     * @param Select $query
     * @param string $alias
     * @param string $rootPath
     */
    private function tree(Select $query, string $alias, string $rootPath): Select
    {
        $db = $this->resource->getConnection();
        return $query->joinInner(
            ['c' => $this->resource->getTableName('catalog_category_entity')],
            'c.entity_id = ' . $alias . '.category_id',
            []
        )->where('(c.path = ' . $db->quote($rootPath) . ' OR c.path LIKE ' . $db->quote($rootPath . '/%') . ')');
    }

    /**
     * Count the complete scope before adding a cursor or projection.
     *
     * @param Select $query
     */
    private function count(Select $query): int
    {
        $count = clone $query;
        $count->columns(['total' => new \Zend_Db_Expr('COUNT(*)')]);
        return (int)$this->resource->getConnection()->fetchOne($count);
    }

    /**
     * Return a nonnegative elapsed time from a database UTC timestamp.
     *
     * @param string $created
     * @param int $now
     */
    private function age(string $created, int $now): int
    {
        $timestamp = strtotime($created . ' UTC');
        return $timestamp === false ? 0 : max(0, $now - $timestamp);
    }

    /**
     * Return translated controlled guidance without exposing stored diagnostics.
     *
     * @param string $kind
     * @param string $state
     */
    private function guidance(string $kind, string $state): string
    {
        if ($kind === 'audits') {
            if ($state === 'queued') {
                return (string)__('A recheck is queued. Wait for the audit worker, then refresh this queue.');
            }
            return (string)($state === 'waiting'
                ? __('Automatic checks are waiting for indexing. Review the category audit history if progress stops.')
                : __('Review order and indexing in the category audit history. Request a recheck if permitted.'));
        }
        return (string)match ($state) {
            'queued' => __('Waiting for the bulk worker. Check cron if the job makes no progress.'),
            'refreshing', 'restoring' => __(
                'A worker is completing this job. Review its category bulk status before taking another action.'
            ),
            'attention' => __(
                'Positions were written. Review category indexing and the bulk job before retrying the refresh.'
            ),
            default => __('The request stopped. Review the category bulk job and create a fresh reviewed request.')
        };
    }
}
