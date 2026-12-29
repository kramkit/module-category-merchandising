<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Framework\DB\Helper;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Search the selected store's category tree using store-scoped EAV values.
 */
class CategorySearch
{
    public const PAGE_SIZE = 25;

    /**
     * @param StoreManagerInterface $stores
     * @param CollectionFactory $categories
     * @param Helper $databaseHelper
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly CollectionFactory $categories,
        private readonly Helper $databaseHelper
    ) {
    }

    /**
     * Browse direct children or search descendants using an ID cursor.
     *
     * @param int $storeId
     * @param int $parentId
     * @param string $query
     * @param int $after
     * @return array
     * @throws LocalizedException
     */
    public function search(int $storeId, int $parentId, string $query, int $after): array
    {
        $store = $this->stores->getStore($storeId);
        if ($storeId < 1 || !$store->isActive() || mb_strlen($query) > 100 || $parentId < 0 || $after < 0) {
            throw new LocalizedException(__('Choose an active store view and a valid category search.'));
        }

        $rootId = (int)$store->getRootCategoryId();
        $root = $this->category($storeId, $rootId);
        $parent = $parentId && $parentId !== $rootId ? $this->category($storeId, $parentId) : $root;
        $rootPath = (string)$root->getPath();
        $parentPath = (string)$parent->getPath();
        if ($parentPath !== $rootPath && !str_starts_with($parentPath, $rootPath . '/')) {
            throw new LocalizedException(__('Choose a category within the selected store view.'));
        }

        $items = $this->categories->create()->setStoreId($storeId)->addAttributeToSelect('name')
            ->addFieldToFilter('path', ['like' => $parentPath . '/%'])
            ->addFieldToFilter('entity_id', ['gt' => $after])
            ->setOrder('entity_id', 'ASC')->setPageSize(self::PAGE_SIZE + 1);

        if ($query === '') {
            $items->addFieldToFilter('parent_id', (int)$parent->getId());
        } else {
            $like = $this->databaseHelper->escapeLikeValue($query, ['position' => 'any']);
            $filters = [['attribute' => 'name', 'like' => $like]];
            if (ctype_digit($query)) {
                $filters[] = ['attribute' => 'entity_id', 'like' => $like];
            }
            $items->addAttributeToFilter($filters);
        }

        $rows = array_values($items->getItems());
        $more = count($rows) > self::PAGE_SIZE;
        if ($more) {
            array_pop($rows);
        }

        $names = [$rootId => (string)$root->getName()];
        $ancestorIds = [];
        foreach ($rows as $row) {
            $path = explode('/', (string)$row->getPath());
            $rootIndex = array_search((string)$rootId, $path, true);
            if ($rootIndex !== false) {
                foreach (array_slice($path, $rootIndex + 1, -1) as $id) {
                    $ancestorIds[(int)$id] = (int)$id;
                }
            }
        }
        if ($ancestorIds) {
            $ancestors = $this->categories->create()->setStoreId($storeId)
                ->addIdFilter($ancestorIds)->addAttributeToSelect('name');
            foreach ($ancestors as $ancestor) {
                $names[(int)$ancestor->getId()] = (string)$ancestor->getName();
            }
        }

        $results = [];
        foreach ($rows as $row) {
            $path = explode('/', (string)$row->getPath());
            $rootIndex = array_search((string)$rootId, $path, true);
            $breadcrumbs = [];
            $ancestors = [];
            if ($rootIndex !== false) {
                foreach (array_slice($path, $rootIndex, -1) as $id) {
                    $name = $names[(int)$id] ?? '#' . $id;
                    $breadcrumbs[] = $name;
                    $ancestors[] = ['id' => (int)$id, 'name' => $name];
                }
            }
            $results[] = [
                'id' => (int)$row->getId(),
                'name' => (string)$row->getName(),
                'path' => implode(' / ', $breadcrumbs),
                'ancestors' => $ancestors,
                'hasChildren' => (int)$row->getChildrenCount() > 0
            ];
        }

        return [
            'items' => $results,
            'more' => $more,
            'next' => $more ? (int)end($results)['id'] : 0,
            'root' => ['id' => $rootId, 'name' => (string)$root->getName()]
        ];
    }

    /**
     * Load a single category in the requested store scope.
     *
     * @param int $storeId
     * @param int $id
     * @return \Magento\Catalog\Model\Category
     * @throws LocalizedException
     */
    private function category(int $storeId, int $id): \Magento\Catalog\Model\Category
    {
        $category = $this->categories->create()->setStoreId($storeId)
            ->addIdFilter($id)->addAttributeToSelect('name')->setPageSize(1)->getFirstItem();
        if (!$category->getId()) {
            throw new LocalizedException(__('The selected category could not be found.'));
        }
        return $category;
    }
}
