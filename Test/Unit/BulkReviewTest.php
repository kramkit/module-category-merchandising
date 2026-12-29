<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\BulkOrder;
use KramKit\CategoryMerchandising\Model\BulkReview;
use KramKit\CategoryMerchandising\Model\Catalog;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class BulkReviewTest extends TestCase
{
    private const CSV = "sku,slot\nS-125,1\nS-1,125\n";

    private function scope(): Selection
    {
        return new Selection(
            '{"category":5,"store":1,"strategy":"current","availableFirst":false,"pins":[],"restore":false}'
        );
    }

    private function review(string $baseline = 'original'): BulkReview
    {
        $products = [];
        foreach (range(1, 125) as $id) {
            $products[] = ['id' => $id, 'position' => $id * 10, 'sku' => 'S-' . $id];
        }
        $review = $this->getMockBuilder(BulkReview::class)
            ->setConstructorArgs([
                $this->createStub(ResourceConnection::class),
                $this->createStub(Catalog::class),
                new BulkOrder(),
                $this->createStub(RuleStorage::class)
            ])->onlyMethods(['snapshot', 'blockers'])->getMock();
        $review->expects($this->atLeastOnce())->method('snapshot')->willReturn([
            'products' => $products, 'name' => 'Outdoor', 'baseline' => $baseline
        ]);
        $review->method('blockers')->willReturn([]);
        return $review;
    }

    public function testFiltersAndPaginationRetainTheEntireApproval(): void
    {
        $review = $this->review();
        $first = $review->preview($this->scope(), self::CSV);
        self::assertSame(3, $first['pages']);
        self::assertSame(2, $first['moved']);
        self::assertSame(125, $first['writes']);
        self::assertCount(50, $first['rows']);
        self::assertSame('S-125', $first['rows'][0]['sku']);
        self::assertArrayNotHasKey('targets', $first);
        $revision = $first['revision'];
        $last = $review->preview($this->scope(), self::CSV, $revision, 'all', '', 3);
        self::assertCount(25, $last['rows']);
        self::assertSame('S-1', $last['rows'][24]['sku']);
        self::assertSame(125, $last['rows'][24]['target']);
        self::assertSame(10, $last['rows'][24]['position']);
        $pins = $review->preview($this->scope(), self::CSV, $revision, 'pinned', 's-1');
        self::assertSame([2, 3], array_column($pins['rows'], 'line'));
        self::assertSame(2, $pins['matches']);
        self::assertSame($revision, $pins['revision']);
        self::assertSame(125, $pins['writes']);
        $untouched = $review->preview($this->scope(), self::CSV, $revision, 'moved', 'S-90');
        self::assertSame(0, $untouched['matches']);
        self::assertSame([], $untouched['rows']);
    }

    public function testChangingCatalogRequiresANewReview(): void
    {
        $revision = $this->review()->preview($this->scope(), self::CSV)['revision'];
        $this->expectException(LocalizedException::class);
        $this->review('new link')->build($this->scope(), self::CSV, $revision, true);
    }

    public function testChangingAnUnpinnedRowInvalidatesReviewEvenWhenTheOrderMatches(): void
    {
        $review = $this->review();
        $revision = $review->preview($this->scope(), self::CSV)['revision'];
        $this->expectException(LocalizedException::class);
        $review->build($this->scope(), self::CSV . "S-30,30\n", $revision, true);
    }

    public function testErrorsAreNeverPublishable(): void
    {
        $response = $this->review()->preview($this->scope(), "sku,slot\nS-1,1\nS-1,2\n");
        self::assertSame(1, $response['errorCount']);
        self::assertArrayNotHasKey('revision', $response);
        self::assertArrayNotHasKey('rows', $response);
    }
}
