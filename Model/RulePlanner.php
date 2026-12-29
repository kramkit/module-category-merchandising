<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

/**
 * Resolve membership first. Ranking never changes who owns an assignment.
 */
class RulePlanner
{
    /**
     * Decide which assignments survive before reserving slots.
     *
     * @param array $rule Normalized definition
     * @param array $products Scoped facts keyed by product ID
     * @param array $current Current positions in native order
     * @param array $candidates Source IDs in native order
     * @param array $managed Links still owned by this rule
     * @param array $suppressed External removals
     * @param bool $explain Include localized per-product rows for an interactive preview
     */
    public function plan(
        array $rule,
        array $products,
        array $current,
        array $candidates,
        array $managed,
        array $suppressed,
        bool $explain = true
    ): array {
        $source = array_flip($candidates);
        $automatic = array_flip($managed);
        $removed = array_flip($suppressed);
        $exclude = array_flip($rule['exclude']);
        $keep = array_flip($rule['keep']);
        $reasons = $retained = $owned = $warnings = $blocked = [];
        $ids = array_keys($current + $source);
        $labels = [(string)__('Rule'), (string)__('Manual')];
        $protected = (string)__('Manual assignment protected');
        $explanations = [];
        $stockMissing = false;
        foreach ($ids as $id) {
            $product = $products[$id];
            $sku = $product['sku'];
            if (isset($current[$id]) && !isset($automatic[$id])) {
                $retained[] = $id;
                $reasons[$id] = $protected;
                if (isset($exclude[$sku])) {
                    $warnings[] = (string)__('Exclusion cannot remove the manual assignment for %1.', $sku);
                }
                continue;
            }
            if (isset($current[$id]) && isset($keep[$sku])) {
                $eligible = true;
                $reasons[$id] = (string)__('Retained by the keep list');
            } elseif (isset($exclude[$sku]) || isset($removed[$id])) {
                $eligible = false;
                $reasons[$id] = isset($removed[$id])
                    ? (string)__('Removed outside the rule') : (string)__('Excluded by SKU');
            } elseif (!isset($source[$id])) {
                $eligible = false;
                $reasons[$id] = (string)__('No longer in the source category');
            } else {
                if (isset($automatic[$id]) && $product['status'] === 'unknown') {
                    $stockMissing = true;
                }
                [$eligible, $reasons[$id]] = $this->evaluate($product, $rule, $explain, $explanations);
            }
            if ($eligible) {
                $retained[] = $owned[] = $id;
            }
        }
        [$ranked, $placement, $blocked] = $this->rank($retained, $products, $rule);
        if ($stockMissing) {
            $blocked[] = (string)__('Stock data is missing for a managed product. Check inventory indexing.');
        }
        if (!$ranked || count($ranked) > Planner::LIMIT) {
            $blocked[] = (string)__('The resulting category must contain between 1 and %1 products.', Planner::LIMIT);
        }
        $lost = count($current) - count(array_intersect_key($current, array_flip($ranked)));
        if ($lost > max(1, intdiv(count($current), 4))) {
            $blocked[] = (string)__('Too many removals. Keep more products or narrow the change.');
        } elseif ($lost) {
            $warnings[] = (string)__('This will remove %1 rule-owned assignments.', $lost);
        }
        $after = array_keys($current) === $ranked ? $current : $this->positions($ranked);
        sort($owned, SORT_NUMERIC);
        $result = compact('after', 'owned', 'warnings', 'blocked');
        if (!$explain) {
            return $result + $this->describe($products, $current, $after, []);
        }
        $details = [];
        foreach ($ids as $id) {
            $manual = isset($current[$id]) && !isset($automatic[$id]);
            $details[$id] = [
                'source' => $labels[(int)$manual],
                'reason' => $reasons[$id] . (isset($placement[$id]) ? ' · ' . $placement[$id] : '')
            ];
        }
        return $result + $this->describe($products, $current, $after, $details);
    }

    /**
     * Compare ordinal slots separately from the native values used by rollback.
     *
     * @param array $products
     * @param array $current
     * @param array $after
     * @param array $details
     */
    public function describe(array $products, array $current, array $after, array $details): array
    {
        if (!$details && $current === $after) {
            $counts = ['added' => 0, 'removed' => 0, 'held' => count($after), 'moved' => 0];
            return ['counts' => $counts, 'rows' => []];
        }
        $from = $this->positions(array_keys($current));
        $to = $this->positions(array_keys($after));
        $counts = ['added' => 0, 'removed' => 0, 'held' => 0, 'moved' => 0];
        $rows = [];
        foreach (array_keys($after + $current + $details) as $id) {
            $action = match (true) {
                !isset($from[$id]) && !isset($to[$id]) => 'skipped',
                !isset($from[$id]) => 'added',
                !isset($to[$id]) => 'removed',
                $from[$id] !== $to[$id] => 'moved',
                default => 'held'
            };
            if (isset($counts[$action])) {
                $counts[$action]++;
            }
            if (!$details) {
                continue;
            }
            $rows[] = $details[$id] + [
                'sku' => $products[$id]['sku'],
                'name' => $products[$id]['name'],
                'coverage' => $products[$id]['coverage'] ?? null,
                'from' => $from[$id] ?? null,
                'to' => $to[$id] ?? null,
                'action' => $action
            ];
        }
        return compact('counts', 'rows');
    }

    /**
     * Map an ordered list of product IDs to one-based slots.
     *
     * @param array $ids
     */
    private function positions(array $ids): array
    {
        return $ids ? array_combine($ids, range(1, count($ids))) : [];
    }

    /**
     * Evaluate the conditions and reuse matching explanations within this plan.
     *
     * @param array $product
     * @param array $rule
     * @param bool $explain
     * @param array $explanations
     */
    private function evaluate(array $product, array $rule, bool $explain, array &$explanations): array
    {
        if (!in_array($product['status'], ['available', 'unsalable'], true)) {
            return [false, (string)__('Unavailable in the selected catalog (%1)', $product['status'])];
        }
        if ($product['type'] === 'configurable' && ($product['coverage'] ?? 0) < $rule['minimum']) {
            return [false, (string)__('Variant coverage is below %1%.', $rule['minimum'])];
        }
        $passed = $failed = [];
        foreach ($rule['conditions'] as $index => $condition) {
            $field = $condition['field'];
            $actual = $product[$field] ?? null;
            $match = $this->matches($actual, $condition);
            if (!$explain && $match === ($rule['mode'] === 'any')) {
                return [$match, ''];
            }
            if ($match) {
                $passed[] = $index + 1;
            } else {
                $failed[] = $index + 1;
            }
        }
        $ok = $rule['mode'] === 'all' ? !$failed : (bool)$passed;
        if (!$explain) {
            return [$ok, ''];
        }
        $numbers = implode(', ', $ok ? $passed : $failed);
        $explanations[(int)$ok][$numbers] ??= $ok
            ? (string)__('Matched conditions %1', $numbers)
            : (string)__('Failed conditions %1', $numbers);
        return [$ok, $explanations[(int)$ok][$numbers]];
    }

    /**
     * Compare the field using its supported operator and data type.
     *
     * @param mixed $actual
     * @param array $condition
     */
    private function matches(mixed $actual, array $condition): bool
    {
        if ($actual === null || $actual === '') {
            return false;
        }
        $value = $condition['value'];
        $operator = $condition['operator'];
        if ($condition['field'] === 'created_at') {
            $day = substr((string)$actual, 0, 10);
            return $operator === 'gte' ? $day >= $value : $day <= $value;
        }
        if ($condition['field'] === 'price') {
            return $operator === 'gte' ? (float)$actual >= (float)$value : (float)$actual <= (float)$value;
        }
        if ($condition['field'] === 'available') {
            return (bool)$actual === ($value === '1');
        }
        $text = mb_convert_case((string)$actual, MB_CASE_FOLD, 'UTF-8');
        $value = mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
        return match ($operator) {
            'prefix' => str_starts_with($text, $value),
            'contains' => str_contains($text, $value),
            default => $text === $value
        };
    }

    /**
     * Reserve absolute slots before filling them with stable priority groups.
     *
     * @param array $ids
     * @param array $products
     * @param array $rule
     */
    private function rank(array $ids, array $products, array $rule): array
    {
        $boost = array_flip($rule['boost']);
        $demote = array_flip($rule['demote']);
        $locks = array_column($rule['locks'], 'slot', 'sku');
        $groups = [[], [], []];
        $slots = $placement = $blocked = [];
        foreach ($ids as $id) {
            $sku = $products[$id]['sku'];
            if (isset($locks[$sku]) && $locks[$sku] <= count($ids)) {
                $slots[$locks[$sku]] = $id;
                $placement[$id] = (string)__('Locked slot %1', $locks[$sku]);
                unset($locks[$sku]);
            } elseif (isset($boost[$sku])) {
                $groups[0][] = $id;
                $placement[$id] = (string)__('Boosted');
            } elseif (isset($demote[$sku])) {
                $groups[2][] = $id;
                $placement[$id] = (string)__('Demoted');
            } else {
                $groups[1][] = $id;
            }
        }
        foreach ($locks as $sku => $slot) {
            $blocked[] = (string)__('Cannot lock %1 at slot %2. Check membership and category size.', $sku, $slot);
        }
        $remaining = array_merge(...$groups);
        $ranked = [];
        $offset = 0;
        $size = count($ids);
        for ($slot = 1; $slot <= $size; $slot++) {
            $ranked[] = $slots[$slot] ?? $remaining[$offset++];
        }
        return [$ranked, $placement, $blocked];
    }
}
