<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Integration;

use KramKit\CategoryMerchandising\Model\RuleReview;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Check real native link identities and revisions against isolated Open Source tables.
 */
#[DbIsolation]
class RuleStorageTest extends TestCase
{
    public function testNativeLinkDiffAndRevisionAreRecordedTogether(): void
    {
        $manager = Bootstrap::getObjectManager();
        $storage = $manager->get(RuleStorage::class);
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
            $ids = [];
            foreach (['manual', 'former', 'new'] as $label) {
                $db->insert($products, ['sku' => 'rule-test-' . $category . '-' . $label]);
                $ids[] = (int)$db->lastInsertId($products);
            }
            [$manual, $former, $new] = $ids;
            $db->insertMultiple($links, [
                ['category_id' => $category, 'product_id' => $manual, 'position' => 0],
                ['category_id' => $category, 'product_id' => $former, 'position' => 50]
            ]);
            $selection = $manager->get(RuleReview::class)->selection($category, 1);
            $before = array_replace($storage->head($category), $storage->links($category, true));
            $before['owned'] = [$former];
            $next = $before;
            $next['owned'] = [$new];
            $next['positions'] = [$new => 1, $manual => 2];
            $plan = [
                'before' => $before, 'next' => $next, 'revision' => str_repeat('a', 64),
                'path' => [1, 2, $category], 'counts' => ['added' => 1, 'removed' => 1, 'moved' => 1]
            ];
            $result = $storage->transaction(
                $category,
                null,
                static fn (): array => $storage->record($selection, $plan, 11, 'apply')
            );

            $head = $storage->head($category);
            $last = $storage->last($category);
            self::assertEqualsCanonicalizing($ids, $result['ids']);
            self::assertSame($next['positions'], $storage->links($category, false)['positions']);
            self::assertSame(1, $head['version']);
            self::assertSame(11, $head['owner']);
            self::assertSame([$new], $head['owned']);
            self::assertSame($before['links'][$manual], $head['links'][$manual]);
            self::assertArrayNotHasKey($former, $head['links']);
            self::assertSame($result['changeId'], (int)$last['change_id']);
            self::assertSame($before, json_decode($last['rule_before'], true, 12, JSON_THROW_ON_ERROR));
        } finally {
            if ($ownTransaction) {
                $db->rollBack();
            }
        }
    }
}
