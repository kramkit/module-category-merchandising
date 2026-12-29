<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\AuthorizationInterface;

/** Require every read permission for the cross-category queue. */
class OperationsAccess
{
    public const READ = [
        'KramKit_CategoryMerchandising::preview',
        'KramKit_CategoryMerchandising::bulk',
        'KramKit_CategoryMerchandising::audit',
        'KramKit_CategoryMerchandising::operations'
    ];

    /**
     * @param AuthorizationInterface $authorization
     */
    public function __construct(private readonly AuthorizationInterface $authorization)
    {
    }

    /**
     * Require all queue read permissions, without granting mutation privileges.
     */
    public function allowed(): bool
    {
        foreach (self::READ as $resource) {
            if (!$this->authorization->isAllowed($resource)) {
                return false;
            }
        }
        return true;
    }
}
