<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\BulkAccess;
use KramKit\CategoryMerchandising\Model\BulkManager;
use KramKit\CategoryMerchandising\Model\BulkOrder;
use KramKit\CategoryMerchandising\Model\BulkReview;
use KramKit\CategoryMerchandising\Model\RuleReview;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Bulk extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::bulk';

    /**
     * @param Context $context
     * @param JsonFactory $results
     * @param BulkReview $review
     * @param BulkManager $manager
     * @param RuleReview $scope
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $results,
        private readonly BulkReview $review,
        private readonly BulkManager $manager,
        private readonly RuleReview $scope,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Require both global publication and bulk approval for all job mutations.
     */
    protected function _isAllowed()
    {
        if (!parent::_isAllowed() || !$this->_authorization->isAllowed(Preview::ADMIN_RESOURCE)) {
            return false;
        }
        return match ($this->getRequest()->getPost('action')) {
            'export', 'preview', 'jobs' => true,
            'queue', 'cancel', 'restore', 'retry' => $this->canWrite(),
            default => false
        };
    }

    /**
     * Send native order details only to an authenticated Admin session.
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            return $result->setData($this->dispatchOrder());
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['message' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Bulk order request failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('Refresh the job list and check the application log.')
            ]);
        }
    }

    /**
     * Return true only when all worker permissions are available.
     */
    private function canWrite(): bool
    {
        foreach (BulkAccess::RIGHTS as $resource) {
            if (!$this->_authorization->isAllowed($resource)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Bind all input to the selected scope and the authenticated actor.
     */
    private function dispatchOrder(): array
    {
        $scope = $this->scope->selection($this->integer('category'), $this->integer('store'));
        $action = $this->text('action');
        $actor = (int)$this->_auth->getUser()->getId();
        if ($action === 'export') {
            return $this->review->export($scope);
        }
        if ($action === 'preview') {
            return $this->review->preview(
                $scope,
                $this->csv(),
                $this->text('revision'),
                $this->text('filter'),
                $this->text('q'),
                $this->integer('page')
            );
        }
        $result = [];
        if ($action === 'queue') {
            if ($this->text('confirmed') !== '1') {
                throw new LocalizedException(__('Confirm the global position changes before continuing.'));
            }
            $result = $this->manager->queue(
                $scope,
                $this->csv(),
                $this->text('revision'),
                $this->text('reason'),
                $actor
            );
        } elseif ($action !== 'jobs') {
            $result = $this->manager->change($scope, $this->integer('id'), $action, $actor);
        }
        return $result + $this->manager->jobs($scope, $this->canWrite());
    }

    /**
     * Multipart transport inserts CR before LF. Normalize record separators before hashing.
     */
    private function csv(): string
    {
        $csv = $this->text('csv');
        if (strlen($csv) > BulkOrder::MAX_BYTES + BulkOrder::LIMIT + 1) {
            throw new LocalizedException(__('The CSV file exceeds 8 MiB.'));
        }
        return str_replace("\r\n", "\n", $csv);
    }

    /**
     * Reject non-scalar request fields.
     *
     * @param string $key
     */
    private function text(string $key): string
    {
        $value = $this->getRequest()->getPost($key);
        if (!is_string($value)) {
            throw new LocalizedException(__('Check the submitted bulk order fields.'));
        }
        return $value;
    }

    /**
     * Read a bounded positive identifier.
     *
     * @param string $key
     */
    private function integer(string $key): int
    {
        $value = $this->text($key);
        if (!ctype_digit($value) || strlen($value) > 10 || (int)$value < 1 || (int)$value > 4294967295) {
            throw new LocalizedException(__('Check the category, store, job and page numbers.'));
        }
        return (int)$value;
    }
}
