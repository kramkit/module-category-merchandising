<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * Explicit approval queues a frozen order. Only the worker can change positions.
 */
class BulkManager
{
    /**
     * @param BulkStorage $storage
     * @param BulkReview $review
     * @param RuleStorage $rules
     */
    public function __construct(
        private readonly BulkStorage $storage,
        private readonly BulkReview $review,
        private readonly RuleStorage $rules
    ) {
    }

    /**
     * Require a fresh review under the category lock, including any active automation.
     *
     * @param Selection $scope
     * @param string $csv
     * @param string $revision
     * @param string $reason
     * @param int $actor
     */
    public function queue(Selection $scope, string $csv, string $revision, string $reason, int $actor): array
    {
        $reason = trim($reason);
        if ($actor < 1 || $reason === '' || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason) > 300
            || preg_match('/[\p{Cc}\p{Cf}]/u', $reason) || !preg_match('/\S/u', $reason)
        ) {
            throw new LocalizedException(__('Enter a single-line reason of up to 300 characters.'));
        }
        return $this->rules->transaction($scope->categoryId, null, function () use (
            $scope,
            $csv,
            $revision,
            $actor,
            $reason
        ): array {
            $plan = $this->review->build($scope, $csv, $revision, true);
            if ($plan['errorCount']) {
                throw new LocalizedException(__('Correct the CSV errors before approving the order.'));
            }
            if ($plan['blocked']) {
                throw new LocalizedException(__('%1', $plan['blocked'][0]));
            }
            $id = $this->storage->create($scope, $plan, $actor, $reason);
            return ['id' => $id, 'message' => (string)__('Bulk job #%1 was queued. Check progress below.', $id)];
        });
    }

    /**
     * Present only legal actions in the current store.
     *
     * @param Selection $scope
     * @param bool $canWrite
     */
    public function jobs(Selection $scope, bool $canWrite): array
    {
        $last = (int)($this->rules->last($scope->categoryId)['change_id'] ?? 0);
        $items = [];
        foreach ($this->storage->recent($scope, $last) as $row) {
            $items[] = [
                'id' => (int)$row['job_id'], 'state' => $row['state'], 'reason' => $row['reason'],
                'created' => $row['created_at'], 'total' => (int)$row['total'], 'writes' => (int)$row['writes'],
                'detail' => $row['detail'], 'actions' => $canWrite ? $this->actions($row, $last) : []
            ];
        }
        return ['jobs' => $items];
    }

    /**
     * Reject expired actions and recheck the live order before requesting an exact restoration.
     *
     * @param Selection $scope
     * @param int $id
     * @param string $action
     * @param int $actor
     */
    public function change(Selection $scope, int $id, string $action, int $actor): array
    {
        return $this->rules->transaction($scope->categoryId, null, function () use (
            $scope,
            $id,
            $action,
            $actor
        ): array {
            $job = $this->storage->job($scope, $id);
            $last = (int)($this->rules->last($scope->categoryId)['change_id'] ?? 0);
            if ($actor < 1 || !in_array($action, $this->actions($job, $last), true)) {
                throw new LocalizedException(__('This job action is no longer available. Refresh the list.'));
            }
            if ($action === 'cancel') {
                $state = $job['change_id'] ? ((int)$job['progress'] < (int)$job['writes'] ? 'attention' : 'applied')
                    : 'cancelled';
                $message = (string)__('The pending request was cancelled. Positions were left unchanged.');
            } else {
                $issues = $this->review->blockers($scope->categoryId, $id);
                if ($issues) {
                    throw new LocalizedException(__('%1', $issues[0]));
                }
                if ($action === 'restore') {
                    $snapshot = $this->review->snapshot($scope, true);
                    if (!hash_equals($job['baseline'], $snapshot['baseline'])) {
                        throw new LocalizedException(
                            __('The category changed after publication. Review the later edit.')
                        );
                    }
                    $state = 'restoring';
                    $message = (string)__('Restoration queued. The worker will recheck all assignments.');
                } else {
                    $state = 'refreshing';
                    $message = (string)__('Index refresh queued. No positions will be written.');
                }
            }
            $this->storage->update($id, $job['state'], [
                'state' => $state, 'actor_id' => $actor, 'detail' => $message
            ]);
            return ['message' => $message];
        });
    }

    /**
     * An older job cannot undo a newer category change.
     *
     * @param array $row
     * @param int $last
     */
    private function actions(array $row, int $last): array
    {
        if (in_array($row['state'], ['queued', 'restoring'], true)) {
            return ['cancel'];
        }
        $actions = $row['state'] === 'attention' ? ['retry'] : [];
        if ($last && (int)$row['change_id'] === $last && !$row['restore_id']
            && in_array($row['state'], ['applied', 'attention', 'failed', 'blocked'], true)
        ) {
            $actions[] = 'restore';
        }
        return $actions;
    }
}
