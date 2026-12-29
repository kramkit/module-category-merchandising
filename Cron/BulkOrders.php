<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Cron;

use KramKit\CategoryMerchandising\Model\BulkStorage;
use KramKit\CategoryMerchandising\Model\BulkWorker;
use KramKit\CategoryMerchandising\Model\RuleReview;
use Psr\Log\LoggerInterface;

/**
 * Dispatch independent jobs with a bounded time budget per cron run.
 */
class BulkOrders
{
    /**
     * @param BulkStorage $storage
     * @param BulkWorker $worker
     * @param RuleReview $context
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly BulkStorage $storage,
        private readonly BulkWorker $worker,
        private readonly RuleReview $context,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Avoid starting another job once the dispatch budget has expired.
     */
    public function execute(): void
    {
        $deadline = microtime(true) + 25;
        foreach ($this->storage->due() as $job) {
            try {
                $scope = $this->context->selection((int)$job['category_id'], (int)$job['store_id']);
                $this->worker->run($scope, (int)$job['job_id']);
            } catch (\Throwable $error) {
                $this->logger->error('Bulk order dispatch failed.', ['job' => $job['job_id'], 'exception' => $error]);
            }
            if (microtime(true) >= $deadline) {
                break;
            }
        }
    }
}
