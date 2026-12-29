<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\CampaignClock;
use KramKit\CategoryMerchandising\Model\Planner;
use KramKit\CategoryMerchandising\Model\SalesSignals;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SalesSignalsTest extends TestCase
{
    public function testWindowUsesCompleteStoreDaysAcrossDaylightSaving(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $store = $this->createStub(Store::class);
        $store->method('getBaseCurrencyCode')->willReturn('USD');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::once())->method('getStore')->with(4)->willReturn($store);
        $clock = $this->createMock(CampaignClock::class);
        $clock->expects(self::once())->method('zone')->with(4)->willReturn('America/New_York');
        $clock->method('now')->willReturn('2026-03-18 01:00:00');

        self::assertSame([
            'from' => '2026-02-15 05:00:00',
            'until' => '2026-03-17 04:00:00',
            'currency' => 'USD',
            'products' => []
        ], (new SalesSignals($resource, $stores, $clock))->read(4, []));
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidScopeWithoutQuery(int $storeId, array $productIds, string $message): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->expects(self::never())->method('getConnection');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->expects(self::never())->method('getStore');
        $clock = $this->createStub(CampaignClock::class);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage($message);
        (new SalesSignals($resource, $stores, $clock))->read($storeId, $productIds);
    }

    public static function invalidInputs(): iterable
    {
        yield 'admin store' => [0, [2], 'Select a storefront view'];
        yield 'too many products' => [1, range(1, Planner::LIMIT + 1), 'supports up to'];
        yield 'nonpositive product' => [1, [0], 'valid product IDs'];
        yield 'untyped product' => [1, ['3'], 'valid product IDs'];
    }
}
