<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\CampaignAccess;
use KramKit\CategoryMerchandising\Model\CampaignConflict;
use KramKit\CategoryMerchandising\Model\CampaignManager;
use KramKit\CategoryMerchandising\Model\CampaignReview;
use KramKit\CategoryMerchandising\Model\RuleReview;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Campaigns extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::campaign';

    /**
     * @param Context $context
     * @param JsonFactory $results
     * @param CampaignAccess $access
     * @param CampaignManager $manager
     * @param CampaignReview $review
     * @param RuleReview $contextFactory
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $results,
        private readonly CampaignAccess $access,
        private readonly CampaignManager $manager,
        private readonly CampaignReview $review,
        private readonly RuleReview $contextFactory,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Apply action-specific authorization even for a handcrafted request.
     */
    protected function _isAllowed()
    {
        if (!parent::_isAllowed() || !$this->_authorization->isAllowed(Preview::ADMIN_RESOURCE)) {
            return false;
        }
        $permissions = $this->access->permissions();
        return match ($this->getRequest()->getPost('action')) {
            'load', 'inspect' => true,
            'preview', 'create' => $permissions['design'],
            'approve' => $permissions['approve'],
            'schedule' => $permissions['schedule'],
            'cancel' => $permissions['cancel'],
            'stop', 'release', 'retry' => $permissions['recover'],
            default => false
        };
    }

    /**
     * Return private calendar data or a localized problem with the submitted decision.
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            return $result->setData($this->dispatchCampaign());
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode($error instanceof CampaignConflict ? 409 : 422)
                ->setData(['message' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Campaign request failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('Reload the calendar and check the application log.')
            ]);
        }
    }

    /**
     * Bind design requests to the open category and store, ignoring client-supplied permissions.
     */
    private function dispatchCampaign(): array
    {
        $selection = $this->contextFactory->selection($this->integer('category'), $this->integer('store'));
        $action = $this->text('action');
        $actor = (int)$this->_auth->getUser()->getId();
        if ($action === 'load') {
            return $this->manager->calendar($selection, $this->access->permissions());
        }
        if ($action === 'preview' || $action === 'create') {
            $board = new Selection($this->text('selection'));
            if ($board->categoryId !== $selection->categoryId || $board->storeId !== $selection->storeId) {
                throw new CampaignConflict(__('Reload the selected category before continuing.'));
            }
            $definition = $this->text('definition');
            return $action === 'preview'
                ? $this->review->build($board, $definition)['preview']
                : $this->manager->create($board, $definition, $this->text('revision'), $actor);
        }
        $id = $this->integer('id');
        $version = $this->integer('version');
        return $action === 'inspect' ? $this->manager->inspect($selection, $id, $version)
            : $this->manager->change($selection, $id, $version, $action, $this->access->permissions(), $actor);
    }

    /**
     * Reject array inputs in scalar POST fields.
     *
     * @param string $key
     */
    private function text(string $key): string
    {
        $value = $this->getRequest()->getPost($key);
        if (!is_string($value)) {
            throw new LocalizedException(__('Check the campaign request.'));
        }
        return $value;
    }

    /**
     * Read a positive bounded database identifier.
     *
     * @param string $key
     */
    private function integer(string $key): int
    {
        $value = $this->text($key);
        if (!ctype_digit($value) || strlen($value) > 10 || (int)$value < 1 || (int)$value > 4294967295) {
            throw new LocalizedException(__('Check the campaign, store and category identifiers.'));
        }
        return (int)$value;
    }
}
