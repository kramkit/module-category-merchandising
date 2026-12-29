<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\BulkOrder;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BulkOrderTest extends TestCase
{
    public function testPlacesSparsePinsAndPreservesRelativeOrderOfUnpinnedProducts(): void
    {
        $result = (new BulkOrder())->plan(
            self::products(),
            "\xEF\xBB\xBF\"sku\",\"slot\"\r\n\"Écharpe, bleue\",\"2\"\r\n001,5"
        );

        self::assertSame([
            'errors' => [],
            'errorCount' => 0,
            'targets' => [11 => 1, 40 => 2, 19 => 3, 23 => 4, 8 => 5, 50 => 6],
            'pins' => [40 => 2, 8 => 3]
        ], $result);
    }

    public function testPreservesGapsAndTiesWhenSparsePinsLeaveOrderUnchanged(): void
    {
        $result = (new BulkOrder())->plan(self::products(), "sku,slot\n001,1\n1,2\n");

        self::assertSame(0, $result['errorCount']);
        self::assertSame([8 => -3, 11 => -3, 19 => 4, 23 => 12, 40 => 20, 50 => 20], $result['targets']);
        self::assertSame([8 => 2, 11 => 3], $result['pins']);
    }

    public function testExportRoundTripsExactSkusInCurrentOrder(): void
    {
        $bulkOrder = new BulkOrder();
        $csv = $bulkOrder->export(self::products());

        self::assertSame(
            "sku,slot\r\n\"001\",1\r\n\"1\",2\r\n\"Polo\",3\r\n\"茶\"\"杯\",4\r\n"
                . "\"Écharpe, bleue\",5\r\n\"Straße \\ Tasche\",6\r\n",
            $csv
        );
        self::assertSame(
            [
                'errors' => [],
                'errorCount' => 0,
                'targets' => [8 => -3, 11 => -3, 19 => 4, 23 => 12, 40 => 20, 50 => 20],
                'pins' => [8 => 2, 11 => 3, 19 => 4, 23 => 5, 40 => 6, 50 => 7]
            ],
            $bulkOrder->plan(self::products(), $csv)
        );
    }

    public function testAcceptsHeaderOnlyForAnEmptyCategory(): void
    {
        $bulkOrder = new BulkOrder();

        self::assertSame(
            ['errors' => [], 'errorCount' => 0, 'targets' => [], 'pins' => []],
            $bulkOrder->plan([], $bulkOrder->export([]))
        );
    }

    public function testRejectsDuplicateAndInvalidPinsWithoutReturningAnyPlan(): void
    {
        $result = (new BulkOrder())->plan(
            self::products(),
            "sku,slot\n001,2\n001,3\n1,2\nUnknown,3\nPolo,0\nPolo,9999999999999999999999\nPolo,7\n"
                . "Polo,+3\nPolo,2.0\nPolo, 3\n,3\npolo,4\nPolo,3\n"
        );

        self::assertSame(range(3, 13), array_column($result['errors'], 'line'));
        self::assertStringContainsString('SKU already appears on line 2', $result['errors'][0]['message']);
        self::assertStringContainsString('slot already appears on line 2', $result['errors'][1]['message']);
        self::assertSame(11, $result['errorCount']);
        self::assertSame([], $result['targets']);
        self::assertSame([], $result['pins']);
    }

    public function testRejectsMalformedRowsAndPreservesPhysicalLineNumbers(): void
    {
        $result = (new BulkOrder())->plan(
            self::products(),
            "sku,slot\r\n\n001,1,extra\r\n001,1,\"extra\ncell\"\n\"001\"oops,1\r\n0\"01,1\r\n"
                . "\"Écharpe\nbleue\",1\r\n\"001,1"
        );

        self::assertSame([2, 3, 4, 6, 7, 8, 10], array_column($result['errors'], 'line'));
        self::assertSame(7, $result['errorCount']);
        self::assertStringContainsString('control character', $result['errors'][5]['message']);
    }

    public function testReportsOnlyTheFirstHundredErrorsAndCountsTheRest(): void
    {
        $result = (new BulkOrder())->plan(self::products(), "sku,slot\n" . str_repeat("unknown,1\n", 135));

        self::assertSame(135, $result['errorCount']);
        self::assertSame(range(2, 101), array_column($result['errors'], 'line'));
    }

    public function testRejectsHeaderWithoutData(): void
    {
        $plan = (new BulkOrder())->plan(self::products(), "sku,slot\n");
        self::assertSame(1, $plan['errorCount']);
        self::assertSame(2, $plan['errors'][0]['line']);
        self::assertSame([], $plan['targets']);
    }

    #[DataProvider('invalidFiles')]
    public function testRejectsInvalidFile(string $csv, string $message): void
    {
        $result = (new BulkOrder())->plan(self::products(), $csv);

        self::assertSame(1, $result['errorCount']);
        self::assertSame(1, $result['errors'][0]['line']);
        self::assertStringContainsString($message, $result['errors'][0]['message']);
        self::assertSame([], $result['targets']);
        self::assertSame([], $result['pins']);
    }

    public static function invalidFiles(): iterable
    {
        yield 'missing header' => ['', 'header'];
        yield 'wrong delimiter' => ["sku;slot\n", 'header'];
        yield 'unknown header' => ["SKU,slot\n", 'header'];
        yield 'invalid UTF-8' => ["sku,slot\n\xFF,1", 'UTF-8'];
        yield 'oversized file' => [str_repeat('a', BulkOrder::MAX_BYTES + 1), '8 MiB'];
    }

    #[DataProvider('unsafeSkus')]
    public function testRefusesUnsafeSpreadsheetExports(string $sku, string $message): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new BulkOrder())->export([['id' => 1, 'sku' => $sku, 'position' => 0]]);
    }

    public static function unsafeSkus(): iterable
    {
        yield 'formula' => ['=1+1', 'cannot be exported safely'];
        yield 'offset formula' => [' +1', 'cannot be exported safely'];
        yield 'format character' => ["\u{FEFF}@formula", 'cannot be exported safely'];
        yield 'full-width operator' => ['－product', 'cannot be exported safely'];
        yield 'control character' => ["Polo\tshirt", 'control character'];
        yield 'multiline SKU' => ["Polo\nshirt", 'control character'];
        yield 'null character' => ["Polo\0shirt", 'control character'];
    }

    public function testMovesProductsAtTheCategoryLimit(): void
    {
        $products = [];
        for ($id = 1; $id <= BulkOrder::LIMIT; $id++) {
            $products[] = ['id' => $id, 'sku' => 'item-' . $id, 'position' => $id * 2];
        }

        $result = (new BulkOrder())->plan(
            $products,
            "sku,slot\nitem-" . BulkOrder::LIMIT . ",1\nitem-1," . BulkOrder::LIMIT
        );

        self::assertSame(0, $result['errorCount']);
        self::assertCount(BulkOrder::LIMIT, $result['targets']);
        self::assertSame(1, $result['targets'][BulkOrder::LIMIT]);
        self::assertSame(2, $result['targets'][2]);
        self::assertSame(BulkOrder::LIMIT - 1, $result['targets'][BulkOrder::LIMIT - 1]);
        self::assertSame(BulkOrder::LIMIT, $result['targets'][1]);
    }

    public function testRejectsAnUnorderedCatalog(): void
    {
        $this->expectException(LocalizedException::class);
        (new BulkOrder())->plan(array_reverse(self::products()), "sku,slot\n");
    }

    private static function products(): array
    {
        return [
            ['id' => 8, 'sku' => '001', 'position' => -3],
            ['id' => 11, 'sku' => '1', 'position' => -3],
            ['id' => 19, 'sku' => 'Polo', 'position' => 4],
            ['id' => 23, 'sku' => '茶"杯', 'position' => 12],
            ['id' => 40, 'sku' => 'Écharpe, bleue', 'position' => 20],
            ['id' => 50, 'sku' => 'Straße \\ Tasche', 'position' => 20]
        ];
    }
}
