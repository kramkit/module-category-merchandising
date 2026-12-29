<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\InventorySalesApi\Model\GetStockItemsDataInterface;

/**
 * Check the underlying options of configurable products without requiring child catalog visibility.
 */
class VariantAvailability
{
    private const LINK_LIMIT = 2000;

    /**
     * @param ResourceConnection $resource
     * @param CollectionFactory $products
     * @param GetStockItemsDataInterface $stockItems
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CollectionFactory $products,
        private readonly GetStockItemsDataInterface $stockItems
    ) {
    }

    /**
     * Identify disabled, unassigned and unavailable children in this view and stock.
     *
     * @param array $parents
     * @param int $store
     * @param int $website
     * @param int $stock
     */
    public function inspect(array $parents, int $store, int $website, int $stock): array
    {
        if (!$parents) {
            return ['missing' => [], 'limited' => false];
        }
        $db = $this->resource->getConnection();
        $links = $db->fetchAll(
            $db->select()->from(
                ['link' => $this->resource->getTableName('catalog_product_super_link')],
                ['parent_id', 'product_id']
            )->joinInner(
                ['child' => $this->resource->getTableName('catalog_product_entity')],
                'child.entity_id = link.product_id',
                ['sku']
            )->where('link.parent_id IN (?)', $parents)->order(['link.parent_id', 'link.product_id'])
                ->limit(self::LINK_LIMIT + 1)
        );
        $limited = count($links) > self::LINK_LIMIT;
        $links = array_slice($links, 0, self::LINK_LIMIT);
        if (!$links) {
            return ['missing' => [], 'limited' => false, 'totals' => []];
        }
        $enabled = $this->products->create()->setStoreId($store)->addWebsiteFilter($website)
            ->addIdFilter(array_column($links, 'product_id'))->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->getItems();
        $items = $this->stockItems->execute(array_unique(array_column($links, 'sku')), $stock);
        $missing = [];
        foreach ($links as $link) {
            $sku = (string)$link['sku'];
            if (!isset($enabled[$link['product_id']]) || empty($items[$sku][GetStockItemsDataInterface::IS_SALABLE])) {
                $missing[(int)$link['parent_id']][] = $sku;
            }
        }
        return [
            'missing' => $missing,
            'limited' => $limited,
            'totals' => array_count_values(array_column($links, 'parent_id'))
        ];
    }
}
