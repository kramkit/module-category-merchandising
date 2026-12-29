<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\OperationsAccess;
use KramKit\CategoryMerchandising\Model\OperationsQueue;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Operations extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::operations';

    /**
     * @param Context $context
     * @param JsonFactory $results
     * @param OperationsAccess $access
     * @param OperationsQueue $queue
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $results,
        private readonly OperationsAccess $access,
        private readonly OperationsQueue $queue,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Enforce the complete read permission set for independently granted roles.
     */
    protected function _isAllowed()
    {
        return parent::_isAllowed() && $this->access->allowed();
    }

    /**
     * Return private read-only summaries and redacted error messages.
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            $kind = $this->getRequest()->getPost('kind');
            if (!is_string($kind) || !in_array($kind, ['jobs', 'audits'], true)) {
                throw new LocalizedException(__('Choose a queue.'));
            }
            return $result->setData($this->queue->page($this->number('store'), $kind, $this->number('before', true)));
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData([
                'message' => (string)__('Choose an active store view and refresh the operations queue.')
            ]);
        } catch (\Throwable $error) {
            $this->logger->error('Operations queue request failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('The operations queue is unavailable. Check the application log.')
            ]);
        }
    }

    /**
     * Parse only bounded decimal store IDs and exclusive cursors.
     *
     * @param string $key
     * @param bool $zero
     */
    private function number(string $key, bool $zero = false): int
    {
        $value = $this->getRequest()->getPost($key) ?? ($zero ? '0' : null);
        if (!is_string($value) || !ctype_digit($value) || strlen($value) > 10
            || (int)$value > 4294967295 || (!$zero && (int)$value < 1)
        ) {
            throw new LocalizedException(__('Invalid operations request.'));
        }
        return (int)$value;
    }
}
