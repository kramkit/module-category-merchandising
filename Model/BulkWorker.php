<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Publish atomically and checkpoint refresh work separately so a retry cannot replay position writes.
 */
class BulkWorker
{
    private const BATCH = 500;

    /**
     * @param BulkReview $review
     * @param BulkStorage $storage
     * @param RuleStorage $rules
     * @param BulkAccess $access
     * @param Refresh $refresh
     * @param LockManagerInterface $locks
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly BulkReview $review,
        private readonly BulkStorage $storage,
        private readonly RuleStorage $rules,
        private readonly BulkAccess $access,
        private readonly Refresh $refresh,
        private readonly LockManagerInterface $locks,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Acquire a per-job lock through the post-commit refresh. Never hold category locks during indexing.
     *
     * @param Selection $scope
     * @param int $id
     */
    public function run(Selection $scope, int $id): void
    {
        $key = 'kramkit_merch_bulk_' . $id;
        if (!$this->locks->lock($key, 0)) {
            return;
        }
        $state = null;
        try {
            $job = $this->rules->transaction($scope->categoryId, null, function () use ($scope, $id, &$state): array {
                $job = $this->storage->job($scope, $id);
                if (!in_array($job['state'], ['queued', 'restoring', 'refreshing'], true)) {
                    return [];
                }
                $state = $job['state'];
                if (!$this->access->authorized((int)$job['actor_id'])) {
                    throw new LocalizedException(__('The requesting administrator no longer has the required access.'));
                }
                if ($state === 'refreshing') {
                    return $job;
                }
                return $this->commitOrder($scope, $job);
            });
            if ($job) {
                $state = 'refreshing';
                $this->refreshIndexes($scope, $job);
            }
        } catch (\Throwable $error) {
            $this->logger->error('Bulk category order stopped.', ['job' => $id, 'exception' => $error]);
            if ($state === null) {
                $this->storage->stopIfDeleted($scope->categoryId, $id);
            } else {
                $known = $error instanceof LocalizedException;
                $this->storage->finish($id, $state, [
                    'state' => $state === 'refreshing' ? 'attention' : ($known ? 'blocked' : 'failed'),
                    'detail' => $known ? $error->getMessage()
                        : (string)__('Check the application log for job #%1.', $id)
                ]);
            }
        } finally {
            $this->locks->unlock($key);
        }
    }

    /**
     * Protect the reviewed native revision, including SKUs, replaced links and the latest history ID.
     *
     * @param Selection $scope
     * @param array $job
     */
    private function commitOrder(Selection $scope, array $job): array
    {
        $id = (int)$job['job_id'];
        $issues = $this->review->blockers($scope->categoryId, $id);
        if ($issues) {
            throw new LocalizedException(__('%1', $issues[0]));
        }
        $snapshot = $this->review->snapshot($scope, true);
        if (!hash_equals($job['baseline'], $snapshot['baseline'])) {
            throw new LocalizedException(__('The category changed. Later edits were preserved. Preview a new order.'));
        }
        $before = array_column($snapshot['products'], 'position', 'id');
        $restore = $job['state'] === 'restoring';
        $after = $restore ? $this->storage->original($job) : json_decode($job['targets'], true, 4, JSON_THROW_ON_ERROR);
        $change = $this->storage->publish($job, $before, $after);
        unset($snapshot);
        $result = $this->review->snapshot($scope, true);
        if ($result['last'] !== $change || array_column($result['products'], 'position', 'id') !== $after) {
            throw new LocalizedException(__('The saved order did not match the review. Positions were rolled back.'));
        }
        $updates = [
            $restore ? 'restore_id' : 'change_id' => $change,
            'baseline' => $result['baseline'], 'progress' => 0, 'state' => 'refreshing',
            'detail' => (string)__('Positions committed. Refreshing category and search indexes.')
        ];
        $this->storage->update($id, $job['state'], $updates);
        return $updates + $job;
    }

    /**
     * Honor scheduled indexers. A completed handoff says nothing about storefront readiness.
     *
     * @param Selection $scope
     * @param array $job
     */
    private function refreshIndexes(Selection $scope, array $job): void
    {
        $id = (int)$job['job_id'];
        $after = json_decode($job['targets'], true, 4, JSON_THROW_ON_ERROR);
        $ids = array_keys(array_diff_assoc($after, $this->storage->original($job)));
        $path = $this->review->path($scope);
        $total = count($ids);
        $deadline = microtime(true) + 8;
        $scheduled = false;
        $size = $this->refresh->scheduled() ? $total : self::BATCH;
        for ($offset = (int)$job['progress']; $offset < $total; $offset += $size) {
            $status = $this->refresh->execute($path, array_slice($ids, $offset, $size));
            if (!in_array($status, ['ready', 'scheduled'], true)) {
                throw new LocalizedException(__('Positions committed. Check the indexers and retry the refresh.'));
            }
            $scheduled = $scheduled || $status === 'scheduled';
            $done = min($offset + $size, $total);
            if ($done < $total) {
                $this->storage->update($id, 'refreshing', [
                    'progress' => $done, 'detail' => (string)__('Sent %1 of %2 products for indexing.', $done, $total)
                ]);
                if (microtime(true) >= $deadline) {
                    return;
                }
            }
        }
        $this->storage->finish($id, 'refreshing', [
            'state' => $job['restore_id'] ? 'restored' : 'applied', 'progress' => $total,
            'detail' => $scheduled
                ? (string)__('Positions saved. Wait for scheduled indexing, then check the storefront.')
                : (string)__('Positions saved and indexers called. Check the storefront.')
        ]);
    }
}
