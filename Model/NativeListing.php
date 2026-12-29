<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Indexer\Category\Product\TableMaintainer;
use Magento\Catalog\Model\Layer\CategoryFactory;
use Magento\CatalogSearch\Model\ResourceModel\Fulltext\Collection;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Observe Magento's category search order under the selected store with guest prices.
 */
class NativeListing
{
    /**
     * @param StoreManagerInterface $stores
     * @param CategoryRepositoryInterface $categories
     * @param CategoryFactory $layers
     * @param TableMaintainer $tables
     * @param ResourceConnection $resource
     * @param IndexerRegistry $indexers
     * @param ScopeConfigInterface $config
     * @param Manager $modules
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly CategoryRepositoryInterface $categories,
        private readonly CategoryFactory $layers,
        private readonly TableMaintainer $tables,
        private readonly ResourceConnection $resource,
        private readonly IndexerRegistry $indexers,
        private readonly ScopeConfigInterface $config,
        private readonly Manager $modules
    ) {
    }

    /**
     * Limit the native query and restore the original Admin store even if the search service fails.
     *
     * @param int $categoryId
     * @param int $storeId
     * @param string $sort
     */
    public function read(int $categoryId, int $storeId, string $sort): array
    {
        return $this->observe($categoryId, $storeId, $sort, false);
    }

    /**
     * Audit only the first guest page. The separate direct index check covers all assignments.
     *
     * @param int $categoryId
     * @param int $storeId
     */
    public function sample(int $categoryId, int $storeId): array
    {
        return $this->observe($categoryId, $storeId, 'position', true);
    }

    /**
     * Load product details and positions for the requested observation only.
     *
     * @param int $categoryId
     * @param int $storeId
     * @param string $sort
     * @param bool $sample
     */
    private function observe(int $categoryId, int $storeId, string $sort, bool $sample): array
    {
        $previous = $this->stores->getStore();
        $store = $this->stores->getStore($storeId);
        try {
            $this->stores->setCurrentStore($store);
            $category = $this->categories->get($categoryId, $storeId);
            $layer = $this->layers->create();
            $layer->setCurrentCategory($category);
            $collection = $layer->getProductCollection();
            $issues = $this->checkProvider($storeId, $collection instanceof Collection);
            if (!$category->getIsActive() || $category->getDisplayMode() === 'PAGE') {
                $issues[] = 'inactive';
            }
            $collection->setStoreId($storeId)->addAttributeToSelect('name')
                ->addPriceData(0, (int)$store->getWebsiteId())
                ->setCurPage(1)->setPageSize($sample ? 12 : Planner::LIMIT + 1)->addAttributeToSort($sort, 'asc');
            $items = $collection->getItems();
            if (!$sample && (count($items) > Planner::LIMIT || $collection->getSize() > Planner::LIMIT)) {
                $issues[] = 'limited';
            }
            $db = $this->resource->getConnection();
            $query = $db->select()->from($this->tables->getMainTable($storeId), ['product_id', 'position'])
                ->where('category_id = ?', $categoryId);
            // Hidden index rows must not displace an observed product from the position lookup.
            $positions = $items ? $db->fetchPairs(
                $query->where('product_id IN (?)', array_keys($items))->limit($sample ? 12 : Planner::LIMIT + 1)
            ) : [];
            $rows = [];
            foreach ($items as $item) {
                $id = (int)$item->getId();
                if (!isset($positions[$id])) {
                    $issues[] = 'stale';
                }
                $rows[] = [
                    'id' => $id,
                    'sku' => (string)$item->getSku(),
                    'name' => (string)$item->getName(),
                    'position' => (int)($positions[$id] ?? 0)
                ];
            }
            if ($sort === 'position') {
                $ordered = array_column($rows, 'position');
                $sorted = $ordered;
                sort($sorted, SORT_NUMERIC);
                if ($ordered !== $sorted) {
                    $issues[] = 'stale';
                }
            }
            return ['items' => $rows, 'issues' => array_values(array_unique($issues))];
        } finally {
            $this->stores->setCurrentStore($previous);
        }
    }

    /**
     * Identify invalid indexes and providers that can override the native order.
     *
     * @param int $storeId
     * @param bool $native
     */
    private function checkProvider(int $storeId, bool $native): array
    {
        $issues = [];
        $engine = $this->config->getValue('catalog/search/engine', ScopeInterface::SCOPE_STORE, $storeId);
        if (!$native || !in_array($engine, ['opensearch', 'elasticsearch8'], true)
            || $this->modules->isEnabled('Magento_LiveSearchProductListing')
            || $this->config->isSetFlag('kramkit_merch/listing/external', ScopeInterface::SCOPE_STORE, $storeId)
        ) {
            $issues[] = 'provider';
        }
        $indexes = ['catalog_category_product', 'catalog_product_category', 'catalogsearch_fulltext', 'inventory'];
        foreach ($indexes as $id) {
            if (!$this->indexers->get($id)->isValid()) {
                $issues[] = 'stale';
                break;
            }
        }
        return $issues;
    }
}
