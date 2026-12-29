<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\AuditAccess;
use KramKit\CategoryMerchandising\Model\AuditHistory;
use KramKit\CategoryMerchandising\Model\RuleReview;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Audits extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::audit';

    /**
     * @param Context $context
     * @param JsonFactory $results
     * @param AuditAccess $access
     * @param AuditHistory $history
     * @param RuleReview $contextFactory
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $results,
        private readonly AuditAccess $access,
        private readonly AuditHistory $history,
        private readonly RuleReview $contextFactory,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * The page layout and action permissions are independent safeguards.
     */
    protected function _isAllowed()
    {
        $action = $this->getRequest()->getPost('action');
        return parent::_isAllowed() && in_array($action, ['history', 'recheck'], true)
            && $this->access->allowed($action === 'recheck');
    }

    /**
     * Expose only scoped summaries and controlled guidance. No raw exception text leaves this route.
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            $scope = $this->contextFactory->selection($this->number('category'), $this->number('store'));
            if ($this->getRequest()->getPost('action') === 'recheck') {
                $this->history->recheck($scope, $this->number('id'), (int)$this->_auth->getUser()->getId());
                return $result->setData(['message' => (string)__('Check queued. Positions will stay intact.')]);
            }
            $filter = $this->getRequest()->getPost('filter');
            if (!in_array($filter, ['issues', 'all'], true)) {
                throw new LocalizedException(__('Choose a history filter.'));
            }
            return $result->setData($this->history->page(
                $scope,
                $filter === 'issues',
                $this->number('before', true),
                $this->access->allowed(true)
            ));
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData([
                'message' => (string)__('Check the selected category and store, then refresh the audit history.')
            ]);
        } catch (\Throwable $error) {
            $this->logger->error('Import audit request failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('The audit request failed. Check the application log.')
            ]);
        }
    }

    /**
     * Accept only bounded decimal identifiers.
     *
     * @param string $key
     * @param bool $zero
     */
    private function number(string $key, bool $zero = false): int
    {
        $value = $this->getRequest()->getPost($key);
        if (!is_string($value) || !ctype_digit($value) || strlen($value) > 10
            || (int)$value > 4294967295 || (!$zero && (int)$value < 1)
        ) {
            throw new LocalizedException(__('Invalid audit request.'));
        }
        return (int)$value;
    }
}
