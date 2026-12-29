<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

/**
 * Observe Magento's guest listing after commit, independently from the database mutation.
 */
class CampaignVerification
{
    /**
     * @param Refresh $refresh
     * @param NativeListing $listing
     * @param Catalog $catalog
     * @param RuleReview $context
     */
    public function __construct(
        private readonly Refresh $refresh,
        private readonly NativeListing $listing,
        private readonly Catalog $catalog,
        private readonly RuleReview $context
    ) {
    }

    /**
     * Refresh only affected products. A retry never replays a native position update.
     *
     * @param array $entry
     */
    public function check(array $entry): array
    {
        $snapshot = $entry['snapshot'];
        if ($entry['refreshIds']) {
            $status = $this->refresh->execute($snapshot['path'], $entry['refreshIds']);
            if (in_array($status, ['failed', 'invalid'], true)) {
                return ['pending', (string)__('The order was committed. Check the category and search indexes.')];
            }
        }
        $expected = $snapshot[$entry['mode']];
        foreach ($snapshot['views'] as $store => $label) {
            $selection = $this->context->selection($entry['categoryId'], $store);
            $facts = $this->catalog->read($selection, $expected, [], false);
            if (!$facts['active'] || ($facts['sort'] && $facts['sort'] !== 'position')) {
                return ['review', (string)__('Check category visibility and default ordering in %1.', $label)];
            }
            $observation = $this->listing->read($entry['categoryId'], $store, 'position');
            $issues = $observation['issues'];
            if (array_intersect($issues, ['inactive', 'provider', 'limited'])) {
                return ['review', (string)__('The native listing cannot confirm all positions in %1.', $label)];
            }
            $ids = [];
            foreach ($observation['items'] as $item) {
                $id = $item['id'];
                if (isset($expected[$id])) {
                    $ids[$id] = $item['position'];
                }
            }
            $eligible = [];
            foreach ($facts['products'] as $product) {
                if ($product['available']) {
                    $eligible[] = $product['id'];
                }
            }
            if ($issues || !$ids || array_diff_assoc($ids, $expected)
                || array_diff($eligible, array_keys($ids))
                || ($entry['mode'] !== 'base' && ($observation['items'][0]['sku'] ?? '') !== $entry['selected'])
            ) {
                return ['pending', (string)__('Waiting for the reviewed order in %1.', $label)];
            }
        }
        return ['verified', (string)__('Confirmed the native guest listing in all reviewed store views.')];
    }
}
