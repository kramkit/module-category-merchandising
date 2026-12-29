<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Model;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Indexer\Product\Category\Processor as AssignmentProcessor;
use Magento\Catalog\Model\Product;
use Magento\CatalogSearch\Model\Indexer\Fulltext\Processor as SearchProcessor;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Indexer\CacheContextFactory;
use Psr\Log\LoggerInterface;

/**
 * Honor scheduled indexers and distinguish refresh problems from a failed write.
 */
class Refresh
{
    /**
     * Use Magento index processors and tag-based cache invalidation.
     *
     * @param AssignmentProcessor $assignments
     * @param SearchProcessor $search
     * @param CacheContextFactory $contexts
     * @param ManagerInterface $events
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly AssignmentProcessor $assignments,
        private readonly SearchProcessor $search,
        private readonly CacheContextFactory $contexts,
        private readonly ManagerInterface $events,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Both scheduled processors rely on link changelogs and skip synchronous ID processing.
     */
    public function scheduled(): bool
    {
        return $this->assignments->isIndexerScheduled() && $this->search->isIndexerScheduled();
    }

    /**
     * Report whether the committed order still requires a scheduled or manual refresh.
     *
     * @param array $path
     * @param array $ids
     */
    public function execute(array $path, array $ids): string
    {
        try {
            // Category links are indexed by product ID. The category path is only for cache tags.
            $this->assignments->reindexList($ids);
            $this->search->reindexList($ids);
            $tags = $this->contexts->create();
            $tags->registerEntities(Category::CACHE_TAG, $path);
            $tags->registerEntities(Product::CACHE_PRODUCT_CATEGORY_TAG, $path);
            $this->events->dispatch('clean_cache_by_tags', ['object' => $tags]);
            if (!$this->assignments->getIndexer()->isValid() || !$this->search->getIndexer()->isValid()) {
                return 'invalid';
            }
            return $this->assignments->isIndexerScheduled() || $this->search->isIndexerScheduled()
                ? 'scheduled' : 'ready';
        } catch (\Throwable $error) {
            $this->logger->error('Category merchandising refresh failed after commit.', ['exception' => $error]);
            return 'failed';
        }
    }
}
