<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\ExperimentInput;
use KramKit\CategoryMerchandising\Model\ExperimentResults;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;

class Experiment extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::measure';

    /**
     * @param Context $context
     * @param JsonFactory $results
     * @param ExperimentResults $experiment
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $results,
        private readonly ExperimentResults $experiment
    ) {
        parent::__construct($context);
    }

    /**
     * Require both the measurement and board permissions.
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed(Index::ADMIN_RESOURCE);
    }

    /**
     * Calculate and return a private result for the current Admin request.
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            $payload = $this->getRequest()->getPost('payload');
            $input = new ExperimentInput(is_string($payload) ? $payload : '');
            return $result->setData($this->experiment->calculate($input));
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['message' => $error->getMessage()]);
        }
    }
}
