<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Read-only catalog verification. An audit only updates its own attempt history.
 */
class ImportAudit
{
    /**
     * @param AuditHistory $history
     * @param AuditIndex $index
     * @param AuditFingerprint $fingerprint
     * @param BulkReview $review
     * @param BulkAccess $access
     * @param Catalog $catalog
     * @param RuleReview $scopes
     * @param RuleStorage $rules
     * @param StoreManagerInterface $stores
     * @param LockManagerInterface $locks
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AuditHistory $history,
        private readonly AuditIndex $index,
        private readonly AuditFingerprint $fingerprint,
        private readonly BulkReview $review,
        private readonly BulkAccess $access,
        private readonly Catalog $catalog,
        private readonly RuleReview $scopes,
        private readonly RuleStorage $rules,
        private readonly StoreManagerInterface $stores,
        private readonly LockManagerInterface $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Ignore duplicate delivery. Recheck the actor and latest revision before any catalog work.
     *
     * @param int $id
     */
    public function run(int $id): void
    {
        $key = 'kramkit_merch_audit_' . $id;
        if (!$this->locks->lock($key, 0)) {
            return;
        }
        try {
            $row = $this->history->entry($id);
            if (!$row['due_at'] || $row['due_at'] > gmdate('Y-m-d H:i:s')) {
                return;
            }
            try {
                $outcome = $this->verify($row);
            } catch (\Throwable $error) {
                $this->logger->error('Import verification failed.', ['audit' => $id, 'exception' => $error]);
                $outcome = [
                    'state' => 'waiting',
                    'detail' => (string)__('Check incomplete. Review indexing, search and the application log.')
                ];
            }
            $this->history->finish($row, $outcome);
        } finally {
            $this->locks->unlock($key);
        }
    }

    /**
     * Read every active view under the category path. The first page is an additional storefront check.
     *
     * @param array $row
     */
    private function verify(array $row): array
    {
        if (!$this->allowed($row)) {
            return $this->denied();
        }
        $category = (int)$row['category_id'];
        $change = (int)$row['change_id'];
        if (!$change || (int)($row['restoration'] ?: $row['publication']) !== $change
            || !in_array($row['job_state'], ['applied', 'restored'], true)
            || (int)($this->rules->last($category)['change_id'] ?? 0) !== $change
        ) {
            return $this->superseded();
        }
        if (!$this->index->ready()) {
            return $this->pending();
        }
        $scope = $this->scopes->selection($category, (int)$row['store_id']);
        $context = $this->catalog->read($scope, [], [], false);
        $contexts = [];
        $views = [];
        $state = 'passed';
        foreach ($this->stores->getStores() as $store) {
            $root = (int)$store->getRootCategoryId();
            if (!$store->isActive() || $root === $category || !in_array($root, $context['path'], true)) {
                continue;
            }
            $storeId = (int)$store->getId();
            $contexts[] = $storeId === $scope->storeId ? $context
                : $this->catalog->read($this->scopes->selection($category, $storeId), [], [], false);
        }
        foreach ($this->index->inspect($category, $contexts) as $view) {
            if ($state !== 'review' && $view['state'] !== 'passed') {
                $state = $view['state'];
            }
            unset($view['state']);
            $views[] = $view;
        }
        if (!$views) {
            return ['state' => 'review', 'detail' => (string)__('No active store view shares this category.')];
        }
        // Check the full native order after the potentially slow remote search, including historical link IDs.
        $identity = [$category, $scope->storeId, $context['websiteId'], $context['path'], $change];
        try {
            $result = $this->fingerprint->calculate($identity, $this->review->rows($scope));
        } catch (LocalizedException $error) {
            return ['state' => 'review', 'detail' => (string)__('Check the size and contents of this category.')];
        }
        if ($result['total'] !== (int)$row['total'] || !hash_equals($row['baseline'], $result['baseline'])
            || (int)($this->rules->last($category)['change_id'] ?? 0) !== $change
        ) {
            return $this->superseded() + ['checked' => $result['total']];
        }
        if (!$this->index->ready()) {
            return $this->pending() + ['checked' => $result['total']];
        }
        if (!$this->allowed($row)) {
            return $this->denied();
        }
        $detail = match ($state) {
            'passed' => __('All direct positions, store indexes and guest samples matched.'),
            'review' => __('A store requires manual review. Inspect the store checks.'),
            'waiting' => __('A store check is pending. Inspect the index and guest results.')
        };
        return ['state' => $state, 'checked' => $result['total'], 'detail' => (string)$detail, 'views' => $views];
    }

    /**
     * Check the actual requesting account before and after catalog access.
     *
     * @param array $row
     */
    private function allowed(array $row): bool
    {
        $actor = (int)$row['actor_id'];
        return $row['operation'] === 'recheck'
            ? $this->access->hasRights($actor, AuditAccess::RECHECK) : $this->access->authorized($actor);
    }

    /**
     * Withhold any collected details when permission was revoked.
     */
    private function denied(): array
    {
        return [
            'state' => 'review',
            'detail' => (string)__('Check the requesting account and permissions before running another check.')
        ];
    }

    /**
     * Do not report a previous revision as current.
     */
    private function superseded(): array
    {
        return [
            'state' => 'superseded',
            'detail' => (string)__('The order, assignment links or SKUs changed. Review the current category.')
        ];
    }

    /**
     * Delay expensive checks without advancing the successful verification count.
     */
    private function pending(): array
    {
        return [
            'state' => 'waiting',
            'detail' => (string)__('Indexing is incomplete. Check Magento cron and the catalog indexers.')
        ];
    }
}
