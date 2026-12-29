<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * The category lock serializes transitions, overlap checks and catalog changes.
 */
class CampaignStorage
{
    private const TABLE = 'kramkit_merch_campaign';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Read compact status records without loading the approved product maps.
     *
     * @param int $category
     */
    public function calendar(int $category): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from($this->resource->getTableName(self::TABLE), ['summary'])
            ->where('category_id = ?', $category)
            ->order(new \Zend_Db_Expr("CASE WHEN state IN ('active','conflict') THEN 0 "
                . "WHEN state IN ('scheduled','approved','draft') THEN 1 ELSE 2 END"))
            ->order('starts_at ASC')->order('campaign_id DESC');
        return array_map(
            static fn (string $json): array => json_decode($json, true, 8, JSON_THROW_ON_ERROR),
            $db->fetchCol($query)
        );
    }

    /**
     * Load recent transitions only when an operator inspects the saved decisions.
     *
     * @param int $id
     */
    public function events(int $id): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName('kramkit_merch_campaign_event'))
                ->where('campaign_id = ?', $id)->order('version DESC')->limit(20)
        );
        $history = [];
        foreach ($rows as $row) {
            $entry = json_decode($row['summary'], true, 8, JSON_THROW_ON_ERROR);
            $history[] = [
                'version' => (int)$row['version'], 'actor' => (int)$row['admin_id'],
                'time' => $row['created_at'] . ' UTC', 'operation' => $row['operation'],
                'state' => $entry['state'], 'detail' => $entry['detail'] ?? ''
            ];
        }
        return $history;
    }

    /**
     * Adjacent windows are allowed. All views share one native ordering.
     *
     * @param int $category
     * @param array $item
     */
    public function overlap(int $category, array $item): int
    {
        $db = $this->resource->getConnection();
        return (int)$db->fetchOne(
            $db->select()->from($this->resource->getTableName(self::TABLE), ['campaign_id'])
                ->where('category_id = ?', $category)->where('campaign_id <> ?', $item['id'] ?? 0)
                ->where('state IN (?)', ['approved', 'scheduled', 'active'])
                ->where('starts_at < ?', $item['endUtc'])->where('ends_at > ?', $item['startUtc'])
                ->order('campaign_id ASC')->limit(1)
        );
    }

    /**
     * Iterate due records without loading every completed campaign into memory.
     *
     * @param string $now
     */
    public function due(string $now): \Generator
    {
        $db = $this->resource->getConnection();
        $cursor = null;
        do {
            $query = $db->select()->from(
                $this->resource->getTableName(self::TABLE),
                ['category_id', 'campaign_id', 'next_run', 'version']
            )->where('next_run <= ?', $now)->order(['next_run ASC', 'campaign_id ASC'])->limit(50);
            if ($cursor) {
                $query->where(
                    $db->quoteInto('next_run > ?', $cursor['next_run'])
                    . ' OR (' . $db->quoteInto('next_run = ?', $cursor['next_run'])
                    . $db->quoteInto(' AND campaign_id > ?)', (int)$cursor['campaign_id'])
                );
            }
            $rows = $db->fetchAll($query);
            foreach ($rows as $row) {
                $cursor = $row;
                yield $row;
            }
        } while (count($rows) === 50);
    }

    /**
     * Read the immutable decisions for a single campaign in the requested category.
     *
     * @param int $category
     * @param int $id
     * @param int $version
     */
    public function get(int $category, int $id, int $version): array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::TABLE), ['summary', 'snapshot'])
                ->where('category_id = ?', $category)->where('campaign_id = ?', $id)
                ->where('version = ?', $version)
        );
        if (!$row) {
            throw new CampaignConflict(__('This campaign changed. Refresh the calendar.'));
        }
        return json_decode($row['summary'], true, 8, JSON_THROW_ON_ERROR) + [
            'snapshot' => json_decode($row['snapshot'], true, 12, JSON_THROW_ON_ERROR)
        ];
    }

    /**
     * Append an audit entry for every revision, preserving the immutable decision snapshot.
     *
     * @param array $entry
     * @param string $operation
     * @param int $actor
     */
    public function save(array $entry, string $operation, int $actor): array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $snapshot = $entry['snapshot'];
        unset($entry['snapshot']);
        if (!$entry['id']) {
            $db->insert($table, [
                'category_id' => $entry['categoryId'], 'store_id' => $entry['storeId'],
                'starts_at' => $entry['startUtc'], 'ends_at' => $entry['endUtc'],
                'state' => 'draft', 'version' => 0, 'summary' => '{}',
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)
            ]);
            $entry['id'] = (int)$db->lastInsertId($table);
        }
        $version = $entry['version']++;
        $summary = json_encode($entry, JSON_THROW_ON_ERROR);
        $due = in_array($entry['state'], ['scheduled', 'active'], true)
            ? $entry['startUtc'] : $entry['retryAt'];
        $updated = $db->update($table, [
            'version' => $entry['version'], 'state' => $entry['state'], 'summary' => $summary, 'next_run' => $due
        ], ['campaign_id = ?' => $entry['id'], 'version = ?' => $version]);
        if ($updated !== 1) {
            throw new CampaignConflict(__('This campaign changed. Refresh the calendar.'));
        }
        $db->insert($this->resource->getTableName('kramkit_merch_campaign_event'), [
            'campaign_id' => $entry['id'], 'version' => $entry['version'],
            'operation' => $operation, 'admin_id' => $actor, 'summary' => $summary
        ]);
        return $entry + ['snapshot' => $snapshot];
    }

    /**
     * Write only changed positions and keep order-only undo away from campaign transitions.
     *
     * @param array $entry
     * @param array $from
     * @param array $to
     * @param int $actor
     */
    public function publish(array $entry, array $from, array $to, int $actor): int
    {
        if (array_diff_key($from, $to) || array_diff_key($to, $from)) {
            throw new LocalizedException(__('The campaign assignment set changed.'));
        }
        $changes = array_diff_assoc($to, $from);
        if (!$changes) {
            return $entry['changeId'];
        }
        $db = $this->resource->getConnection();
        $written = $db->update(
            $this->resource->getTableName('catalog_category_product'),
            ['position' => $db->getCaseSql('product_id', $changes, 'position')],
            ['category_id = ?' => $entry['categoryId'], 'product_id IN (?)' => array_keys($changes)]
        );
        if ($written !== count($changes)) {
            throw new LocalizedException(__('The campaign positions changed. Reload the category.'));
        }
        $history = $this->resource->getTableName('kramkit_merch_change');
        $db->insert($history, [
            'category_id' => $entry['categoryId'], 'store_id' => $entry['storeId'],
            'admin_id' => $actor, 'campaign_id' => $entry['id'],
            'settings' => json_encode(['action' => $entry['state']], JSON_THROW_ON_ERROR),
            'before_positions' => json_encode($from, JSON_THROW_ON_ERROR),
            'after_positions' => json_encode($to, JSON_THROW_ON_ERROR),
            'review' => json_encode([
                'approvedBy' => $entry['approver'], 'revision' => $entry['snapshot']['preview']['revision'],
                'selected' => $entry['selected'], 'reason' => $entry['reason']
            ], JSON_THROW_ON_ERROR)
        ]);
        return (int)$db->lastInsertId($history);
    }
}
