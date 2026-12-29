<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Media\Config;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\InventorySalesApi\Api\Data\SalesChannelInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\InventorySalesApi\Model\GetStockItemsDataInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Load direct assignments independently of the preview website and its storefront filters.
 */
class Catalog
{
    /**
     * Read category assignments and website-specific stock from Magento.
     *
     * @param ResourceConnection $resource
     * @param StoreManagerInterface $stores
     * @param CategoryRepositoryInterface $categories
     * @param CollectionFactory $products
     * @param StockResolverInterface $stockResolver
     * @param GetStockItemsDataInterface $stockItems
     * @param Config $media
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly CategoryRepositoryInterface $categories,
        private readonly CollectionFactory $products,
        private readonly StockResolverInterface $stockResolver,
        private readonly GetStockItemsDataInterface $stockItems,
        private readonly Config $media
    ) {
    }

    /**
     * Validate category scope and load enough context to explain listing differences.
     *
     * @param Selection $selection
     * @param array $positions
     * @param array $attributes Additional product facts for category rules
     * @param bool $includeImages Load media only for product cards
     */
    public function read(
        Selection $selection,
        array $positions,
        array $attributes = [],
        bool $includeImages = true
    ): array {
        $store = $this->stores->getStore($selection->storeId);
        $category = $this->categories->get($selection->categoryId, $selection->storeId);
        $path = array_map('intval', explode('/', (string)$category->getPath()));
        if (!$store->isActive() || !in_array((int)$store->getRootCategoryId(), $path, true)
            || (int)$store->getRootCategoryId() === $selection->categoryId) {
            throw new LocalizedException(__('Choose a category below the active store view’s root.'));
        }

        $website = $this->stores->getWebsite((int)$store->getWebsiteId());
        $stock = $this->stockResolver->execute(SalesChannelInterface::TYPE_WEBSITE, $website->getCode());
        return [
            'websiteId' => (int)$website->getId(),
            'website' => (string)$website->getName(),
            'stockId' => (int)$stock->getStockId(),
            'storeId' => $selection->storeId,
            'name' => (string)$category->getName(),
            'path' => $path,
            'active' => (bool)$category->getIsActive(),
            'anchor' => (bool)$category->getIsAnchor(),
            'sort' => (string)$category->getDefaultSortBy(),
            'store' => (string)$store->getName(),
            'products' => $positions
                ? $this->readProducts(
                    $selection,
                    (int)$website->getId(),
                    (int)$stock->getStockId(),
                    $positions,
                    $attributes,
                    $includeImages
                )
                : []
        ];
    }

    /**
     * Read store-scoped values as a single projection, including products excluded from this view.
     *
     * @param Selection $selection
     * @param int $websiteId
     * @param int $stockId
     * @param array $positions
     * @param array $attributes
     * @param bool $includeImages
     */
    private function readProducts(
        Selection $selection,
        int $websiteId,
        int $stockId,
        array $positions,
        array $attributes,
        bool $includeImages
    ): array {
        $ids = array_keys($positions);
        $db = $this->resource->getConnection();
        $assigned = array_flip($db->fetchCol(
            $db->select()->from($this->resource->getTableName('catalog_product_website'), ['product_id'])
                ->where('website_id = ?', $websiteId)->where('product_id IN (?)', $ids)
        ));
        $fields = array_merge(['name', 'status', 'visibility'], $attributes);
        if ($includeImages) {
            $fields[] = 'thumbnail';
        }
        $extra = array_flip($attributes);
        $collection = $this->products->create()->setStoreId($selection->storeId)
            ->addIdFilter($ids)->addAttributeToSelect($fields, 'left');
        $items = array_column($collection->getData(), null, 'entity_id');
        if (count($items) !== count($ids)) {
            throw new LocalizedException(__('Some linked products could not be loaded. Check the category and retry.'));
        }
        $skus = array_column($items, 'sku');
        $stockRows = $this->stockItems->execute($skus, $stockId) ?? [];
        $rows = [];
        foreach ($positions as $id => $position) {
            $item = $items[$id];
            $sku = (string)$item['sku'];
            $file = (string)($item['thumbnail'] ?? '');
            $salable = $stockRows[$sku][GetStockItemsDataInterface::IS_SALABLE] ?? null;
            $status = match (true) {
                !isset($assigned[$id]) => 'website',
                (int)$item['status'] !== Status::STATUS_ENABLED => 'disabled',
                !in_array((int)$item['visibility'], [
                    Visibility::VISIBILITY_IN_CATALOG, Visibility::VISIBILITY_BOTH
                ], true) => 'hidden',
                $salable === null => 'unknown',
                !$salable => 'unsalable',
                default => 'available'
            };
            $rows[] = [
                'id' => $id,
                'position' => $position,
                'sku' => $sku,
                'type' => (string)$item['type_id'],
                'name' => (string)$item['name'],
                'created_at' => (string)$item['created_at'],
                'image' => $file && $file !== 'no_selection' ? $this->media->getMediaUrl($file) : '',
                'available' => $status === 'available',
                'status' => $status
            ] + array_intersect_key($item, $extra);
        }
        return $rows;
    }
}
