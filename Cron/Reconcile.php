<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Cron;

use KramKit\CategoryMerchandising\Model\RuleManager;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use KramKit\CategoryMerchandising\Model\WorkerAccess;
use Psr\Log\LoggerInterface;

/**
 * Recheck the approving administrator's current privileges for each scheduled rule.
 */
class Reconcile
{
    private const RESOURCES = [
        'KramKit_CategoryMerchandising::preview',
        'KramKit_CategoryMerchandising::rules',
        'KramKit_CategoryMerchandising::publish',
        'Magento_Catalog::categories'
    ];

    /**
     * @param RuleStorage $storage
     * @param RuleManager $manager
     * @param WorkerAccess $workers
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly RuleStorage $storage,
        private readonly RuleManager $manager,
        private readonly WorkerAccess $workers,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Isolate failures so one blocked rule cannot stop the remaining categories.
     */
    public function execute(): void
    {
        foreach ($this->storage->scheduled() as $row) {
            $category = (int)$row['category_id'];
            $owner = (int)$row['owner_id'];
            $context = ['category' => $category, 'owner' => $owner, 'version' => (int)$row['version']];
            try {
                if (!$this->workers->hasRights($owner, self::RESOURCES)) {
                    $this->logger->warning('Scheduled category rule requires an authorized owner.', $context);
                    continue;
                }
                $result = $this->manager->reconcile($category, $context['version'], $owner);
                if (in_array($result['refresh'] ?? '', ['failed', 'invalid'], true)) {
                    $this->logger->error('Scheduled category rule requires indexer attention.', $context);
                }
            } catch (\Throwable $error) {
                $this->logger->error('Scheduled category rule failed.', $context + ['exception' => $error]);
            }
        }
    }
}
