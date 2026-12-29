<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Bind a review to the complete source, destination, applicable facts and prior revision.
 */
class RuleReview
{
    /**
     * @param RuleStorage $storage
     * @param RuleCatalog $catalog
     * @param RulePlanner $planner
     */
    public function __construct(
        private readonly RuleStorage $storage,
        private readonly RuleCatalog $catalog,
        private readonly RulePlanner $planner
    ) {
    }

    /**
     * Create a neutral category context for membership operations.
     *
     * @param int $category
     * @param int $store
     */
    public function selection(int $category, int $store): Selection
    {
        return new Selection(json_encode([
            'category' => $category, 'store' => $store, 'strategy' => 'current',
            'availableFirst' => false, 'pins' => [], 'restore' => false
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Return the saved editor state with current restoration eligibility.
     *
     * @param Selection $selection
     */
    public function load(Selection $selection): array
    {
        $head = $this->storage->head($selection->categoryId);
        $last = $this->storage->last($selection->categoryId);
        $links = $this->storage->links($selection->categoryId, false);
        $operation = json_decode($last['settings'] ?? '{}', true, 8, JSON_THROW_ON_ERROR);
        return $this->catalog->options($selection) + [
            'rule' => $head['rule'],
            'storeId' => $head['rule'] ? $head['store'] : $selection->storeId,
            'version' => $head['version'],
            'owner' => $head['owner'],
            'lastRun' => ($operation['action'] ?? '') === 'scheduled' ? $last['created_at'] . ' UTC' : '',
            'canRestore' => $this->canRestore($head, $last, $links)
        ];
    }

    /**
     * A manual edit or a deleted and recreated link invalidates the original ownership evidence.
     *
     * @param array $head
     * @param array $last
     * @param array $current
     */
    private function canRestore(array $head, array $last, array $current): bool
    {
        return $head['version'] > 0 && (int)($last['rule_version'] ?? 0) === $head['version']
            && !$last['undo_of'] && $last['rule_before'] && $head['positions'] === $current['positions']
            && $head['links'] === $current['links'];
    }

    /**
     * Recalculate ownership, membership and the review token from live inputs.
     *
     * @param Selection $selection
     * @param int $version
     * @param array|null $rule
     * @param string $action
     * @param bool $lock
     */
    public function build(
        Selection $selection,
        int $version,
        ?array $rule,
        string $action,
        bool $lock
    ): array {
        $category = $selection->categoryId;
        $current = $this->storage->links($category, $lock);
        $head = $this->storage->head($category);
        if ($head['version'] !== $version || ($head['rule'] && $head['store'] !== $selection->storeId)) {
            throw new LocalizedException(__('The rule or evaluation store changed. Reload this category.'));
        }
        $last = $this->storage->last($category);
        $lastId = (int)($last['change_id'] ?? 0);
        $positions = $current['positions'];
        $before = $this->ownership($head, $current);
        $next = $before;
        $source = [];
        $restore = $action === 'restore';
        if ($restore) {
            if (!$this->canRestore($head, $last, $current)) {
                throw new LocalizedException(__('The previous assignments cannot be restored after another edit.'));
            }
            $next = json_decode($last['rule_before'], true, 12, JSON_THROW_ON_ERROR);
            if ($next['rule']) {
                $next['rule']['automatic'] = false;
            }
            $facts = $this->catalog->read($selection, $positions + $next['positions'], null);
            $details = array_fill_keys(array_keys($positions + $next['positions']), [
                'source' => (string)__('History'), 'reason' => (string)__('Restore the prior assignment')
            ]);
            $plan = $this->planner->describe($facts['products'], $positions, $next['positions'], $details);
            $plan['blocked'] = [];
            $plan['warnings'] = [(string)__('Restore the exact saved membership and positions with scheduling off.')];
        } elseif ($action === 'pause') {
            if (empty($head['rule']['automatic'])) {
                throw new LocalizedException(__('This rule is already paused.'));
            }
            $next['rule']['automatic'] = false;
            $facts = $this->catalog->read($selection, [], null);
            $plan = ['counts' => ['held' => count($positions)], 'blocked' => [], 'warnings' => [], 'rows' => []];
        } else {
            if (!$rule || $category === $rule['source']) {
                throw new LocalizedException(__('Choose a different source category.'));
            }
            $this->checkSource($category, $rule);
            $source = $this->storage->links($rule['source'], $lock);
            $facts = $this->catalog->read($selection, $positions + $source['positions'], $rule);
            $plan = $this->planner->plan(
                $rule,
                $facts['products'],
                $positions,
                array_keys($source['positions']),
                $before['owned'],
                $before['suppressed'],
                $action !== 'scheduled'
            );
            $next['rule'] = $rule;
            $next['owned'] = $plan['owned'];
            $next['positions'] = $plan['after'];
            if (!$source['links']) {
                $plan['blocked'][] = (string)__('The source category is empty. Verify the import before continuing.');
            }
            if ($rule['automatic'] && empty($head['rule']['automatic'])) {
                $plan['warnings'][] = (string)__('Authorize recurring changes every 15 minutes for this category.');
            }
            if ($before !== $head && $head['rule']) {
                $plan['warnings'][] = (string)__('Assignments changed outside this rule. Review their ownership.');
            }
            if ($action === 'scheduled' && ($head !== $before || $rule !== $head['rule'])) {
                $plan['blocked'][] = (string)__('An external edit needs manual review before the next scheduled run.');
            }
        }
        $changed = $next !== $head || $restore;
        $revision = hash('sha256', json_encode(
            [$category, $selection->storeId, $lastId, $head, $current, $source, $facts, $next, $action],
            JSON_THROW_ON_ERROR
        ));
        $views = array_values($facts['views']);
        $path = $facts['context']['path'];
        return $plan + compact('before', 'next', 'changed', 'version', 'revision', 'views', 'lastId', 'path');
    }

    /**
     * External link replacements become manual. Removed links stay excluded until explicitly reassigned.
     *
     * @param array $head
     * @param array $current
     */
    private function ownership(array $head, array $current): array
    {
        $owned = [];
        foreach ($head['owned'] as $id) {
            if (isset($current['links'][$id]) && $current['links'][$id] === $head['links'][$id]) {
                $owned[] = $id;
            }
        }
        $suppressed = array_keys(array_diff_key(
            $head['links'] + array_flip($head['suppressed']),
            $current['links']
        ));
        sort($suppressed, SORT_NUMERIC);
        $head['owned'] = $owned;
        $head['suppressed'] = $suppressed;
        $head['positions'] = $current['positions'];
        $head['links'] = $current['links'];
        return $head;
    }

    /**
     * Refuse circular input chains and bound the lookups even for corrupt existing data.
     *
     * @param int $category
     * @param array $rule
     */
    private function checkSource(int $category, array $rule): void
    {
        $visited = [$category => true];
        while ($rule) {
            $source = $rule['source'];
            if (isset($visited[$source]) || count($visited) > 32) {
                throw new LocalizedException(__('Choose a source without a cycle or more than 32 dependencies.'));
            }
            $visited[$source] = true;
            $rule = $this->storage->head($source)['rule'];
        }
    }
}
