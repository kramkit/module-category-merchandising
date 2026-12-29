<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

class Planner
{
    public const LIMIT = 500;

    /**
     * Plan a complete category order. Pins use absolute, one-based positions.
     *
     * @param array $products Products in their current order
     * @param string $strategy Visual ordering strategy
     * @param bool $availableFirst Group unavailable products after available products
     * @param array $pins Product IDs mapped to absolute positions
     * @return array<int, array{id: int, from: int, to: int, reason: string}>
     * @throws LocalizedException
     */
    public function plan(array $products, string $strategy, bool $availableFirst, array $pins): array
    {
        if (!in_array($strategy, Selection::STRATEGIES, true)) {
            throw new LocalizedException(__('The category ordering strategy is invalid.'));
        }
        if (!array_is_list($products) || count($products) > self::LIMIT) {
            throw new LocalizedException(__('The category product list is invalid or exceeds the limit.'));
        }

        $commercial = in_array($strategy, Selection::SALES, true);
        $byId = [];
        foreach ($products as $index => $product) {
            if (!is_array($product)
                || !isset($product['id'], $product['name'], $product['created_at'], $product['available'])
                || !is_int($product['id']) || $product['id'] < 1
                || !is_string($product['name']) || !mb_check_encoding($product['name'], 'UTF-8')
                || !is_string($product['created_at']) || !$this->validDatetime($product['created_at'])
                || !is_bool($product['available'])
                || ($commercial && !is_int($product['sales'][$strategy] ?? null))
                || isset($byId[$product['id']])
            ) {
                throw new LocalizedException(__('The category product data is invalid.'));
            }
            $byId[$product['id']] = [
                'id' => $product['id'],
                'from' => $index + 1,
                'name' => $strategy === 'name' ? mb_convert_case($product['name'], MB_CASE_FOLD, 'UTF-8') : '',
                'created_at' => $product['created_at'],
                'available' => $product['available'],
                'score' => $commercial ? $product['sales'][$strategy] : 0,
            ];
        }

        $slots = [];
        foreach ($pins as $id => $slot) {
            if (!is_int($id) || !isset($byId[$id]) || !is_int($slot)
                || $slot < 1 || $slot > count($products) || isset($slots[$slot])
            ) {
                throw new LocalizedException(__('The category product pins are invalid.'));
            }
            $slots[$slot] = $byId[$id];
            unset($byId[$id]);
        }

        $remaining = array_values($byId);
        if ($strategy !== 'current' || $availableFirst) {
            usort($remaining, static function (array $left, array $right) use ($strategy, $availableFirst): int {
                if ($availableFirst && $left['available'] !== $right['available']) {
                    return $right['available'] <=> $left['available'];
                }
                $comparison = match ($strategy) {
                    'units', 'revenue' => $right['score'] <=> $left['score'],
                    'newest' => strcmp($right['created_at'], $left['created_at']),
                    'name' => strcmp($left['name'], $right['name']),
                    default => 0,
                };
                return $comparison !== 0 ? $comparison : $left['from'] <=> $right['from'];
            });
        }

        $result = [];
        $next = 0;
        $total = count($products);
        for ($to = 1; $to <= $total; $to++) {
            if (isset($slots[$to])) {
                $product = $slots[$to];
                $reason = $product['available'] ? 'pin' : 'pin_unavailable';
            } else {
                $product = $remaining[$next++];
                $reason = $availableFirst && !$product['available'] ? 'unavailable' : $strategy;
            }
            $result[] = [
                'id' => $product['id'],
                'from' => $product['from'],
                'to' => $to,
                'reason' => $reason,
            ];
        }
        return $result;
    }

    /**
     * Accept only complete calendar dates with valid times for deterministic sorting.
     *
     * @param string $value
     */
    private function validDatetime(string $value): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $parts)) {
            return false;
        }
        return (int)$parts[1] >= 1000
            && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])
            && (int)$parts[4] < 24 && (int)$parts[5] < 60 && (int)$parts[6] < 60;
    }
}
