<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Integration;

use KramKit\CategoryMerchandising\Model\BulkStorage;
use KramKit\CategoryMerchandising\Model\RuleReview;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

#[DbIsolation]
class BulkStorageTest extends TestCase
{
    public function testAtomicChangeAndRestorePreserveLinkIdsAndOriginalTies(): void
    {
        $manager = Bootstrap::getObjectManager();
        $bulk = $manager->get(BulkStorage::class);
        $rules = $manager->get(RuleStorage::class);
        $resource = $manager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $categories = $resource->getTableName('catalog_category_entity');
        $products = $resource->getTableName('catalog_product_entity');
        $links = $resource->getTableName('catalog_category_product');
        $ownTransaction = !$db->getTransactionLevel();
        if ($ownTransaction) {
            $db->beginTransaction();
        }
        try {
            $db->insert($categories, ['parent_id' => 2, 'level' => 2]);
            $category = (int)$db->lastInsertId($categories);
            $scope = $manager->get(RuleReview::class)->selection($category, 1);
            $rows = [];
            foreach ([0, 10, 10] as $offset => $position) {
                $db->insert($products, ['sku' => 'bulk-' . $category . '-' . $offset]);
                $id = (int)$db->lastInsertId($products);
                $db->insert($links, ['category_id' => $category, 'product_id' => $id, 'position' => $position]);
                $rows[] = ['id' => $id, 'position' => $position];
            }
            $base = $rules->links($category, true);
            $after = array_combine(array_reverse(array_column($rows, 'id')), [1, 2, 3]);
            $jobId = $bulk->create($scope, [
                'products' => $rows, 'targets' => $after, 'revision' => str_repeat('a', 64),
                'baseline' => str_repeat('b', 64)
            ], 7, 'Seasonal order');
            $job = $bulk->job($scope, $jobId);
            self::assertSame('queued', $job['state']);
            self::assertArrayNotHasKey('targets', $bulk->recent($scope, 0)[0]);
            $change = $bulk->publish($job, $base['positions'], $after);
            self::assertSame($after, $rules->links($category, true)['positions']);
            self::assertSame($change, (int)$rules->last($category)['change_id']);
            $bulk->update($jobId, 'queued', ['state' => 'restoring', 'change_id' => $change]);
            $restore = $bulk->job($scope, $jobId);
            self::assertSame($base['positions'], $bulk->original($restore));
            $restored = $bulk->publish($restore, $after, $bulk->original($restore));
            self::assertGreaterThan($change, $restored);
            self::assertSame($base, $rules->links($category, true));
            self::assertSame($change, (int)$rules->last($category)['undo_of']);
            $this->expectException(LocalizedException::class);
            $bulk->update($jobId, 'queued', ['state' => 'cancelled']);
        } finally {
            if ($ownTransaction) {
                $db->rollBack();
            }
        }
    }
}
