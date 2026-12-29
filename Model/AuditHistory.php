<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * Store one outcome per attempt. A successful recheck never removes an earlier issue.
 */
class AuditHistory
{
    private const TABLE = 'kramkit_merch_audit';
    private const PAGE_SIZE = 20;
    private const RETRY_SECONDS = [1 => 60, 2 => 120, 3 => 240, 4 => 480];

    /**
     * @param ResourceConnection $resource
     * @param RuleStorage $rules
     * @param Catalog $catalog
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly RuleStorage $rules,
        private readonly Catalog $catalog
    ) {
    }

    /**
     * Record the handoff in the same database transaction as the final bulk job status.
     *
     * @param array $job
     * @param string $state
     * @param string $previous
     */
    public function capture(array $job, string $state, string $previous): void
    {
        $complete = in_array($state, ['applied', 'restored'], true);
        $restore = $previous === 'restoring' || !empty($job['restore_id']);
        $this->insert([
            'job_id' => $job['job_id'], 'category_id' => $job['category_id'], 'store_id' => $job['store_id'],
            'change_id' => (int)($job['restore_id'] ?: $job['change_id']),
            'actor_id' => $job['actor_id'], 'operation' => $restore ? 'restore' : 'apply',
            'total' => $job['total'], 'state' => $complete ? 'queued' : 'failed', 'issue' => (int)!$complete,
            'due_at' => $complete ? gmdate('Y-m-d H:i:s') : null,
            'detail' => $complete ? (string)__('Waiting for an automatic check.')
                : ($state === 'attention' ? (string)__('Index refresh needs attention. Check the bulk job.')
                    : (string)__('The bulk request stopped before publication. Check the job before trying again.')),
            'views' => '[]'
        ]);
    }

    /**
     * Skip job snapshots and category-wide result scans. The cursor is exclusive.
     *
     * @param Selection $scope
     * @param bool $issues
     * @param int $before
     * @param bool $canRecheck
     */
    public function page(Selection $scope, bool $issues, int $before, bool $canRecheck): array
    {
        $this->catalog->read($scope, [], [], false);
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::TABLE), [
            'audit_id', 'job_id', 'change_id', 'operation', 'attempt', 'state', 'created_at',
            'detail', 'checked', 'total', 'views', 'due_at'
        ])->where('category_id = ?', $scope->categoryId)->where('store_id = ?', $scope->storeId)
            ->order('audit_id DESC')->limit(self::PAGE_SIZE + 1);
        if ($issues) {
            $query->where('issue = ?', 1);
        }
        if ($before) {
            $query->where('audit_id < ?', $before);
        }
        $rows = $db->fetchAll($query);
        $more = count($rows) > self::PAGE_SIZE;
        $latest = $canRecheck ? $this->currentId($scope) : 0;
        $items = [];
        foreach (array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            $items[] = [
                'id' => (int)$row['audit_id'], 'jobId' => (int)$row['job_id'],
                'changeId' => (int)$row['change_id'], 'operation' => $row['operation'], 'state' => $row['state'],
                'created' => $row['created_at'], 'detail' => $row['detail'], 'attempt' => (int)$row['attempt'],
                'checked' => (int)$row['checked'], 'total' => (int)$row['total'],
                'views' => json_decode($row['views'], true, 5, JSON_THROW_ON_ERROR),
                'canRecheck' => $latest === (int)$row['audit_id'] && !$row['due_at']
            ];
        }
        return ['items' => $items, 'next' => $more ? $items[self::PAGE_SIZE - 1]['id'] : 0];
    }

    /**
     * Accept one recheck for the latest completed revision only.
     *
     * @param Selection $scope
     * @param int $id
     * @param int $actor
     */
    public function recheck(Selection $scope, int $id, int $actor): void
    {
        $this->catalog->read($scope, [], [], false);
        $this->rules->transaction($scope->categoryId, null, function () use ($scope, $id, $actor): array {
            if ($actor < 1 || $id < 1 || $id !== $this->currentId($scope)) {
                throw new LocalizedException(__('Refresh the history and select the current revision.'));
            }
            $row = $this->entry($id, true);
            if ($row['due_at'] || (int)$row['category_id'] !== $scope->categoryId
                || (int)$row['store_id'] !== $scope->storeId
            ) {
                throw new LocalizedException(__('Check the current audit status.'));
            }
            $this->insert([
                'job_id' => $row['job_id'], 'category_id' => $scope->categoryId, 'store_id' => $scope->storeId,
                'change_id' => $row['change_id'], 'actor_id' => $actor, 'operation' => 'recheck',
                'total' => $row['total'], 'state' => 'queued', 'due_at' => gmdate('Y-m-d H:i:s'),
                'detail' => (string)__('Waiting for a requested recheck.'), 'views' => '[]'
            ]);
            return [];
        });
    }

    /**
     * Read the job through a scoped join. Never accept a client-supplied baseline.
     *
     * @param int $id
     * @param bool $lock
     */
    public function entry(int $id, bool $lock = false): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow($db->select()->from(['a' => $this->resource->getTableName(self::TABLE)])
            ->joinInner(
                ['j' => $this->resource->getTableName('kramkit_merch_bulk')],
                'j.job_id = a.job_id AND j.category_id = a.category_id AND j.store_id = a.store_id',
                ['baseline', 'publication' => 'change_id', 'restoration' => 'restore_id', 'job_state' => 'state']
            )->where('a.audit_id = ?', $id)->forUpdate($lock));
        if (!$row) {
            throw new LocalizedException(__('The selected audit is unavailable.'));
        }
        return $row;
    }

    /**
     * Bound per-minute work and let old checks run first.
     */
    public function due(): array
    {
        $db = $this->resource->getConnection();
        return $db->fetchCol($db->select()->from($this->resource->getTableName(self::TABLE), ['audit_id'])
            ->where('due_at <= ?', gmdate('Y-m-d H:i:s'))->order(['due_at ASC', 'audit_id ASC'])->limit(12));
    }

    /**
     * Finalize the first queued entry or append a new outcome after waiting for an indexer.
     *
     * @param array $entry
     * @param array $result
     */
    public function finish(array $entry, array $result): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $first = $entry['state'] === 'queued';
        $attempt = $first ? 1 : (int)$entry['attempt'] + 1;
        $delay = self::RETRY_SECONDS[$attempt] ?? 0;
        $state = $result['state'];
        if ($state === 'waiting' && !$delay) {
            $state = 'review';
            $result['detail'] .= ' ' . __('Automatic checks stopped. Check indexing and request a recheck.');
        }
        $updates = [
            'attempt' => $attempt, 'state' => $state, 'issue' => (int)($state !== 'passed'),
            'checked' => $result['checked'] ?? 0, 'detail' => $result['detail'],
            'views' => json_encode($result['views'] ?? [], JSON_THROW_ON_ERROR),
            'due_at' => $state === 'waiting' ? gmdate('Y-m-d H:i:s', time() + $delay) : null
        ];
        $db->beginTransaction();
        try {
            if ($state === 'passed' && !$this->stillCurrent($entry)) {
                $updates['state'] = 'superseded';
                $updates['issue'] = 1;
                $updates['detail'] = (string)__('The revision changed during verification. Review the current order.');
                $updates['views'] = '[]';
            }
            $changed = $db->update($table, $first ? $updates : ['due_at' => null], [
                'audit_id = ?' => $entry['audit_id'], 'state = ?' => $entry['state'], 'due_at = ?' => $entry['due_at']
            ]);
            if ($changed && !$first) {
                $this->insert($updates + array_intersect_key($entry, array_flip([
                    'job_id', 'category_id', 'store_id', 'change_id', 'actor_id', 'operation', 'total'
                ])));
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Serialize the final success decision with a competing publication or restore.
     *
     * The catalog scan and remote searches run outside this short transaction.
     *
     * @param array $entry
     */
    private function stillCurrent(array $entry): bool
    {
        $db = $this->resource->getConnection();
        $category = (int)$entry['category_id'];
        $locked = $db->fetchOne($db->select()->from(
            $this->resource->getTableName('catalog_category_entity'),
            ['entity_id']
        )->where('entity_id = ?', $category)->forUpdate(true));
        if (!$locked) {
            return false;
        }
        $live = $this->entry((int)$entry['audit_id'], true);
        return in_array($live['job_state'], ['applied', 'restored'], true)
            && (int)($live['restoration'] ?: $live['publication']) === (int)$entry['change_id']
            && (int)($this->rules->last($category)['change_id'] ?? 0) === (int)$entry['change_id'];
    }

    /**
     * Locate the latest eligible check without reading private order maps.
     *
     * @param Selection $scope
     */
    private function currentId(Selection $scope): int
    {
        $last = (int)($this->rules->last($scope->categoryId)['change_id'] ?? 0);
        if (!$last) {
            return 0;
        }
        $db = $this->resource->getConnection();
        return (int)$db->fetchOne($db->select()->from(
            ['a' => $this->resource->getTableName(self::TABLE)],
            ['audit_id']
        )->joinInner(
            ['j' => $this->resource->getTableName('kramkit_merch_bulk')],
            'a.job_id = j.job_id AND j.store_id = a.store_id AND j.category_id = a.category_id',
            []
        )->where('a.change_id = ?', $last)->where('a.store_id = ?', $scope->storeId)
            ->where('a.category_id = ?', $scope->categoryId)->where('j.state IN (?)', ['applied', 'restored'])
            ->order('a.audit_id DESC')->limit(1));
    }

    /**
     * Persist internal audit fields only.
     *
     * @param array $data
     */
    private function insert(array $data): void
    {
        $this->resource->getConnection()->insert($this->resource->getTableName(self::TABLE), $data);
    }
}
