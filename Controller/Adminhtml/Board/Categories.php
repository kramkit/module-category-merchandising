<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Controller\Adminhtml\Board;

use KramKit\CategoryMerchandising\Model\CategorySearch;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Categories extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_CategoryMerchandising::preview';

    /**
     * @param Context $context
     * @param JsonFactory $results
     * @param CategorySearch $search
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $results,
        private readonly CategorySearch $search,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Return private category results for an authenticated admin POST.
     */
    public function execute(): Json
    {
        $result = $this->results->create();
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            $store = $this->number('store', 1);
            $parent = $this->number('parent', 0);
            $after = $this->number('after', 0);
            $query = $this->getRequest()->getPost('query') ?? '';
            if (!is_string($query) || strlen($query) > 400) {
                throw new LocalizedException(__('Enter a category name or ID of up to 100 characters.'));
            }
            return $result->setData($this->search->search($store, $parent, trim($query), $after));
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['message' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Category search failed.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('Category search failed. Please try again.')
            ]);
        }
    }

    /**
     * Parse a bounded nonnegative integer from the POST body.
     *
     * @param string $key
     * @param int $minimum
     * @return int
     * @throws LocalizedException
     */
    private function number(string $key, int $minimum): int
    {
        $value = $this->getRequest()->getPost($key) ?? (string)$minimum;
        if (!is_string($value) || strlen($value) > 10 || !ctype_digit($value)
            || (int)$value < $minimum || (int)$value > 4294967295
        ) {
            throw new LocalizedException(__('Choose an active store view and a valid category search.'));
        }
        return (int)$value;
    }
}
