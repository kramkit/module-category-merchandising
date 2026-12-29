<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Cron;

use KramKit\CategoryMerchandising\Model\CampaignClock;
use KramKit\CategoryMerchandising\Model\CampaignConflict;
use KramKit\CategoryMerchandising\Model\CampaignRuntime;
use KramKit\CategoryMerchandising\Model\CampaignStorage;
use Psr\Log\LoggerInterface;

/**
 * Process due campaign windows independently. A concurrent transition supersedes an old queue entry.
 */
class Campaigns
{
    /**
     * @param CampaignStorage $storage
     * @param CampaignClock $clock
     * @param CampaignRuntime $runtime
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CampaignStorage $storage,
        private readonly CampaignClock $clock,
        private readonly CampaignRuntime $runtime,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Dispatch one eligible transition per campaign and isolate failures.
     */
    public function execute(): void
    {
        foreach ($this->storage->due($this->clock->now()) as $row) {
            try {
                $this->runtime->tick((int)$row['category_id'], (int)$row['campaign_id'], (int)$row['version']);
            } catch (CampaignConflict $error) {
                $this->logger->debug('Campaign queue revision superseded.', ['id' => $row['campaign_id']]);
            } catch (\Throwable $error) {
                $this->logger->error('Campaign transition failed.', [
                    'id' => $row['campaign_id'], 'exception' => $error
                ]);
            }
        }
    }
}
