<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\AuthorizationInterface;

/**
 * Apply the same permissions in Admin and when each scheduled decision runs.
 */
class CampaignAccess
{
    private const PREFIX = 'KramKit_CategoryMerchandising::';
    private const PERMISSIONS = ['design', 'approve', 'schedule', 'cancel', 'recover'];

    /**
     * @param AuthorizationInterface $authorization
     * @param WorkerAccess $workers
     */
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly WorkerAccess $workers
    ) {
    }

    /**
     * Return current Admin abilities. Read-only users can inspect the calendar.
     */
    public function permissions(): array
    {
        $result = [];
        foreach (self::PERMISSIONS as $permission) {
            $result[$permission] = true;
            foreach ($this->rights($permission) as $resource) {
                if (!$this->authorization->isAllowed($resource)) {
                    $result[$permission] = false;
                    break;
                }
            }
        }
        return $result;
    }

    /**
     * Revalidate approval and scheduling independently, including when the two roles differ.
     *
     * @param array $entry
     */
    public function authorized(array $entry): bool
    {
        return $this->workers->hasRights((int)$entry['approver'], $this->rights('approve'))
            && $this->workers->hasRights((int)$entry['scheduler'], $this->rights('schedule'));
    }

    /**
     * Protect each native position change with both the catalog and publication grants.
     *
     * @param string $permission
     */
    private function rights(string $permission): array
    {
        $rights = [self::PREFIX . 'preview', self::PREFIX . 'campaign', self::PREFIX . $permission];
        if (in_array($permission, ['schedule', 'recover'], true)) {
            $rights[] = self::PREFIX . 'publish';
            $rights[] = 'Magento_Catalog::categories';
        }
        return $rights;
    }
}
