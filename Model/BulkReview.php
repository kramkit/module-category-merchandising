<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * Read direct links in one query. Review and publication use exactly the same native revision.
 */
class BulkReview
{
    private const PAGE_SIZE = 50;

    /**
     * @param ResourceConnection $resource
     * @param Catalog $catalog
     * @param BulkOrder $order
     * @param RuleStorage $rules
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly BulkOrder $order,
        private readonly RuleStorage $rules
    ) {
    }

    /**
     * Include link identity to detect a removed and recreated assignment, even at the same position.
     *
     * @param Selection $scope
     * @param bool $lock
     */
    public function snapshot(Selection $scope, bool $lock = false): array
    {
        $context = $this->catalog->read($scope, [], [], false);
        $db = $this->resource->getConnection();
        $products = $db->fetchAll($this->links($scope, $lock));
        if (!$products || count($products) > BulkOrder::LIMIT) {
            throw new LocalizedException(__('Choose a category with 1 to %1 direct products.', BulkOrder::LIMIT));
        }
        foreach ($products as &$product) {
            $product['id'] = (int)$product['id'];
            $product['link'] = (int)$product['link'];
            $product['position'] = (int)$product['position'];
        }
        unset($product);
        $last = (int)($this->rules->last($scope->categoryId)['change_id'] ?? 0);
        $identity = [$scope->categoryId, $scope->storeId, $context['websiteId'], $context['path'], $last];
        return [
            'name' => $context['name'],
            'path' => $context['path'],
            'products' => $products,
            'last' => $last,
            'baseline' => hash('sha256', json_encode([$identity, $products], JSON_THROW_ON_ERROR))
        ];
    }

    /**
     * Share the exact projection, order and ceiling across publication and audit.
     *
     * @param Selection $scope
     * @param bool $lock
     */
    private function links(Selection $scope, bool $lock): \Magento\Framework\DB\Select
    {
        $db = $this->resource->getConnection();
        return $db->select()->from(
            ['l' => $this->resource->getTableName('catalog_category_product')],
            ['link' => 'entity_id', 'id' => 'product_id', 'position']
        )->joinInner(
            ['p' => $this->resource->getTableName('catalog_product_entity')],
            'p.entity_id = l.product_id',
            ['sku']
        )->where('l.category_id = ?', $scope->categoryId)
            ->order(['l.position ASC', 'l.product_id ASC'])->limit(BulkOrder::LIMIT + 1)->forUpdate($lock);
    }

    /**
     * Stream the full order without constructing a second copy of all product records.
     *
     * @param Selection $scope
     */
    public function rows(Selection $scope): \Generator
    {
        $statement = $this->resource->getConnection()->query($this->links($scope, false));
        try {
            while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
                yield $row;
            }
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * Check scheduled ownership under the same category lock as publication.
     *
     * @param int $category
     * @param int $except
     */
    public function blockers(int $category, int $except = 0): array
    {
        $db = $this->resource->getConnection();
        $issues = [];
        if (!empty($this->rules->head($category)['rule']['automatic'])) {
            $issues[] = (string)__('Pause the automatic rule before applying a bulk order.');
        }
        if ($db->fetchOne(
            $db->select()->from($this->resource->getTableName('kramkit_merch_campaign'), ['campaign_id'])
                ->where('category_id = ?', $category)
                ->where('state IN (?)', ['approved', 'scheduled', 'active', 'conflict'])->limit(1)
        )) {
            $issues[] = (string)__('Resolve the campaign reservation before applying a bulk order.');
        }
        if ($db->fetchOne(
            $db->select()->from($this->resource->getTableName('kramkit_merch_bulk'), ['job_id'])
                ->where('category_id = ?', $category)->where('job_id <> ?', $except)
                ->where('state IN (?)', ['queued', 'restoring', 'refreshing'])->limit(1)
        )) {
            $issues[] = (string)__('A bulk job is already in progress for this category.');
        }
        return $issues;
    }

    /**
     * Retrieve current cache tags without completely reloading the product list.
     *
     * @param Selection $scope
     */
    public function path(Selection $scope): array
    {
        return $this->catalog->read($scope, [], [], false)['path'];
    }

    /**
     * Return an editable list of exact SKUs and absolute slots.
     *
     * @param Selection $scope
     */
    public function export(Selection $scope): array
    {
        $products = $this->snapshot($scope)['products'];
        return ['csv' => $this->order->export($products), 'count' => count($products)];
    }

    /**
     * Rebuild from the submitted CSV. The client never supplies a trusted list of product IDs.
     *
     * @param Selection $scope
     * @param string $csv
     * @param string $revision
     * @param bool $lock
     */
    public function build(Selection $scope, string $csv, string $revision, bool $lock): array
    {
        $snapshot = $this->snapshot($scope, $lock);
        $plan = $this->order->plan($snapshot['products'], $csv);
        if ($plan['errorCount']) {
            return ['errors' => $plan['errors'], 'errorCount' => $plan['errorCount']];
        }
        $current = hash('sha256', $snapshot['baseline'] . hash('sha256', $csv)
            . json_encode($plan['targets'], JSON_THROW_ON_ERROR));
        if (($lock || $revision !== '') && !hash_equals($current, $revision)) {
            throw new LocalizedException(__('The category or CSV changed. Preview the order again.'));
        }
        return $snapshot + $plan + [
            'revision' => $current,
            'blocked' => $this->blockers($scope->categoryId)
        ];
    }

    /**
     * Send only one review page. Filtering never changes the approved order.
     *
     * @param Selection $scope
     * @param string $csv
     * @param string $revision
     * @param string $filter
     * @param string $query
     * @param int $page
     */
    public function preview(
        Selection $scope,
        string $csv,
        string $revision = '',
        string $filter = 'all',
        string $query = '',
        int $page = 1
    ): array {
        if ($page < 1 || $page > BulkOrder::LIMIT / self::PAGE_SIZE
            || !in_array($filter, ['all', 'pinned', 'moved', 'writes'], true)
            || !mb_check_encoding($query, 'UTF-8') || mb_strlen($query) > 64
        ) {
            throw new LocalizedException(__('Check the page and filter values.'));
        }
        $plan = $this->build($scope, $csv, $revision, false);
        if ($plan['errorCount']) {
            return $plan;
        }
        $offsets = array_flip(array_column($plan['products'], 'id'));
        $start = ($page - 1) * self::PAGE_SIZE;
        $matches = $moved = $writes = $to = 0;
        $rows = [];
        foreach ($plan['targets'] as $id => $target) {
            $to++;
            $index = $offsets[$id];
            $item = $plan['products'][$index];
            $line = $plan['pins'][$id] ?? 0;
            $move = $index + 1 !== $to;
            $write = $item['position'] !== $target;
            $moved += (int)$move;
            $writes += (int)$write;
            if (($filter === 'pinned' && !$line) || ($filter === 'moved' && !$move)
                || ($filter === 'writes' && !$write)
                || ($query !== '' && mb_stripos($item['sku'], $query, 0, 'UTF-8') === false)
            ) {
                continue;
            }
            if ($matches++ >= $start && count($rows) < self::PAGE_SIZE) {
                $rows[] = [
                    'sku' => $item['sku'], 'from' => $index + 1, 'to' => $to, 'position' => $item['position'],
                    'target' => $target, 'line' => $line
                ];
            }
        }
        return [
            'revision' => $plan['revision'], 'categoryName' => $plan['name'], 'total' => $to,
            'pinned' => count($plan['pins']), 'moved' => $moved, 'writes' => $writes, 'rows' => $rows,
            'page' => $page, 'pages' => max(1, (int)ceil($matches / self::PAGE_SIZE)), 'matches' => $matches,
            'blocked' => $plan['blocked']
        ];
    }
}
