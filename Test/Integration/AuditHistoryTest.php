<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Integration;

use KramKit\CategoryMerchandising\Model\AuditHistory;
use KramKit\CategoryMerchandising\Model\BulkStorage;
use KramKit\CategoryMerchandising\Model\Catalog;
use KramKit\CategoryMerchandising\Model\RuleReview;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

#[DbIsolation]
class AuditHistoryTest extends TestCase
{
    public function testRetryKeepsIssuesAndScopesHistoryWithoutJobPayloads(): void
    {
        $manager = Bootstrap::getObjectManager();
        $bulk = $manager->get(BulkStorage::class);
        $resource = $manager->get(ResourceConnection::class);
        $rules = $manager->get(RuleStorage::class);
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('read')->willReturn([]);
        $history = new AuditHistory($resource, $rules, $catalog);
        $db = $resource->getConnection();
        $categories = $resource->getTableName('catalog_category_entity');
        $ownTransaction = !$db->getTransactionLevel();
        if ($ownTransaction) {
            $db->beginTransaction();
        }
        try {
            $db->insert($categories, ['parent_id' => 2, 'level' => 2]);
            $category = (int)$db->lastInsertId($categories);
            $scopes = $manager->get(RuleReview::class);
            $scope = $scopes->selection($category, 1);
            $job = $bulk->create($scope, [
                'products' => [['id' => 81, 'position' => 5]], 'targets' => [81 => 1],
                'revision' => str_repeat('a', 64), 'baseline' => str_repeat('b', 64)
            ], 7, 'Private reason');
            $bulk->update($job, 'queued', ['state' => 'refreshing', 'change_id' => 1]);
            $bulk->finish($job, 'refreshing', ['state' => 'applied']);
            $initial = $history->page($scope, false, 0, false)['items'];
            self::assertCount(1, $initial);
            self::assertSame('queued', $initial[0]['state']);
            self::assertFalse($initial[0]['canRecheck']);
            self::assertSame([], $history->page($scope, true, 0, false)['items']);
            $entry = $history->entry($initial[0]['id']);
            $result = ['state' => 'waiting', 'detail' => 'Indexing'];
            $history->finish($entry, $result);
            $history->finish($entry, $result);
            $waiting = $history->entry($initial[0]['id']);
            self::assertSame('waiting', $waiting['state']);
            self::assertNotNull($waiting['due_at']);
            $history->finish($waiting, ['state' => 'review', 'detail' => 'Check search']);
            $history->finish($waiting, $result);
            $issues = $history->page($scope, true, 0, false)['items'];
            self::assertSame(['review', 'waiting'], array_column($issues, 'state'));
            self::assertSame([2, 1], array_column($issues, 'attempt'));
            self::assertNull($history->entry($initial[0]['id'])['due_at']);
            self::assertSame([], $history->page($scopes->selection($category, 2), false, 0, false)['items']);
            foreach (['actor_id', 'baseline', 'reason', 'targets', 'revision', 'due_at'] as $key) {
                self::assertArrayNotHasKey($key, $issues[0]);
            }
            $record = $bulk->job($scope, $job);
            for ($i = 0; $i < 20; ++$i) {
                $history->capture($record, 'attention', 'refreshing');
            }
            $page = $history->page($scope, true, 0, false);
            self::assertCount(20, $page['items']);
            self::assertSame($page['items'][19]['id'], $page['next']);
            $tail = $history->page($scope, true, $page['next'], false);
            self::assertSame($issues, $tail['items']);
            self::assertSame(0, $tail['next']);
        } finally {
            if ($ownTransaction) {
                $db->rollBack();
            }
        }
    }
}
