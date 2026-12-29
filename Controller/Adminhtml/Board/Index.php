<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::preview';

    /**
     * Connect the Admin page to the backend request context.
     *
     * @param Context $context
     * @param PageFactory $pages
     */
    public function __construct(Context $context, private readonly PageFactory $pages)
    {
        parent::__construct($context);
    }

    /**
     * Render the board without making changes to the catalog.
     */
    public function execute()
    {
        $page = $this->pages->create();
        $page->setActiveMenu(self::ADMIN_RESOURCE);
        $page->getConfig()->getTitle()->prepend(__('Category Merchandising'));
        return $page;
    }
}
