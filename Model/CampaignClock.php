<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Schedule in store-local minutes and compare only UTC instants.
 */
class CampaignClock
{
    /**
     * @param TimezoneInterface $time
     */
    public function __construct(private readonly TimezoneInterface $time)
    {
    }

    /**
     * Return the current UTC instant for the scheduler.
     */
    public function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /**
     * Resolve the configured zone on the server.
     *
     * @param int $store
     */
    public function zone(int $store): string
    {
        return (string)$this->time->getConfigTimezone(ScopeInterface::SCOPE_STORE, $store);
    }

    /**
     * Convert a UTC instant to the store's wall clock.
     *
     * @param string $utc
     * @param string $zone
     */
    public function local(string $utc, string $zone): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone($zone))->format('Y-m-d\TH:i');
    }
}
