<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Capture both approved product sequences before any automated publication.
 */
class CampaignReview
{
    /**
     * @param CampaignStorage $campaigns
     * @param CampaignClock $clock
     * @param CampaignPlan $planner
     * @param Catalog $catalog
     * @param RuleStorage $rules
     * @param StoreManagerInterface $stores
     */
    public function __construct(
        private readonly CampaignStorage $campaigns,
        private readonly CampaignClock $clock,
        private readonly CampaignPlan $planner,
        private readonly Catalog $catalog,
        private readonly RuleStorage $rules,
        private readonly StoreManagerInterface $stores
    ) {
    }

    /**
     * Bind the preview to the input, native link identities, scoped product facts and history.
     *
     * @param Selection $selection
     * @param string $definition
     * @param bool $lock
     */
    public function build(Selection $selection, string $definition, bool $lock = false): array
    {
        $category = $selection->categoryId;
        $store = $selection->storeId;
        $data = (new CampaignInput($definition, $this->clock->zone($store)))->data;
        $native = $this->rules->links($category, $lock);
        $catalog = $this->catalog->read($selection, $native['positions'], [], false);
        $products = $catalog['products'];
        $last = (int)($this->rules->last($category)['change_id'] ?? 0);
        $plan = $this->planner->build($selection, $data, $products);
        $issues = $this->issues($category, $data);
        if (!$catalog['active'] || ($catalog['sort'] && $catalog['sort'] !== 'position')) {
            $plan['warnings'][] = (string)__('Check category visibility and the default shopper sort before launch.');
        }
        $views = $this->views($catalog['path']);
        $preview = [
            'revision' => hash('sha256', json_encode([
                $data, $selection->settings(), $native, $catalog, $last, $views, $plan['primary'], $plan['backup']
            ], JSON_THROW_ON_ERROR)),
            'views' => array_values($views),
            'rows' => $plan['rows'],
            'warnings' => $plan['warnings'],
            'blocked' => array_merge($issues, $plan['blocked'])
        ] + $data;
        return [
            'preview' => $preview, 'settings' => $selection->settings(), 'definition' => $data,
            'base' => $native['positions'], 'links' => $native['links'], 'changeId' => $last,
            'primary' => $plan['primary'], 'backup' => $plan['backup'],
            'skus' => array_column($products, 'sku', 'id'), 'views' => $views, 'path' => $catalog['path']
        ];
    }

    /**
     * Recheck reservation and assignment identity before approval or scheduling.
     *
     * @param Selection $selection
     * @param array $entry
     */
    public function validate(Selection $selection, array $entry): void
    {
        $issues = $this->issues($selection->categoryId, $entry);
        if ($issues) {
            throw new LocalizedException(__('%1', $issues[0]));
        }
        $native = $this->rules->links($selection->categoryId, true);
        if (!$this->intact($entry, $native)) {
            throw new CampaignConflict(__('The category changed. Create a new campaign from the current board.'));
        }
        $this->available($selection, $entry, true);
    }

    /**
     * Preserve later operator work even if an importer recreated links at the same positions.
     *
     * @param array $entry
     * @param array $native
     */
    public function intact(array $entry, array $native): bool
    {
        $snapshot = $entry['snapshot'];
        if ($native['links'] != $snapshot['links'] || $native['positions'] !== $snapshot[$entry['mode']]) {
            return false;
        }
        $last = $this->rules->last($entry['categoryId']);
        if ((int)($last['change_id'] ?? 0) === $entry['changeId']) {
            return true;
        }
        // A previous adjacent campaign may have returned the exact same baseline.
        if ($entry['mode'] === 'base' && !empty($last['campaign_id'])) {
            $operation = json_decode($last['settings'], true, 8, JSON_THROW_ON_ERROR);
            return in_array($operation['action'] ?? '', ['ended', 'stopped'], true);
        }
        return false;
    }

    /**
     * Load all identities before launch. During an active campaign only the two hero SKUs need stock.
     *
     * @param Selection $selection
     * @param array $entry
     * @param bool $full
     */
    public function available(Selection $selection, array $entry, bool $full): array
    {
        $snapshot = $entry['snapshot'];
        $positions = $snapshot['base'];
        if (!$full) {
            $ids = [array_key_first($snapshot['primary'])];
            if ($snapshot['backup']) {
                $ids[] = array_key_first($snapshot['backup']);
            }
            $positions = array_intersect_key($positions, array_flip($ids));
        }
        $facts = $this->catalog->read($selection, $positions, [], false);
        if ($snapshot['path'] !== $facts['path'] || $snapshot['views'] !== $this->views($facts['path'])
            || $entry['timezone'] !== $this->clock->zone($entry['storeId'])
        ) {
            throw new CampaignConflict(__('The category scope or store timezone changed.'));
        }
        foreach ($facts['products'] as $product) {
            if ($product['sku'] !== $snapshot['skus'][$product['id']]) {
                throw new CampaignConflict(__('A reviewed SKU changed. Check the current category.'));
            }
        }
        return array_column($facts['products'], 'available', 'sku');
    }

    /**
     * Reject invalid windows and competing automatic owners.
     *
     * @param int $category
     * @param array $data
     */
    private function issues(int $category, array $data): array
    {
        $issues = [];
        if ($data['startUtc'] <= $this->clock->now()) {
            $issues[] = (string)__('Set a future start so the campaign can be approved and scheduled in time.');
        }
        if (!empty($this->rules->head($category)['rule']['automatic'])) {
            $issues[] = (string)__('Pause the recurring category rule before reserving a campaign window.');
        }
        $overlap = $this->campaigns->overlap($category, $data);
        if ($overlap) {
            $issues[] = (string)__('Campaign #%1 already reserves this category in that window.', $overlap);
        }
        return $issues;
    }

    /**
     * Identify the store views that share the destination.
     *
     * @param array $path
     */
    private function views(array $path): array
    {
        $views = [];
        foreach ($this->stores->getStores() as $store) {
            $root = (int)$store->getRootCategoryId();
            if ($store->isActive() && in_array($root, $path, true) && $root !== end($path)) {
                $views[(int)$store->getId()] = (string)$store->getName();
            }
        }
        ksort($views);
        return $views;
    }
}
