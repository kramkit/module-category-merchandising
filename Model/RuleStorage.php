<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * Keep rule revisions, ownership evidence and native membership in the same transaction.
 */
class RuleStorage
{
    private const RULES = 'kramkit_merch_rule';
    private const HISTORY = 'kramkit_merch_change';
    private const LINKS = 'catalog_category_product';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Read the current revision or return an empty initial state.
     *
     * @param int $categoryId
     */
    public function head(int $categoryId): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::RULES))
            ->where('category_id = ?', $categoryId);
        $row = $db->fetchRow($query);
        return $row ? json_decode($row['snapshot'], true, 12, JSON_THROW_ON_ERROR) : [
            'version' => 0, 'owner' => 0, 'store' => 0, 'rule' => null,
            'links' => [], 'positions' => [], 'owned' => [], 'suppressed' => []
        ];
    }

    /**
     * Page scheduled definitions by primary key so an invalid rule cannot starve later categories.
     */
    public function scheduled(): \Generator
    {
        $db = $this->resource->getConnection();
        $cursor = 0;
        do {
            $rows = $db->fetchAll(
                $db->select()->from($this->resource->getTableName(self::RULES), ['category_id', 'owner_id', 'version'])
                    ->where('automatic = ?', 1)->where('category_id > ?', $cursor)
                    ->order('category_id ASC')->limit(50)
            );
            foreach ($rows as $row) {
                $cursor = (int)$row['category_id'];
                yield $row;
            }
        } while (count($rows) === 50);
    }

    /**
     * Serialize category mutations in ascending category order, including the candidate source.
     *
     * @param int $target
     * @param int|null $source
     * @param callable $callback
     */
    public function transaction(int $target, ?int $source, callable $callback): array
    {
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $ids = $source ? [$source, $target] : [$target];
            sort($ids, SORT_NUMERIC);
            $locked = $db->fetchCol(
                $db->select()->from($this->resource->getTableName('catalog_category_entity'), ['entity_id'])
                    ->where('entity_id IN (?)', $ids)->order('entity_id ASC')->forUpdate(true)
            );
            if (count($locked) !== count($ids)) {
                throw new LocalizedException(__('Choose two different, existing categories.'));
            }
            $result = $callback();
            if (!is_array($result)) {
                throw new \UnexpectedValueException('A category transaction must return its result as an array.');
            }
            $db->commit();
            return $result;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Native link identity changes if an import removes and then recreates a link.
     *
     * @param int $categoryId
     * @param bool $lock
     */
    public function links(int $categoryId, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::LINKS), ['entity_id', 'product_id', 'position'])
                ->where('category_id = ?', $categoryId)->order(['position ASC', 'product_id ASC'])
                ->limit(Planner::LIMIT + 1)->forUpdate($lock)
        );
        if (count($rows) > Planner::LIMIT) {
            throw new LocalizedException(__('A rule category supports up to %1 direct assignments.', Planner::LIMIT));
        }
        return [
            'links' => array_map('intval', array_column($rows, 'entity_id', 'product_id')),
            'positions' => array_map('intval', array_column($rows, 'position', 'product_id'))
        ];
    }

    /**
     * Find the most recent category change across both editing workflows.
     *
     * @param int $categoryId
     */
    public function last(int $categoryId): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            $this->resource->getTableName(self::HISTORY),
            ['change_id', 'campaign_id', 'rule_version', 'undo_of', 'rule_before', 'created_at', 'settings']
        )->where('category_id = ?', $categoryId)->order('change_id DESC')->limit(1);
        return $db->fetchRow($query) ?: [];
    }

    /**
     * Update only changed links and verify the resulting native map before recording the revision.
     *
     * @param Selection $selection
     * @param array $plan
     * @param int $editor
     * @param string $action
     */
    public function record(Selection $selection, array $plan, int $editor, string $action): array
    {
        $db = $this->resource->getConnection();
        $target = $selection->categoryId;
        $previous = $plan['before'];
        $next = $plan['next'];
        if (!empty($next['rule']['automatic']) && $db->fetchOne(
            $db->select()->from($this->resource->getTableName('kramkit_merch_campaign'), ['campaign_id'])
                ->where('category_id = ?', $target)->where('state IN (?)', ['approved', 'scheduled', 'active'])
                ->limit(1)
        )) {
            throw new LocalizedException(__('End or cancel the reserved campaign before enabling recurring rules.'));
        }
        $changed = $this->writeLinks($target, $previous['positions'], $next['positions']);
        $verified = $this->links($target, true);
        if ($verified['positions'] !== $next['positions']) {
            throw new LocalizedException(__('Assignments changed. Refresh the rule preview.'));
        }
        $next['links'] = $verified['links'];
        $next['version'] = $previous['version'] + 1;
        $next['owner'] = $editor;
        $next['store'] = $selection->storeId;
        $encoded = json_encode($next, JSON_THROW_ON_ERROR);
        $history = $this->resource->getTableName(self::HISTORY);
        $db->insert($history, [
            'category_id' => $target,
            'store_id' => $selection->storeId,
            'admin_id' => $editor,
            'undo_of' => $action === 'restore' ? $plan['lastId'] : null,
            'rule_version' => $next['version'],
            'rule_before' => json_encode($previous, JSON_THROW_ON_ERROR),
            'rule_after' => $encoded,
            'settings' => json_encode(['action' => $action], JSON_THROW_ON_ERROR),
            'before_positions' => json_encode($previous['positions'], JSON_THROW_ON_ERROR),
            'after_positions' => json_encode($next['positions'], JSON_THROW_ON_ERROR),
            'review' => json_encode([
                'approvedBy' => $editor, 'revision' => $plan['revision'],
                'operation' => $action, 'counts' => $plan['counts']
            ], JSON_THROW_ON_ERROR)
        ]);
        $changeId = (int)$db->lastInsertId($history);
        $db->insertOnDuplicate($this->resource->getTableName(self::RULES), [
            'category_id' => $target,
            'store_id' => $selection->storeId,
            'owner_id' => $editor,
            'version' => $next['version'],
            'automatic' => (int)($next['rule']['automatic'] ?? false),
            'snapshot' => $encoded,
            'change_id' => $changeId
        ], ['store_id', 'owner_id', 'version', 'automatic', 'snapshot', 'change_id']);
        return [
            'changed' => true, 'changeId' => $changeId, 'version' => $next['version'],
            'ids' => $changed, 'path' => $plan['path']
        ];
    }

    /**
     * Apply a bounded native link diff and return affected product IDs.
     *
     * @param int $category
     * @param array $before
     * @param array $after
     */
    private function writeLinks(int $category, array $before, array $after): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::LINKS);
        $remove = array_diff_key($before, $after);
        $add = array_diff_key($after, $before);
        $move = array_diff_assoc(array_intersect_key($after, $before), $before);
        if ($remove) {
            $db->delete($table, ['category_id = ?' => $category, 'product_id IN (?)' => array_keys($remove)]);
        }
        if ($add) {
            $rows = [];
            foreach ($add as $id => $position) {
                $rows[] = ['category_id' => $category, 'product_id' => $id, 'position' => $position];
            }
            $db->insertMultiple($table, $rows);
        }
        if ($move) {
            $db->update(
                $table,
                ['position' => $db->getCaseSql('product_id', array_map('intval', $move), 'position')],
                ['category_id = ?' => $category, 'product_id IN (?)' => array_keys($move)]
            );
        }
        return array_keys($remove + $add + $move);
    }
}
