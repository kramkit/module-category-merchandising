<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\DraftInput;
use KramKit\CategoryMerchandising\Model\Drafts;
use KramKit\CategoryMerchandising\Model\Selection;
use KramKit\CategoryMerchandising\Model\Workbench;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Preview extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::preview';

    /**
     * Share request validation and JSON responses between board POST actions.
     *
     * @param Context $context
     * @param JsonFactory $results
     * @param Workbench $workbench
     * @param Drafts $drafts
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $results,
        protected readonly Workbench $workbench,
        protected readonly Drafts $drafts,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Validate a bounded selection and return a private, uncached response.
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            $input = $this->getRequest()->getPost('selection');
            $selection = new Selection(is_string($input) ? $input : '');
            $data = $this->process($selection);
            if (isset($data['products']) && $this->_authorization->isAllowed(Draft::ADMIN_RESOURCE)) {
                $data['drafts'] = $this->drafts->choices($selection);
            }
            return $result->setData($data);
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['message' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Category merchandising request failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('Reload the category and check the application log.')
            ]);
        }
    }

    /**
     * Build a complete proposed order without writing any changes.
     *
     * @param Selection $selection
     */
    protected function process(Selection $selection): array
    {
        $baseline = $this->getRequest()->getPost('baseline');
        return $this->workbench->preview($selection, is_string($baseline) ? $baseline : '');
    }

    /**
     * Validate metadata independently of the category selection.
     */
    protected function draftInput(): DraftInput
    {
        $raw = $this->getRequest()->getPost('draft');
        return new DraftInput(is_string($raw) ? $raw : '');
    }
}
