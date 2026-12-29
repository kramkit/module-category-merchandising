<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Compare one proposed global order with each active store that shares the category.
 */
class ListingReview
{
    /**
     * @param StoreManagerInterface $stores
     * @param Catalog $catalog
     * @param NativeListing $native
     * @param ListingProjection $projection
     * @param VariantAvailability $variants
     * @param ListingSnapshot $snapshots
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly Catalog $catalog,
        private readonly NativeListing $native,
        private readonly ListingProjection $projection,
        private readonly VariantAvailability $variants,
        private readonly ListingSnapshot $snapshots,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Keep the source fingerprint independent of the proposed ranking and pin choices.
     *
     * @param Selection $selection
     * @param array $board
     * @param string|null $baseline Null forces a fresh, uncached read for draft actions and publication.
     */
    public function inspect(Selection $selection, array $board, ?string $baseline = null): array
    {
        $positions = array_column($board['products'], 'position', 'id');
        ksort($positions);
        $targets = array_column($board['products'], 'target', 'id');
        $started = time();
        $previous = $baseline ? $this->snapshots->load($selection->categoryId, $baseline) : [];
        $observations = [];
        $reused = false;
        $sources = [];
        $views = [];
        $stores = $this->stores->getStores();
        ksort($stores);
        foreach ($stores as $store) {
            $id = (int)$store->getId();
            $root = (int)$store->getRootCategoryId();
            if (!$store->isActive() || !in_array($root, $board['path'], true) || $root === $selection->categoryId) {
                continue;
            }
            $context = $board;
            if ($id !== $selection->storeId) {
                $input = $selection->settings();
                $input['store'] = $id;
                $context = $this->catalog->read(
                    new Selection(json_encode($input, JSON_THROW_ON_ERROR)),
                    $positions,
                    [],
                    false
                );
            }
            [$views[$id], $sources[$id], $observations[$id], $hit] = $this->compare(
                $selection,
                $context,
                $targets,
                $board['lastId'],
                $previous[$id] ?? []
            );
            $reused = $reused || $hit;
        }
        $board['views'] = array_values($views);
        $board['baseline'] = hash('sha256', json_encode([$sources, $board['lastId']], JSON_THROW_ON_ERROR));
        if ($baseline !== null && !$reused) {
            $this->snapshots->save($selection->categoryId, $board['baseline'], $observations, $started);
        }
        $board['reusedListing'] = $reused;
        $board['reviewRequired'] = (bool)array_filter(array_column($views, 'issues'));
        $board['inputRevision'] = $board['revision'];
        $board['revision'] = hash('sha256', json_encode(
            [$board['inputRevision'], $board['baseline'], $views],
            JSON_THROW_ON_ERROR
        ));
        return $board;
    }

    /**
     * Use only the observed native membership and report when a reliable projection is unavailable.
     *
     * @param Selection $selection
     * @param array $context
     * @param array $targets
     * @param int $lastId
     * @param array $previous
     */
    private function compare(
        Selection $selection,
        array $context,
        array $targets,
        int $lastId,
        array $previous
    ): array {
        $storeId = $context['storeId'];
        $view = array_intersect_key($context, array_flip([
            'storeId', 'store', 'website', 'stockId', 'sort', 'active', 'anchor'
        ]));
        $products = array_column($context['products'], null, 'id');
        ksort($products);
        $parents = array_filter($products, static fn (array $row): bool => $row['type'] === 'configurable');
        $variants = $this->variants->inspect(
            array_keys($parents),
            $storeId,
            $context['websiteId'],
            $context['stockId']
        );
        // Keep the 0.2 assignment fingerprint stable for saved drafts.
        unset($variants['totals']);
        $facts = [];
        $options = [];
        foreach ($products as $id => $product) {
            $facts[] = [
                $id, $product['position'], $product['sku'], $product['name'], $product['status'],
                $product['type'], $product['created_at']
            ];
            $products[$id]['pinned'] = isset($selection->pins[$id]);
            $products[$id]['target'] = $targets[$id];
            $products[$id]['variants'] = $variants['missing'][$id] ?? [];
            if ($products[$id]['variants']) {
                $options[] = ['sku' => $product['sku'], 'children' => $products[$id]['variants']];
            }
        }
        $state = hash('sha256', json_encode(
            [$selection->categoryId, $lastId, $context['websiteId'], $view, $facts, $variants],
            JSON_THROW_ON_ERROR
        ));
        $hit = ($previous['state'] ?? null) === $state && isset($previous['listing']['items']);
        if ($hit) {
            $listing = $previous['listing'];
        } else {
            try {
                $listing = $this->native->read($selection->categoryId, $storeId, $context['sort']);
            } catch (\Throwable $error) {
                $this->logger->error('Could not verify the category listing.', ['exception' => $error]);
                $listing = ['items' => [], 'issues' => ['unverified']];
            }
        }
        $fingerprint = hash('sha256', json_encode([$state, $listing], JSON_THROW_ON_ERROR));
        $complete = !array_intersect(['unverified', 'limited'], $listing['issues']);
        $result = $this->projection->project($products, $listing['items'], $context['sort'], $complete);
        $issues = array_merge($listing['issues'], $result['issues']);
        if ($variants['limited']) {
            $issues[] = 'variantLimit';
        }
        if (in_array('missing', array_column($result['absent'], 'reason'), true)) {
            $issues[] = 'missing';
        }
        $result['issues'] = array_values(array_unique($issues));
        $result['options'] = $options;
        $result['total'] = count($listing['items']);
        return [$view + $result, $fingerprint, compact('state', 'listing'), $hit];
    }
}
