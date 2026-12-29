<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

/**
 * Only position values on existing links are writable. History commits with those changes.
 */
class Workbench
{
    private const HISTORY = 'kramkit_merch_change';
    private const LINKS = 'catalog_category_product';

    /**
     * Coordinate catalog reads, ordering decisions and post-commit index refresh.
     *
     * @param ResourceConnection $resource
     * @param Catalog $catalog
     * @param Proposal $proposal
     * @param Refresh $refresh
     * @param ListingReview $review
     * @param Drafts $drafts
     * @param CommercialRanking $commercial
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly Proposal $proposal,
        private readonly Refresh $refresh,
        private readonly ListingReview $review,
        private readonly Drafts $drafts,
        private readonly CommercialRanking $commercial
    ) {
    }

    /**
     * Read without locking category rows while the operator considers the proposal.
     *
     * @param Selection $selection
     * @param string|null $baseline Optional interactive preview baseline
     */
    public function preview(Selection $selection, ?string $baseline = null): array
    {
        return $this->review->inspect($selection, $this->read($selection, false), $baseline);
    }

    /**
     * Check saved pins against current assignments before querying native search once per view.
     *
     * @param Selection $selection
     * @param DraftInput $input
     */
    public function openDraft(Selection $selection, DraftInput $input): array
    {
        $products = $this->read($selection, false)['products'];
        $draft = $this->drafts->open($selection, $input, $products);
        $saved = new Selection(json_encode($draft['settings'], JSON_THROW_ON_ERROR));
        return $this->preview($saved, '') + ['draft' => $draft];
    }

    /**
     * Lock, recompute and record a reviewed order before refreshing the storefront.
     *
     * @param Selection $selection
     * @param string $revision
     * @param int $adminId
     * @param bool $reviewed
     * @param DraftInput|null $draft
     */
    public function publish(
        Selection $selection,
        string $revision,
        int $adminId,
        bool $reviewed = false,
        ?DraftInput $draft = null
    ): array {
        if ($adminId < 1 || strlen($revision) !== 64) {
            throw new LocalizedException(__('Open a fresh preview before publishing.'));
        }
        // Keep remote search work outside the write transaction.
        $preview = $this->preview($selection);
        if (!hash_equals($preview['revision'], $revision)) {
            throw new LocalizedException(__('This preview is out of date. Reload or reopen the saved draft.'));
        }
        if ($preview['reviewRequired'] && !$reviewed) {
            throw new LocalizedException(__('Review listing warnings for all affected views before publishing.'));
        }
        $db = $this->resource->getConnection();
        $db->beginTransaction();
        try {
            $board = $this->read($selection, true);
            if (!hash_equals($board['revision'], $preview['inputRevision'])) {
                throw new LocalizedException(__('This preview is out of date. Reload the category.'));
            }
            if ($draft) {
                $this->drafts->verifyPublication($selection, $draft, $revision);
            }
            if (!$board['changed']) {
                throw new LocalizedException(__('The proposed order is already in place.'));
            }
            $before = array_column($board['products'], 'position', 'id');
            $after = array_column($board['products'], 'target', 'id');
            $diff = array_diff_assoc($after, $before);
            $changed = $db->update(
                $this->resource->getTableName(self::LINKS),
                ['position' => $db->getCaseSql('product_id', array_map('intval', $diff), 'position')],
                ['category_id = ?' => $selection->categoryId, 'product_id IN (?)' => array_keys($diff)]
            );
            if ($changed !== count($diff)) {
                throw new LocalizedException(__('The product assignments changed. Reload the category.'));
            }
            $history = $this->resource->getTableName(self::HISTORY);
            $db->insert($history, [
                'category_id' => $selection->categoryId,
                'store_id' => $selection->storeId,
                'admin_id' => $adminId,
                'undo_of' => $selection->restore ? $board['lastId'] : null,
                'draft_id' => $draft?->id,
                'draft_version' => $draft?->version,
                'review' => json_encode([
                    'approvedBy' => $adminId,
                    'acknowledged' => $reviewed,
                    'revision' => $revision,
                    'views' => array_column($preview['views'], 'issues', 'storeId')
                ], JSON_THROW_ON_ERROR),
                'settings' => json_encode($selection, JSON_THROW_ON_ERROR),
                'before_positions' => json_encode($before, JSON_THROW_ON_ERROR),
                'after_positions' => json_encode($after, JSON_THROW_ON_ERROR)
            ]);
            $changeId = (int)$db->lastInsertId($history);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }

        return [
            'changeId' => $changeId,
            'refresh' => $this->refresh->execute($board['path'], array_keys($diff))
        ];
    }

    /**
     * Stop before loading a partial category and include the latest change in the preview.
     *
     * @param Selection $selection
     * @param bool $lock
     */
    private function read(Selection $selection, bool $lock): array
    {
        $db = $this->resource->getConnection();
        if ($lock) {
            $category = $db->select()->from($this->resource->getTableName('catalog_category_entity'), ['entity_id'])
                ->where('entity_id = ?', $selection->categoryId)->forUpdate(true);
            if (!$db->fetchOne($category)) {
                throw new LocalizedException(__('This category no longer exists.'));
            }
        }
        $links = $db->select()->from($this->resource->getTableName(self::LINKS), [
            'product_id', 'position', 'entity_id'
        ])
            ->where('category_id = ?', $selection->categoryId)->order(['position ASC', 'product_id ASC'])
            ->limit(Planner::LIMIT + 1)->forUpdate($lock);
        $rows = $db->fetchAll($links);
        $positions = array_map('intval', array_column($rows, 'position', 'product_id'));
        if (count($positions) > Planner::LIMIT) {
            throw new LocalizedException(__('Choose a category with at most %1 direct products.', Planner::LIMIT));
        }
        $query = $db->select()->from($this->resource->getTableName(self::HISTORY), [
            'change_id', 'created_at', 'admin_id', 'undo_of', 'rule_version', 'draft_id', 'draft_version',
            'campaign_id', 'bulk_id', 'before_positions', 'after_positions'
        ])
            ->where('category_id = ?', $selection->categoryId)->order('change_id DESC')->limit(1)->forUpdate($lock);
        $last = $db->fetchRow($query) ?: [];
        if ($last) {
            $last['before'] = json_decode($last['before_positions'], true, 4, JSON_THROW_ON_ERROR);
            $last['after'] = json_decode($last['after_positions'], true, 4, JSON_THROW_ON_ERROR);
        }
        $catalog = $this->catalog->read($selection, $positions);
        if ($selection->usesSales()) {
            $catalog = $this->commercial->apply($selection, $catalog);
        }
        $board = $this->proposal->build($selection, $catalog, $last);
        // Detect links recreated between review and publication, even if IDs and positions look identical.
        $board['revision'] = hash('sha256', json_encode([
            $board['revision'], array_map('intval', array_column($rows, 'entity_id'))
        ], JSON_THROW_ON_ERROR));
        $board['publishedDraft'] = (int)($last['draft_id'] ?? 0);
        $board['publishedVersion'] = (int)($last['draft_version'] ?? 0);
        return $board;
    }
}
