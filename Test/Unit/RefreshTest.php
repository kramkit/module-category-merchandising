<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\Refresh;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Indexer\Product\Category\Processor as AssignmentProcessor;
use Magento\Catalog\Model\Product;
use Magento\CatalogSearch\Model\Indexer\Fulltext\Processor as SearchProcessor;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Indexer\CacheContext;
use Magento\Framework\Indexer\CacheContextFactory;
use Magento\Framework\Indexer\IndexerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RefreshTest extends TestCase
{
    #[DataProvider('indexModes')]
    public function testRefreshReportsModeAndInvalidatesCategoryTags(
        bool $categoryScheduled,
        bool $searchScheduled,
        string $expected,
        bool $searchValid = true
    ): void {
        $path = [2, 7, 9];
        $ids = [31, 42];
        $assignments = $this->createMock(AssignmentProcessor::class);
        $assignments->expects(self::once())->method('reindexList')->with($ids);
        $assignments->method('isIndexerScheduled')->willReturn($categoryScheduled);
        $search = $this->createMock(SearchProcessor::class);
        $search->expects(self::once())->method('reindexList')->with($ids);
        $search->method('isIndexerScheduled')->willReturn($searchScheduled);
        $categoryIndex = $this->createStub(IndexerInterface::class);
        $categoryIndex->method('isValid')->willReturn(true);
        $assignments->method('getIndexer')->willReturn($categoryIndex);
        $searchIndex = $this->createStub(IndexerInterface::class);
        $searchIndex->method('isValid')->willReturn($searchValid);
        $search->method('getIndexer')->willReturn($searchIndex);
        $context = new CacheContext();
        $contexts = $this->createMock(CacheContextFactory::class);
        $contexts->expects(self::once())->method('create')->willReturn($context);
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::once())->method('dispatch')->with(
            'clean_cache_by_tags',
            self::callback(static function (array $data) use ($context, $path): bool {
                self::assertSame($context, $data['object']);
                self::assertSame($path, $context->getRegisteredEntity(Category::CACHE_TAG));
                self::assertSame($path, $context->getRegisteredEntity(Product::CACHE_PRODUCT_CATEGORY_TAG));
                self::assertEqualsCanonicalizing(
                    ['cat_c_2', 'cat_c_7', 'cat_c_9', 'cat_c_p_2', 'cat_c_p_7', 'cat_c_p_9'],
                    $context->getIdentities()
                );
                return true;
            })
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        self::assertSame($expected, (new Refresh($assignments, $search, $contexts, $events, $logger))->execute(
            $path,
            $ids
        ));
    }

    public static function indexModes(): iterable
    {
        yield 'invalid after refresh' => [false, false, 'invalid', false];
        yield 'both immediate' => [false, false, 'ready'];
        yield 'category scheduled' => [true, false, 'scheduled'];
        yield 'search scheduled' => [false, true, 'scheduled'];
        yield 'both scheduled' => [true, true, 'scheduled'];
    }

    public function testPostCommitFailureIsLoggedAndReported(): void
    {
        $error = new \RuntimeException('Index unavailable');
        $assignments = $this->createMock(AssignmentProcessor::class);
        $assignments->expects(self::once())->method('reindexList')->with([31]);
        $search = $this->createMock(SearchProcessor::class);
        $search->expects(self::once())->method('reindexList')->with([31])->willThrowException($error);
        $contexts = $this->createMock(CacheContextFactory::class);
        $contexts->expects(self::never())->method('create');
        $events = $this->createMock(ManagerInterface::class);
        $events->expects(self::never())->method('dispatch');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Category merchandising refresh failed after commit.',
            ['exception' => $error]
        );

        self::assertSame('failed', (new Refresh($assignments, $search, $contexts, $events, $logger))->execute(
            [2, 7],
            [31]
        ));
    }
}
