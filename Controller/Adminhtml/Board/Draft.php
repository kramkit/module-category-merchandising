<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\DraftInput;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Framework\Exception\LocalizedException;

class Draft extends Preview
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::draft';

    /**
     * Require both catalog preview and saved draft permissions.
     */
    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Preview::ADMIN_RESOURCE);
    }

    /**
     * Open an exact historical version or save the reviewed selection as a new revision.
     *
     * @param Selection $selection
     */
    protected function process(Selection $selection): array
    {
        $input = $this->draftInput();
        if ($input->action === 'open') {
            return $this->workbench->openDraft($selection, $input);
        }
        $board = $this->workbench->preview($selection, '');
        $revision = $this->getRequest()->getPost('revision');
        if (!is_string($revision) || !hash_equals($board['revision'], $revision)) {
            throw new LocalizedException(__('The preview changed. Refresh it before saving this draft.'));
        }
        $id = $this->drafts->save($selection, $input, $board, (int)$this->_auth->getUser()->getId());
        $reference = new DraftInput(json_encode([
            'action' => 'open',
            'id' => $id,
            'version' => $input->version + 1,
            'title' => '',
            'note' => ''
        ], JSON_THROW_ON_ERROR));
        $draft = $this->drafts->open($selection, $reference, $board['products']);
        return $board + ['draft' => $draft];
    }
}
