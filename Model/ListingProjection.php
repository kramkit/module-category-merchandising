<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

/**
 * Apply the same global positions to each view's actual eligible products.
 */
class ListingProjection
{
    private const WINDOW = 12;

    /**
     * Project from the full bounded result so products below the first page can move into it.
     *
     * @param array $products
     * @param array $listing
     * @param string $sort
     * @param bool $complete Whether absence from the results is meaningful
     */
    public function project(array $products, array $listing, string $sort, bool $complete = true): array
    {
        $links = array_column($products, null, 'id');
        $issues = [];
        $observed = [];
        $positions = [];
        foreach ($listing as $index => $item) {
            $link = $links[$item['id']] ?? null;
            $target = $link['target'] ?? $item['position'];
            if (!$link) {
                $issues[] = 'inherited';
            } elseif ($item['position'] !== $link['position']) {
                $issues[] = 'stale';
            }
            if ($sort === 'position' && isset($positions[$target])) {
                $issues[] = 'ties';
            }
            $positions[$target] = true;
            $observed[$item['id']] = [
                'id' => $item['id'],
                'sku' => $item['sku'],
                'name' => $item['name'],
                'inherited' => !$link,
                'rank' => $index + 1,
                'target' => $target
            ];
        }
        $absent = [];
        foreach ($products as $product) {
            $found = isset($observed[$product['id']]);
            if ($complete && !$found) {
                $absent[] = [
                    'sku' => $product['sku'],
                    'reason' => $product['status'] === 'available' ? 'missing' : $product['status'],
                    'pinned' => $product['pinned']
                ];
            }
            if ($product['pinned'] && (($complete && !$found) || $product['status'] !== 'available')) {
                $issues[] = 'pin';
            }
            if ($product['variants']) {
                $issues[] = 'variants';
            }
        }
        $current = array_values($observed);
        $next = $current;
        if ($sort === 'position') {
            usort($next, static function (array $left, array $right): int {
                return ($left['target'] <=> $right['target']) ?: ($left['rank'] <=> $right['rank']);
            });
        } else {
            $issues[] = 'sort';
        }
        $current = array_slice($current, 0, self::WINDOW);
        $next = array_slice($next, 0, self::WINDOW);
        $top = array_column($next, 'id');
        $leaving = [];
        foreach ($current as $row) {
            if (!in_array($row['id'], $top, true)) {
                $leaving[] = $row['sku'];
            }
        }
        return [
            'current' => $current,
            'projected' => $complete ? $next : [],
            'leaving' => $complete ? $leaving : [],
            'absent' => $absent,
            'issues' => array_values(array_unique($issues))
        ];
    }
}
