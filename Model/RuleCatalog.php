<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Eav\Model\Config;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Load direct assignments and source candidates together, in the evaluation store's context.
 */
class RuleCatalog
{
    private const OPTIONS = ['manufacturer', 'color', 'size'];

    /**
     * @param Catalog $catalog
     * @param VariantAvailability $variants
     * @param StoreManagerInterface $stores
     * @param Config $attributes
     * @param CollectionFactory $categories
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly VariantAvailability $variants,
        private readonly StoreManagerInterface $stores,
        private readonly Config $attributes,
        private readonly CollectionFactory $categories
    ) {
    }

    /**
     * List only categories below the store root and supported single-select options.
     *
     * @param Selection $selection
     */
    public function options(Selection $selection): array
    {
        $view = $this->catalog->read($selection, []);
        $root = (int)$this->stores->getStore($selection->storeId)->getRootCategoryId();
        $rootPath = array_slice($view['path'], 0, array_search($root, $view['path'], true) + 1);
        $list = $this->categories->create()->setStoreId($selection->storeId)->addAttributeToSelect('name')
            ->addFieldToFilter('path', ['like' => implode('/', $rootPath) . '/%'])
            ->addFieldToFilter('entity_id', ['neq' => $selection->categoryId])
            ->setOrder('entity_id', 'ASC')->setPageSize(100);
        $sourceOptions = [];
        foreach ($list as $category) {
            $sourceOptions[] = ['id' => (int)$category->getId(), 'name' => (string)$category->getName()];
        }
        $attributes = [];
        foreach (self::OPTIONS as $code) {
            $attributes[$code] = $this->optionsFor($code, $selection->storeId);
        }
        return compact('sourceOptions', 'attributes');
    }

    /**
     * Resolve the supported option IDs and labels in the requested store.
     *
     * @param string $code
     * @param int $storeId
     */
    private function optionsFor(string $code, int $storeId): array
    {
        $attribute = clone $this->attributes->getAttribute(Product::ENTITY, $code);
        if (!$attribute->getId() || $attribute->getFrontendInput() !== 'select') {
            return [];
        }
        $attribute->setStoreId($storeId);
        $options = [];
        foreach ($attribute->getSource()->getAllOptions(false) as $option) {
            if (is_scalar($option['value']) && (string)$option['value'] !== '') {
                $options[] = ['value' => (string)$option['value'], 'label' => (string)$option['label']];
            }
        }
        return $options;
    }

    /**
     * Load the candidate facts and compute configurable stock coverage.
     *
     * @param Selection $selection
     * @param array $positions
     * @param array|null $rule
     */
    public function read(Selection $selection, array $positions, ?array $rule): array
    {
        $fields = [];
        if ($rule !== null) {
            $settings = $selection->settings();
            $settings['category'] = $rule['source'];
            $this->catalog->read(new Selection(json_encode($settings, JSON_THROW_ON_ERROR)), []);
            $options = [];
            foreach ($rule['conditions'] as $condition) {
                $field = $condition['field'];
                if (in_array($field, self::OPTIONS, true)) {
                    $options[$field] ??= array_column($this->optionsFor($field, $selection->storeId), 'value');
                    if (!in_array($condition['value'], $options[$field], true)) {
                        throw new LocalizedException(__('Choose an existing %1 option.', $field));
                    }
                    $fields[$field] = $field;
                } elseif ($field === 'price') {
                    $fields[$field] = $field;
                }
            }
        }
        $context = $this->catalog->read($selection, $positions, array_values($fields), false);
        $products = array_column($context['products'], null, 'id');
        $parents = array_filter($products, static fn (array $row): bool => $row['type'] === 'configurable');
        $variants = $this->variants->inspect(
            array_keys($parents),
            $selection->storeId,
            $context['websiteId'],
            $context['stockId']
        );
        if ($variants['limited'] && $rule !== null) {
            throw new LocalizedException(__('Rule evaluation supports up to 2,000 configurable child links.'));
        }
        foreach ($parents as $id => $parent) {
            $total = $variants['totals'][$id] ?? 0;
            $missing = count($variants['missing'][$id] ?? []);
            $products[$id]['coverage'] = $variants['limited'] ? null
                : ($total ? intdiv(100 * ($total - $missing), $total) : 0);
        }
        $views = [];
        foreach ($this->stores->getStores() as $store) {
            $root = (int)$store->getRootCategoryId();
            if ($store->isActive() && in_array($root, $context['path'], true) && $root !== $selection->categoryId) {
                $views[(int)$store->getId()] = (string)$store->getName();
            }
        }
        ksort($views);
        unset($context['products']);
        return compact('context', 'products', 'views', 'variants');
    }
}
