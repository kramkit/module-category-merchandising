<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Block\Adminhtml;

use KramKit\CategoryMerchandising\Model\AuditAccess;
use KramKit\CategoryMerchandising\Model\CommercialRanking;
use KramKit\CategoryMerchandising\Model\OperationsAccess;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

class Board extends Template
{
    /**
     * @param Context $context
     * @param AuditAccess $auditAccess
     * @param OperationsAccess $operations
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly AuditAccess $auditAccess,
        private readonly OperationsAccess $operations,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Work across categories only with the complete set of history rights.
     */
    public function canReadOperations(): bool
    {
        return $this->operations->allowed();
    }

    /**
     * Keep sensitive ranking options out of the markup for ordinary preview roles.
     */
    public function canRankBySales(): bool
    {
        return $this->_authorization->isAllowed(CommercialRanking::RESOURCE);
    }

    /**
     * Match the publish endpoint permissions for users with preview access.
     */
    public function canPublish(): bool
    {
        return $this->_authorization->isAllowed('KramKit_CategoryMerchandising::publish')
            && $this->_authorization->isAllowed('Magento_Catalog::categories');
    }

    /**
     * Match the permission checks on bulk mutations.
     */
    public function canQueueBulk(): bool
    {
        return $this->canPublish() && $this->_authorization->isAllowed('KramKit_CategoryMerchandising::queue');
    }

    /**
     * Require the same role as the private history endpoint.
     */
    public function canViewAudits(): bool
    {
        return $this->auditAccess->allowed();
    }

    /**
     * Rechecking is independent of the right to publish changes.
     */
    public function canRecheckAudits(): bool
    {
        return $this->auditAccess->allowed(true);
    }

    /**
     * Offer active views as sources of attribute and inventory data.
     */
    public function getStoreViews(): array
    {
        return array_filter($this->_storeManager->getStores(), static fn ($store) => $store->isActive());
    }

    /**
     * Only draft editors may read saved notes and past versions.
     */
    public function canEditDrafts(): bool
    {
        return $this->_authorization->isAllowed('KramKit_CategoryMerchandising::draft');
    }
}
