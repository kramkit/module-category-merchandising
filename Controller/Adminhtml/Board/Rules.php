<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\RuleInput;
use KramKit\CategoryMerchandising\Model\RuleManager;
use KramKit\CategoryMerchandising\Model\RuleReview;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Rules extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::rules';

    /**
     * @param Context $context
     * @param JsonFactory $results
     * @param RuleReview $review
     * @param RuleManager $manager
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $results,
        private readonly RuleReview $review,
        private readonly RuleManager $manager,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Apply the publish ACL to every action except the three read-only endpoints.
     */
    protected function _isAllowed()
    {
        $action = $this->getRequest()->getPost('action');
        return parent::_isAllowed() && $this->_authorization->isAllowed(Preview::ADMIN_RESOURCE)
            && (in_array($action, ['load', 'preview', 'previewRestore'], true)
                || ($this->_authorization->isAllowed(Publish::ADMIN_RESOURCE)
                    && $this->_authorization->isAllowed('Magento_Catalog::categories')));
    }

    /**
     * Load, preview or publish a rule for the requested category.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            $selection = $this->review->selection($this->integer('category'), $this->integer('store'));
            $request = $this->getRequest();
            $action = $request->getPost('action');
            if ($action === 'load') {
                return $result->setData($this->review->load($selection));
            }
            $version = $this->integer('version');
            $raw = $request->getPost('rule');
            $input = in_array($action, ['preview', 'apply'], true) ? new RuleInput(is_string($raw) ? $raw : '') : null;
            if ($action === 'preview' || $action === 'previewRestore') {
                return $result->setData($this->manager->preview($selection, $version, $input, $action !== 'preview'));
            }
            $revision = $request->getPost('revision');
            return $result->setData($this->manager->publish(
                $selection,
                $version,
                $input,
                is_string($action) ? $action : '',
                is_string($revision) ? $revision : '',
                $request->getPost('reviewed') === '1',
                (int)$this->_auth->getUser()->getId()
            ));
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['message' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Category rule request failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('Reload the category and check the application log.')
            ]);
        }
    }

    /**
     * Read a bounded unsigned integer without coercing malformed input.
     *
     * @param string $key
     */
    private function integer(string $key): int
    {
        $raw = $this->getRequest()->getPost($key);
        if (!is_string($raw) || strlen($raw) > 10 || !ctype_digit($raw) || (int)$raw > 4294967295) {
            throw new LocalizedException(__('Choose a valid store, category and rule version.'));
        }
        return (int)$raw;
    }
}
