<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\Selection;

class Publish extends Preview
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::publish';

    /**
     * Require explicit preview, publication and category permissions.
     */
    protected function _isAllowed()
    {
        return parent::_isAllowed()
            && ($this->getRequest()->getPost('draft') === null
                || $this->_authorization->isAllowed(Draft::ADMIN_RESOURCE))
            && $this->_authorization->isAllowed(Preview::ADMIN_RESOURCE)
            && $this->_authorization->isAllowed('Magento_Catalog::categories');
    }

    /**
     * Use only the authenticated Admin identity for the audit entry.
     *
     * @param Selection $selection
     */
    protected function process(Selection $selection): array
    {
        $revision = $this->getRequest()->getPost('revision');
        return $this->workbench->publish(
            $selection,
            is_string($revision) ? $revision : '',
            (int)$this->_auth->getUser()->getId(),
            $this->getRequest()->getPost('reviewed') === '1',
            $this->getRequest()->getPost('draft') !== null ? $this->draftInput() : null
        );
    }
}
