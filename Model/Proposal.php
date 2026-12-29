<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Keep raw position values separate from the one-based slots merchants see.
 */
class Proposal
{
    /**
     * Use the same ordering rules for both preview and publication.
     *
     * @param Planner $planner
     */
    public function __construct(private readonly Planner $planner)
    {
    }

    /**
     * Compare assignment slots and raw positions, and bind the revision to the exact preview.
     *
     * @param Selection $selection
     * @param array $catalog
     * @param array $history
     */
    public function build(Selection $selection, array $catalog, array $history): array
    {
        $products = $catalog['products'];
        $before = array_column($products, 'position', 'id');
        $lastId = (int)($history['change_id'] ?? 0);
        $canRestore = $lastId > 0 && !$history['undo_of'] && empty($history['rule_version'])
            && empty($history['campaign_id']) && empty($history['bulk_id'])
            && $history['after'] == $before;
        $plan = $this->planner->plan($products, $selection->strategy, $selection->availableFirst, $selection->pins);
        if ($selection->restore) {
            if (!$canRestore || array_diff_key($before, $history['before'])
                || array_diff_key($history['before'], $before)) {
                throw new LocalizedException(__('The previous order cannot be restored. Reload the category.'));
            }
            $after = $history['before'];
            $plan = $this->restoreOrder($after, $plan);
        } else {
            $after = array_column($plan, 'to', 'id');
            if (array_keys($before) === array_keys($after)) {
                $after = $before;
            }
        }

        $moves = $warnings = 0;
        $cards = [];
        foreach ($plan as $step) {
            $moves += (int)($step['from'] !== $step['to']);
            $warnings += (int)($step['reason'] === 'pin_unavailable');
            $cards[] = $products[$step['from'] - 1] + $step + ['target' => $after[$step['id']]];
        }
        $catalog['products'] = $cards;
        return $catalog + [
            'changed' => count(array_diff_assoc($after, $before)),
            'moves' => $moves,
            'warnings' => $warnings,
            'lastId' => $lastId,
            'lastDate' => $history['created_at'] ?? '',
            'lastAdmin' => (int)($history['admin_id'] ?? 0),
            'restored' => (bool)($history['undo_of'] ?? false),
            'canRestore' => $canRestore,
            'bulkId' => (int)($history['bulk_id'] ?? 0),
            'campaignId' => (int)($history['campaign_id'] ?? 0),
            'ruleVersion' => (int)($history['rule_version'] ?? 0),
            'revision' => hash('sha256', json_encode([$selection, $catalog, $lastId], JSON_THROW_ON_ERROR))
        ];
    }

    /**
     * Order the historical values by position and product ID, preserving ties and gaps.
     *
     * @param array $positions
     * @param array $current
     */
    private function restoreOrder(array $positions, array $current): array
    {
        $ids = array_keys($positions);
        usort($ids, static function (int $left, int $right) use ($positions): int {
            return ($positions[$left] <=> $positions[$right]) ?: ($left <=> $right);
        });
        $from = array_column($current, 'from', 'id');
        $plan = [];
        foreach ($ids as $offset => $id) {
            $plan[] = ['id' => $id, 'from' => $from[$id], 'to' => $offset + 1, 'reason' => 'restore'];
        }
        return $plan;
    }
}
