<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Integration;

use KramKit\CategoryMerchandising\Model\AuditIndex;
use KramKit\CategoryMerchandising\Model\OperationalStatus;
use KramKit\CategoryMerchandising\Model\OperationsQueue;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

#[DbIsolation]
class OperationsQueueTest extends TestCase
{
    /** @var ResourceConnection */
    private ResourceConnection $resource;

    public function testCurrentIssuesScopeRedactionAndExclusiveCursor(): void
    {
        $this->resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $db = $this->resource->getConnection();
        $ownTransaction = !$db->getTransactionLevel();
        if ($ownTransaction) {
            $db->beginTransaction();
        }
        try {
            $root = $this->category();
            $category = $this->category($root);
            $otherCategory = $this->category($root);
            $foreignCategory = $this->category();
            $store = $this->createStub(Store::class);
            $store->method('isActive')->willReturn(true);
            $store->method('getRootCategoryId')->willReturn($root);
            $stores = $this->createStub(StoreManagerInterface::class);
            $stores->method('getStore')->willReturn($store);
            $queue = new OperationsQueue($this->resource, $stores);

            $job = $this->job($category, 'applied');
            $change = $this->change($category, $job);
            $db->update($this->table('bulk'), ['change_id' => $change], ['job_id = ?' => $job]);
            $oldIssue = $this->audit($category, $job, $change, 'review');
            $this->audit($category, $job, $change, 'passed', 0);
            self::assertSame(0, $queue->page(1, 'audits')['counts']['audits']);
            $this->audit($category, $job, $change, 'queued', 0);
            self::assertSame(0, $queue->page(1, 'audits')['counts']['audits']);
            $this->audit($category, $job, $change, 'review');
            $recheck = $this->audit($category, $job, $change, 'queued', 0);
            $pending = $queue->page(1, 'audits');
            self::assertSame([$recheck], array_column($pending['items'], 'id'));
            self::assertSame(1, $pending['counts']['audits']);
            self::assertSame('queued', $pending['items'][0]['state']);
            self::assertStringContainsString('recheck', $pending['items'][0]['guidance']);
            $current = $this->audit($category, $job, $change, 'waiting');
            // A later failed unpublished request does not resolve the live audit obligation.
            $failed = $this->job($category, 'failed');
            $this->audit($category, $failed, 0, 'failed');
            $this->job($category, 'cancelled');
            $page = $queue->page(1, 'audits');
            self::assertSame([$current], array_column($page['items'], 'id'));
            self::assertNotContains($oldIssue, array_column($page['items'], 'id'));
            self::assertSame(1, $page['counts']['audits']);
            $this->job($foreignCategory, 'queued');
            $this->job($category, 'queued', 2);
            $this->job($otherCategory, 'cancelled');
            $ids = [];
            for ($i = 0; $i < OperationsQueue::PAGE_SIZE + 2; ++$i) {
                $ids[] = $this->job($otherCategory, 'queued');
            }
            $first = $queue->page(1, 'jobs');
            self::assertCount(OperationsQueue::PAGE_SIZE, $first['items']);
            self::assertSame(count($ids), $first['counts']['jobs']);
            self::assertSame(array_reverse(array_slice($ids, 2)), array_column($first['items'], 'id'));
            $second = $queue->page(1, 'jobs', $first['next']);
            self::assertSame(array_reverse(array_slice($ids, 0, 2)), array_column($second['items'], 'id'));
            self::assertSame(0, $second['next']);
            foreach ([$first['items'][0], $page['items'][0]] as $row) {
                $private = ['targets', 'detail', 'reason', 'admin_id', 'actor_id', 'baseline', 'revision', 'views'];
                foreach ($private as $key) {
                    self::assertArrayNotHasKey($key, $row);
                }
                self::assertStringNotContainsString('Private', json_encode($row));
            }
            // A stopped restore preserves the unresolved check for the still-current publication.
            $db->update($this->table('bulk'), ['state' => 'blocked'], ['job_id = ?' => $job]);
            $restoreFailure = $this->audit($category, $job, $change, 'failed');
            self::assertSame([$restoreFailure], array_column($queue->page(1, 'audits')['items'], 'id'));
            // A newer native revision removes the old check without relabeling it as current superseded work.
            $this->change($category, 0);
            self::assertSame([], $queue->page(1, 'audits')['items']);
        } finally {
            if ($ownTransaction) {
                $db->rollBack();
            }
        }
    }

    public function testHealthAndDrainDistinguishRunningWorkersOverdueWorkAndResolvedHistory(): void
    {
        $this->resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $db = $this->resource->getConnection();
        $ownTransaction = !$db->getTransactionLevel();
        if ($ownTransaction) {
            $db->beginTransaction();
        }
        try {
            $index = $this->createStub(AuditIndex::class);
            $index->method('ready')->willReturn(true);
            $status = new OperationalStatus($this->resource, $index);
            $cron = $this->resource->getTableName('cron_schedule');
            $now = gmdate('Y-m-d H:i:s');
            $old = gmdate('Y-m-d H:i:s', time() - 1800);
            foreach (['bulk', 'campaigns', 'reconcile', 'audit'] as $worker) {
                $db->insert($cron, [
                    'job_code' => 'kramkit_merch_' . $worker, 'status' => 'success',
                    'scheduled_at' => $now, 'finished_at' => $worker === 'reconcile' ? $old : $now
                ]);
            }
            $last = (int)$db->lastInsertId($cron);
            self::assertTrue($status->read(false)['ok']);
            $db->update($cron, ['finished_at' => $old], ['schedule_id = ?' => $last]);
            self::assertFalse($status->read(false)['ok']);
            $db->update($cron, ['status' => 'running', 'finished_at' => null], ['schedule_id = ?' => $last]);
            self::assertFalse($status->read(true)['ok']);
            $db->update($cron, ['status' => 'success', 'finished_at' => $now], ['schedule_id = ?' => $last]);
            $category = $this->category();
            $job = $this->job($category, 'refreshing');
            $where = ['job_id = ?' => $job];
            self::assertFalse($status->read(true)['ok']);
            self::assertTrue($status->read(false)['ok']);
            $db->update($this->table('bulk'), ['updated_at' => $old], $where);
            $audit = $this->audit($category, $job, $this->change($category, $job), 'waiting');
            $db->update($this->table('audit'), ['due_at' => $old], ['audit_id = ?' => $audit]);
            $report = $status->read(false);
            self::assertFalse($report['ok']);
            self::assertSame(1, $report['stalledJobs']);
            self::assertSame(1, $report['overdueAudits']);
            $db->update($this->table('bulk'), ['state' => 'applied'], $where);
            self::assertFalse($status->read(true)['ok']);
            $db->update($this->table('audit'), ['due_at' => null, 'state' => 'review'], ['audit_id = ?' => $audit]);
            self::assertTrue($status->read(true)['ok']);
            self::assertTrue($status->read(false)['ok']);
        } finally {
            if ($ownTransaction) {
                $db->rollBack();
            }
        }
    }

    private function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_merch_' . $suffix);
    }

    private function category(int $parent = 2): int
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('catalog_category_entity');
        $path = (string)$db->fetchOne($db->select()->from($table, ['path'])->where('entity_id = ?', $parent));
        $db->insert($table, ['parent_id' => $parent, 'level' => substr_count($path, '/') + 1]);
        $id = (int)$db->lastInsertId($table);
        $db->update($table, ['path' => $path . '/' . $id], ['entity_id = ?' => $id]);
        return $id;
    }

    private function job(int $category, string $state, int $store = 1): int
    {
        $db = $this->resource->getConnection();
        $db->insert($this->table('bulk'), [
            'category_id' => $category, 'store_id' => $store, 'admin_id' => 1, 'actor_id' => 1,
            'reason' => 'Private reason', 'state' => $state, 'revision' => str_repeat('a', 64),
            'baseline' => str_repeat('b', 64), 'total' => 100, 'writes' => 10,
            'targets' => '{"Private":1}', 'detail' => 'Private diagnostic'
        ]);
        return (int)$db->lastInsertId($this->table('bulk'));
    }

    private function change(int $category, int $job): int
    {
        $db = $this->resource->getConnection();
        $db->insert($this->table('change'), [
            'category_id' => $category, 'store_id' => 1, 'admin_id' => 1, 'bulk_id' => $job ?: null,
            'settings' => '{}', 'before_positions' => '{}', 'after_positions' => '{}'
        ]);
        return (int)$db->lastInsertId($this->table('change'));
    }

    private function audit(int $category, int $job, int $change, string $state, int $issue = 1): int
    {
        $db = $this->resource->getConnection();
        $db->insert($this->table('audit'), [
            'category_id' => $category, 'store_id' => 1, 'actor_id' => 1, 'job_id' => $job,
            'change_id' => $change, 'operation' => 'apply', 'state' => $state, 'issue' => $issue,
            'total' => 100, 'checked' => 50, 'detail' => 'Private diagnostic', 'views' => '[]'
        ]);
        return (int)$db->lastInsertId($this->table('audit'));
    }
}
