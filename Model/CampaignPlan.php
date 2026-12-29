<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Preview the primary and backup placements without changing assignments.
 */
class CampaignPlan
{
    /**
     * @param Planner $planner
     */
    public function __construct(private readonly Planner $planner)
    {
    }

    /**
     * Build both scenarios from the same native category order.
     *
     * @param Selection $selection
     * @param array $definition Normalized campaign definition
     * @param array $products Products in native order
     * @return array
     * @throws LocalizedException
     */
    public function build(Selection $selection, array $definition, array $products): array
    {
        if ($selection->usesSales()) {
            throw new LocalizedException(__('Choose a non-sales order before scheduling a campaign.'));
        }
        if ($selection->restore) {
            throw new LocalizedException(__('A campaign cannot restore a previous order.'));
        }
        if (!array_is_list($products) || count($products) > Planner::LIMIT) {
            throw new LocalizedException(__('The category product list is invalid or exceeds the limit.'));
        }

        $bySku = [];
        $byId = [];
        $originalSlots = [];
        foreach ($products as $index => $product) {
            if (!is_array($product) || !isset($product['id'], $product['sku'], $product['position'])
                || !is_int($product['id']) || $product['id'] < 1 || isset($byId[$product['id']])
                || !is_string($product['sku']) || $product['sku'] === ''
                || isset($bySku[':' . $product['sku']]) || !is_int($product['position'])
            ) {
                throw new LocalizedException(__('The category product data is invalid.'));
            }
            $bySku[':' . $product['sku']] = $product['id'];
            $byId[$product['id']] = $product;
            $originalSlots[$product['id']] = $index + 1;
        }

        $primary = $bySku[':' . $definition['primary']] ?? null;
        $backup = $definition['backup'] !== '' ? ($bySku[':' . $definition['backup']] ?? null) : null;
        if ($primary === null || ($definition['backup'] !== '' && $backup === null)) {
            throw new LocalizedException(__('Assign the campaign SKUs directly to this category.'));
        }
        if ($primary === $backup) {
            throw new LocalizedException(__('Choose a backup SKU different from the primary SKU.'));
        }

        $slots = [];
        foreach ($selection->pins as $id => $slot) {
            if (!isset($byId[$id]) || $slot < 1 || $slot > count($products) || isset($slots[$slot])
                || ($slot === 1 && $id !== $primary)
                || (($id === $primary || $id === $backup) && $slot !== 1)
            ) {
                throw new LocalizedException(__('The campaign conflicts with the category product pins.'));
            }
            $slots[$slot] = $id;
        }
        $pins = $selection->pins;
        $pins[$primary] = 1;
        $primaryPlan = $this->scenario($products, $selection, $pins);
        $backupPlan = [];
        if ($backup !== null) {
            unset($pins[$primary]);
            $pins[$backup] = 1;
            $backupPlan = $this->scenario($products, $selection, $pins);
        }

        $warnings = [];
        $blocked = [];
        if (empty($byId[$primary]['available']) && ($backup === null || empty($byId[$backup]['available']))) {
            $blocked[] = (string)__('The campaign needs at least one available primary or backup SKU.');
        }
        if (empty($byId[$primary]['available'])) {
            $warnings[] = (string)__('The primary SKU %1 is currently unavailable.', $definition['primary']);
        }
        if ($backup === null) {
            $warnings[] = (string)__('No backup SKU is configured.');
        } elseif (empty($byId[$backup]['available'])) {
            $warnings[] = (string)__('The backup SKU %1 is currently unavailable.', $definition['backup']);
        }
        foreach ($selection->pins as $id => $slot) {
            if ($id !== $primary && $id !== $backup && empty($byId[$id]['available'])) {
                $warnings[] = (string)__('The pinned SKU %1 is currently unavailable.', $byId[$id]['sku']);
            }
        }

        $fallbackSlots = [];
        foreach (array_keys($backupPlan) as $index => $id) {
            $fallbackSlots[$id] = $index + 1;
        }
        $rows = [];
        foreach ($primaryPlan as $id => $position) {
            $rows[] = [
                'sku' => $byId[$id]['sku'],
                'name' => $byId[$id]['name'],
                'from' => $originalSlots[$id],
                'to' => count($rows) + 1,
                'fallback' => $fallbackSlots[$id] ?? null
            ];
        }

        return [
            'primary' => $primaryPlan,
            'backup' => $backupPlan,
            'rows' => $rows,
            'warnings' => $warnings,
            'blocked' => $blocked
        ];
    }

    /**
     * Preserve native positions when the order is unchanged and the values are strictly increasing.
     *
     * @param array $products
     * @param Selection $selection
     * @param array $pins
     * @return array<int, int>
     */
    private function scenario(array $products, Selection $selection, array $pins): array
    {
        $plan = $this->planner->plan($products, $selection->strategy, $selection->availableFirst, $pins);
        $ids = array_column($plan, 'id');
        $original = array_column($products, 'id');
        $positions = array_column($products, 'position');
        $increasing = true;
        $count = count($positions);
        for ($index = 1; $index < $count; $index++) {
            if ($positions[$index] <= $positions[$index - 1]) {
                $increasing = false;
                break;
            }
        }
        if ($ids === $original && $increasing) {
            return array_combine($ids, $positions);
        }
        return $ids ? array_combine($ids, range(1, count($ids))) : [];
    }
}
