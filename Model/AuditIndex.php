<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Catalog\Model\Indexer\Category\Product\TableMaintainer;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Eav\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\InventoryIndexer\Model\StockIndexTableNameResolverInterface;
use Magento\InventorySalesApi\Model\GetStockItemsDataInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Check complete direct index coverage in SQL and observe the live guest collection separately.
 */
class AuditIndex
{
    private const INDEXERS = [
        'catalog_category_product', 'catalog_product_category', 'catalogsearch_fulltext',
        'catalog_product_price', 'cataloginventory_stock', 'inventory'
    ];

    /**
     * @param ResourceConnection $resource
     * @param TableMaintainer $tables
     * @param Config $attributes
     * @param IndexerRegistry $indexers
     * @param ScopeConfigInterface $config
     * @param StockIndexTableNameResolverInterface $stocks
     * @param GetStockItemsDataInterface $stockItems
     * @param NativeListing $listing
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly TableMaintainer $tables,
        private readonly Config $attributes,
        private readonly IndexerRegistry $indexers,
        private readonly ScopeConfigInterface $config,
        private readonly StockIndexTableNameResolverInterface $stocks,
        private readonly GetStockItemsDataInterface $stockItems,
        private readonly NativeListing $listing
    ) {
    }

    /**
     * Do not read the whole catalog while a relevant materialized view is behind.
     *
     * Read fresh state rather than relying on the per-process indexer cache.
     */
    public function ready(): bool
    {
        $db = $this->resource->getConnection();
        $states = $db->fetchAll($db->select()->from(
            ['i' => $this->resource->getTableName('indexer_state')],
            ['indexer_id', 'index_status' => 'status']
        )->joinLeft(
            ['v' => $this->resource->getTableName('mview_state')],
            'i.indexer_id = v.view_id',
            ['mode', 'status', 'version_id']
        )->where('i.indexer_id IN (?)', self::INDEXERS));
        if (count($states) !== count(self::INDEXERS)) {
            return false;
        }
        foreach ($states as $row) {
            if ($row['index_status'] !== 'valid' || !in_array($row['mode'], ['enabled', 'disabled'], true)) {
                return false;
            }
            if ($row['mode'] === 'enabled') {
                $view = $this->indexers->get($row['indexer_id'])->getView();
                if ($row['status'] !== 'idle' || (int)$row['version_id'] < (int)$view->getChangelog()->getVersion()) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * A single missing, extra, misplaced or incorrectly scoped direct index row prevents a pass.
     *
     * @param int $category
     * @param array $context
     * @param array $coverage
     */
    private function observe(int $category, array $context, array $coverage): array
    {
        $store = (int)$context['storeId'];
        $result = ['store' => $context['store'], 'indexed' => 0, 'observed' => 0];
        if (!$context['active'] || ($context['sort'] && $context['sort'] !== 'position')) {
            return $result + ['state' => 'review', 'detail' => (string)__('Check category visibility and sorting.')];
        }
        $table = $this->tables->getMainTable($store);
        $result['indexed'] = $coverage['indexed'];
        if (!$coverage['matches']) {
            return $result + [
                'state' => 'waiting',
                'detail' => (string)__('Direct links differ from the category index. Check category indexing.')
            ];
        }
        $sample = $this->listing->sample($category, $store);
        $result['observed'] = count($sample['items']);
        if (array_intersect($sample['issues'], ['provider', 'inactive', 'limited'])) {
            return $result + [
                'state' => 'review', 'detail' => (string)__('Review the category display mode and listing provider.')
            ];
        }
        if ($sample['issues'] || !$this->matches($category, $context, $table, $sample['items'])) {
            return $result + [
                'state' => 'waiting',
                'detail' => (string)__('Check guest visibility, inventory, prices and search order.')
            ];
        }
        return $result + ['state' => 'passed', 'detail' => (string)__('Index and guest sample matched.')];
    }

    /**
     * Share link and default attribute reads only within the same website. Bound the SQL join count.
     *
     * @param int $category
     * @param array $contexts
     */
    public function inspect(int $category, array $contexts): array
    {
        $groups = [];
        foreach ($contexts as $context) {
            $groups[(int)$context['websiteId']][(int)$context['storeId']] = $context;
        }
        $views = [];
        foreach ($groups as $website => $stores) {
            foreach (array_chunk($stores, 4, true) as $batch) {
                $coverage = $this->coverage($category, $website, array_keys($batch));
                foreach ($batch as $store => $context) {
                    $views[] = $this->observe($category, $context, $coverage[$store]);
                }
            }
        }
        return $views;
    }

    /**
     * Compare counts, identities, visibility and positions in one SQL snapshot per batch.
     *
     * The override probe is part of that same statement. A store-specific value forces
     * the full scoped comparison, even if it was inserted just before the select.
     *
     * @param int $category
     * @param int $website
     * @param int[] $stores
     * @param bool $scoped
     */
    private function coverage(int $category, int $website, array $stores, bool $scoped = false): array
    {
        $db = $this->resource->getConnection();
        $attributes = $this->resource->getTableName('catalog_product_entity_int');
        $query = $db->select()->from(['l' => $this->resource->getTableName('catalog_category_product')], [])
            ->joinInner(
                ['w' => $this->resource->getTableName('catalog_product_website')],
                'w.product_id = l.product_id',
                []
            )->where('l.category_id = ?', $category)->where('w.website_id = ?', $website);
        $ids = [];
        foreach (['status' => 's', 'visibility' => 'v'] as $code => $alias) {
            $id = (int)$this->attributes->getAttribute(Product::ENTITY, $code)->getId();
            $ids[$alias] = $id;
            $query->joinInner(
                [$alias => $attributes],
                "$alias.entity_id = l.product_id AND $alias.attribute_id = $id AND $alias.store_id = 0",
                []
            );
        }
        if (!$scoped) {
            $overrides = $db->select()->from($attributes, [new \Zend_Db_Expr('1')])
                ->where('attribute_id IN (?)', array_values($ids))->where('store_id IN (?)', $stores);
            // A false condition skips the expensive joins when scoped values exist.
            $query->where("NOT EXISTS ($overrides)")->where('s.value = 1')->where('v.value IN (?)', [2, 3, 4])
                ->columns(['shared' => new \Zend_Db_Expr('COUNT(*)')]);
        }
        foreach ($stores as $store) {
            $table = $this->tables->getMainTable($store);
            $values = ['s' => 's.value', 'v' => 'v.value'];
            if ($scoped) {
                foreach ($ids as $alias => $id) {
                    $name = $alias . $store;
                    $query->joinLeft(
                        [$name => $attributes],
                        "$name.entity_id = l.product_id AND $name.attribute_id = $id AND $name.store_id = $store",
                        []
                    );
                    $values[$alias] = "COALESCE($name.value, $alias.value)";
                }
            }
            $index = 'i' . $store;
            $query->joinLeft([$index => $table], "$index.product_id = l.product_id"
                . " AND $index.category_id = l.category_id AND $index.store_id = $store AND $index.is_parent = 1", []);
            $eligible = $scoped ? "{$values['s']} = 1 AND {$values['v']} IN (2, 3, 4)" : '1';
            $match = "$index.position = l.position AND $index.visibility = {$values['v']}";
            $count = $db->select()->from($table, [new \Zend_Db_Expr('COUNT(*)')])
                ->where('category_id = ?', $category)->where('store_id = ?', $store)->where('is_parent = 1');
            $query->columns([
                'indexed' . $store => new \Zend_Db_Expr("($count)"),
                'expected' . $store => new \Zend_Db_Expr("COUNT(CASE WHEN $eligible THEN 1 END)"),
                'matched' . $store => new \Zend_Db_Expr("COUNT(CASE WHEN $eligible AND $match THEN 1 END)")
            ]);
        }
        $counts = $db->fetchRow($query);
        if (!$scoped && !(int)$counts['shared']) {
            return $this->coverage($category, $website, $stores, true);
        }
        $coverage = [];
        foreach ($stores as $store) {
            $indexed = (int)$counts['indexed' . $store];
            $coverage[$store] = [
                'indexed' => $indexed,
                'matches' => $indexed === (int)$counts['expected' . $store]
                    && $indexed === (int)$counts['matched' . $store]
            ];
        }
        return $coverage;
    }

    /**
     * Compare each observed position, allowing Magento to break exact ties. Never accept an empty sample.
     *
     * @param int $category
     * @param array $context
     * @param string $table
     * @param array $items
     */
    private function matches(int $category, array $context, string $table, array $items): bool
    {
        if (!$items || count($items) !== count(array_unique(array_column($items, 'id')))) {
            return false;
        }
        $db = $this->resource->getConnection();
        $query = $db->select()->from(['i' => $table], ['product_id', 'position'])
            ->where('i.category_id = ?', $category)->where('i.store_id = ?', (int)$context['storeId'])
            ->where('i.visibility IN (?)', [Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH])
            ->order(['i.position ASC', 'i.product_id ASC'])->limit(12);
        $expected = $db->fetchPairs($query);
        if (!$this->config->isSetFlag(
            'cataloginventory/options/show_out_of_stock',
            ScopeInterface::SCOPE_STORE,
            $context['storeId']
        )) {
            $skus = array_column($items, 'sku');
            $stock = $this->stockItems->execute($skus, $context['stockId']) ?? [];
            foreach ($skus as $sku) {
                if (empty($stock[$sku][GetStockItemsDataInterface::IS_SALABLE])) {
                    return false;
                }
            }
            if (array_keys($expected) !== array_column($items, 'id')) {
                // Only join the whole stock index when a stock exclusion or position tie is possible.
                $query->joinInner(
                    ['p' => $this->resource->getTableName('catalog_product_entity')],
                    'p.entity_id = i.product_id',
                    []
                )->joinInner(
                    ['stock' => $this->stocks->execute($context['stockId'])],
                    'stock.sku = p.sku AND stock.is_salable = 1',
                    []
                );
                $expected = $db->fetchPairs($query);
            }
        }
        return array_values(array_map('intval', $expected)) === array_column($items, 'position');
    }
}
