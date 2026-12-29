<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Read aggregate operational signals without loading any product or order snapshots.
 */
class OperationalStatus
{
    private const MAX_AGE = [
        'kramkit_merch_bulk' => 300,
        'kramkit_merch_audit' => 300,
        'kramkit_merch_campaigns' => 300,
        'kramkit_merch_reconcile' => 2100
    ];

    /**
     * @param ResourceConnection $resource
     * @param AuditIndex $index
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly AuditIndex $index
    ) {
    }

    /**
     * Count only outstanding work. Previously resolved incidents are retained separately.
     *
     * @param bool $removal
     */
    public function read(bool $removal): array
    {
        $db = $this->resource->getConnection();
        $now = gmdate('Y-m-d H:i:s');
        $work = [
            'bulk' => $this->count('bulk', 'state IN (?)', ['queued', 'refreshing', 'restoring']),
            'audit' => $this->count('audit', 'due_at IS NOT NULL'),
            'campaign' => $this->count('campaign', 'state IN (?)', ['approved', 'scheduled', 'active', 'conflict']),
            'rules' => $this->count('rule', 'automatic = ?', 1)
        ];
        $cron = $this->resource->getTableName('cron_schedule');
        $running = (int)$db->fetchOne($db->select()->from($cron, [new \Zend_Db_Expr('COUNT(*)')])
            ->where('job_code IN (?)', array_keys(self::MAX_AGE))->where('status = ?', 'running'));
        $base = ['utc' => $now, 'work' => $work, 'running' => $running];
        if ($removal) {
            return $base + ['mode' => 'drain', 'ok' => !$running && !array_sum($work)];
        }

        $workers = [];
        $ready = $this->index->ready();
        $delayed = $this->count('audit', 'due_at < ?', gmdate('Y-m-d H:i:s', time() - 300));
        $stalled = $this->count(
            'bulk',
            "state IN ('queued','refreshing','restoring') AND updated_at < ?",
            gmdate('Y-m-d H:i:s', time() - 900)
        );
        $ok = $ready && !$delayed && !$stalled;
        foreach (self::MAX_AGE as $code => $age) {
            $last = $db->fetchRow($db->select()->from($cron, ['status', 'finished_at'])
                ->where('job_code = ?', $code)->where('status IN (?)', ['success', 'error', 'missed'])
                ->order(['scheduled_at DESC', 'schedule_id DESC'])->limit(1));
            $healthy = $last && $last['status'] === 'success' && $last['finished_at'] <= $now
                && $last['finished_at'] >= gmdate('Y-m-d H:i:s', time() - $age);
            $workers[$code] = [
                'status' => $last['status'] ?? 'unknown',
                'finished' => $last['finished_at'] ?? null,
                'healthy' => $healthy
            ];
            $ok = $ok && $healthy;
        }
        return $base + [
            'mode' => 'health', 'ok' => $ok, 'indexReady' => $ready,
            'overdueAudits' => $delayed, 'stalledJobs' => $stalled, 'workers' => $workers
        ];
    }

    /**
     * Use static module table names and predicates with bound values.
     *
     * @param string $table
     * @param string $predicate
     * @param array|string|int|null $value
     */
    private function count(string $table, string $predicate, array|string|int|null $value = null): int
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName('kramkit_merch_' . $table),
            [new \Zend_Db_Expr('COUNT(*)')]
        )->where($predicate, $value);
        return (int)$db->fetchOne($query);
    }
}
