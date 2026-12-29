<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

/**
 * Authorize a bulk publication using the same isolated ACL as other deferred actions.
 */
class BulkAccess extends WorkerAccess
{
    public const RIGHTS = [
        'KramKit_CategoryMerchandising::preview',
        'KramKit_CategoryMerchandising::bulk',
        'KramKit_CategoryMerchandising::queue',
        'KramKit_CategoryMerchandising::publish',
        'Magento_Catalog::categories'
    ];

    /**
     * Require a current account and all bulk publication rights.
     *
     * @param int $actor
     */
    public function authorized(int $actor): bool
    {
        return $this->hasRights($actor, self::RIGHTS);
    }
}
