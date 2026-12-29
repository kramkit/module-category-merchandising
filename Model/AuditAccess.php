<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Framework\AuthorizationInterface;

/**
 * Keep Admin visibility, request authorization and deferred read-only checks consistent.
 */
class AuditAccess
{
    public const READ = [
        'KramKit_CategoryMerchandising::preview',
        'KramKit_CategoryMerchandising::bulk',
        'KramKit_CategoryMerchandising::audit'
    ];
    public const RECHECK = [...self::READ, 'KramKit_CategoryMerchandising::recheck'];

    /**
     * @param AuthorizationInterface $authorization
     */
    public function __construct(private readonly AuthorizationInterface $authorization)
    {
    }

    /**
     * Require every permission even when individual resources have been granted independently.
     *
     * @param bool $recheck
     */
    public function allowed(bool $recheck = false): bool
    {
        foreach ($recheck ? self::RECHECK : self::READ as $resource) {
            if (!$this->authorization->isAllowed($resource)) {
                return false;
            }
        }
        return true;
    }
}
