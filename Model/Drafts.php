<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * Save immutable revisions and update the shared head only when its expected version still matches.
 */
class Drafts
{
    private const HEAD = 'kramkit_merch_draft';
    private const VERSIONS = 'kramkit_merch_draft_version';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * List current drafts only in the requested category and preview store.
     *
     * @param Selection $selection
     */
    public function choices(Selection $selection): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(['d' => $this->resource->getTableName(self::HEAD)], ['draft_id', 'version'])
            ->joinInner(
                ['v' => $this->resource->getTableName(self::VERSIONS)],
                'd.draft_id = v.draft_id AND d.version = v.version',
                ['title', 'admin_id', 'created_at']
            )->where('d.category_id = ?', $selection->categoryId)->where('d.store_id = ?', $selection->storeId)
            ->order(['v.created_at DESC', 'd.draft_id DESC'])->limit(100);
        return $db->fetchAll($query);
    }

    /**
     * Return a saved snapshot, preserving the original controls if a pin is no longer possible.
     *
     * @param Selection $selection
     * @param DraftInput $input
     * @param array $products
     */
    public function open(Selection $selection, DraftInput $input, array $products): array
    {
        $row = $this->load($selection, $input, false);
        $settings = json_decode($row['settings'], true, 5, JSON_THROW_ON_ERROR);
        $active = array_column($products, 'id', 'id');
        $snapshot = json_decode($row['snapshot'], true, 6, JSON_THROW_ON_ERROR);
        $skus = array_column($snapshot, 'sku', 'id');
        $lost = [];
        foreach ($settings['pins'] as $id => $slot) {
            if (!isset($active[$id]) || $slot > count($products)) {
                $lost[] = $skus[$id] ?? '#' . $id;
                unset($settings['pins'][$id]);
            }
        }
        return [
            'id' => (int)$row['draft_id'],
            'version' => (int)$row['version'],
            'head' => (int)$row['head'],
            'author' => (int)$row['created_by'],
            'editor' => (int)$row['admin_id'],
            'title' => $row['title'],
            'note' => $row['note'],
            'savedAt' => $row['created_at'],
            'rebased' => (bool)$row['rebased'],
            'baseline' => $row['baseline'],
            'proposal' => $row['proposal'],
            'snapshot' => $snapshot,
            'lost' => $lost,
            'settings' => $settings
        ];
    }

    /**
     * Append a revision without touching Magento category links or their indexes.
     *
     * @param Selection $selection
     * @param DraftInput $input
     * @param array $board
     * @param int $editor
     */
    public function save(Selection $selection, DraftInput $input, array $board, int $editor): int
    {
        if ($editor < 1 || $selection->restore || !in_array($input->action, ['save', 'rebase'], true)) {
            throw new LocalizedException(__('Save a new arrangement outside restore mode.'));
        }
        $db = $this->resource->getConnection();
        $head = $this->resource->getTableName(self::HEAD);
        $id = $input->id;
        $db->beginTransaction();
        try {
            if ($id) {
                $row = $this->load($selection, $input, true);
                if (!hash_equals($row['baseline'], $board['baseline']) && $input->action !== 'rebase') {
                    throw new LocalizedException(__('Catalog changed. Review and rebase the draft or save a copy.'));
                }
                $db->update($head, ['version' => $input->version + 1], ['draft_id = ?' => $id]);
            } else {
                $db->insert($head, [
                    'category_id' => $selection->categoryId,
                    'store_id' => $selection->storeId,
                    'version' => 1,
                    'created_by' => $editor
                ]);
                $id = (int)$db->lastInsertId($head);
            }
            $snapshot = [];
            foreach ($board['products'] as $product) {
                $snapshot[] = array_intersect_key($product, array_flip(['id', 'sku', 'to', 'target', 'status']));
            }
            $db->insert($this->resource->getTableName(self::VERSIONS), [
                'draft_id' => $id,
                'version' => $input->version + 1,
                'admin_id' => $editor,
                'title' => $input->title,
                'note' => $input->note,
                'settings' => json_encode($selection->settings(), JSON_THROW_ON_ERROR),
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'baseline' => $board['baseline'],
                'proposal' => $board['revision'],
                'rebased' => (int)($input->action === 'rebase')
            ]);
            $db->commit();
            return $id;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    /**
     * Lock the exact saved head in the same transaction as its publication.
     *
     * @param Selection $selection
     * @param DraftInput $input
     * @param string $revision
     */
    public function verifyPublication(Selection $selection, DraftInput $input, string $revision): void
    {
        $row = $this->load($selection, $input, true);
        if ($input->action !== 'publish' || !hash_equals($row['proposal'], $revision)
            || $row['title'] !== $input->title || $row['note'] !== $input->note
        ) {
            throw new LocalizedException(__('Review and save this version before publishing the draft.'));
        }
    }

    /**
     * Require the same scope and reject updates based on a historical version.
     *
     * @param Selection $selection
     * @param DraftInput $input
     * @param bool $lock
     */
    private function load(Selection $selection, DraftInput $input, bool $lock): array
    {
        $db = $this->resource->getConnection();
        $query = $db->select()->from(
            ['d' => $this->resource->getTableName(self::HEAD)],
            ['head' => 'version', 'created_by']
        )->joinInner(
            ['v' => $this->resource->getTableName(self::VERSIONS)],
            'd.draft_id = v.draft_id'
        )->where('d.draft_id = ?', $input->id)->where('d.store_id = ?', $selection->storeId)
            ->where('d.category_id = ?', $selection->categoryId)->forUpdate($lock);
        if ($input->version) {
            $query->where('v.version = ?', $input->version);
        } else {
            $query->where('v.version = d.version');
        }
        $row = $db->fetchRow($query);
        if (!$row) {
            throw new LocalizedException(__('This draft version is unavailable in the selected category and store.'));
        }
        if ($lock && (int)$row['head'] !== $input->version) {
            throw new LocalizedException(__('Another editor saved a version. Save a copy or reopen the draft.'));
        }
        return $row;
    }
}
