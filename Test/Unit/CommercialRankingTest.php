<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\CommercialRanking;
use KramKit\CategoryMerchandising\Model\Planner;
use KramKit\CategoryMerchandising\Model\Proposal;
use KramKit\CategoryMerchandising\Model\SalesSignals;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CommercialRankingTest extends TestCase
{
    private function selection(string $strategy, array $pins = [], bool $available = false): Selection
    {
        return new Selection(json_encode([
            'category' => 3, 'store' => 2, 'strategy' => $strategy, 'availableFirst' => $available,
            'pins' => $pins, 'restore' => false
        ], JSON_THROW_ON_ERROR));
    }

    private function products(): array
    {
        $products = [];
        foreach ([13, 4, 8, 7] as $id) {
            $products[] = [
                'id' => $id, 'position' => 10 * (count($products) + 1), 'name' => 'Châle ' . $id,
                'created_at' => '2025-02-01 12:00:00', 'available' => $id !== 8
            ];
        }
        return ['storeId' => 2, 'products' => $products];
    }

    public function testNonCommercialPreviewNeverReadsOrders(): void
    {
        $auth = $this->createMock(AuthorizationInterface::class);
        $auth->expects(self::never())->method('isAllowed');
        $source = $this->createMock(SalesSignals::class);
        $source->expects(self::never())->method('read');
        $ranking = new CommercialRanking($auth, $source);
        self::assertSame($this->products(), $ranking->apply($this->selection('name'), $this->products()));
    }

    #[DataProvider('missingGrants')]
    public function testChecksPermissionsBeforeSalesQuery(string $denied): void
    {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturnCallback(static fn(string $id): bool => $id !== $denied);
        $source = $this->createMock(SalesSignals::class);
        $source->expects(self::never())->method('read');
        $this->expectException(LocalizedException::class);
        (new CommercialRanking($auth, $source))->apply($this->selection('units'), $this->products());
    }

    public static function missingGrants(): iterable
    {
        yield ['KramKit_CategoryMerchandising::preview'];
        yield ['KramKit_CategoryMerchandising::sales'];
    }

    #[DataProvider('orders')]
    public function testRanksOnlyUnpinnedProductsAndBindsTheExactTotals(
        string $strategy,
        array $pins,
        bool $available,
        array $expected
    ): void {
        $auth = $this->createStub(AuthorizationInterface::class);
        $auth->method('isAllowed')->willReturn(true);
        $source = $this->createMock(SalesSignals::class);
        $source->expects(self::once())->method('read')->with(2, [13, 4, 8, 7])->willReturn([
            'from' => '2026-08-01 00:00:00', 'until' => '2026-08-31 00:00:00', 'currency' => 'EUR',
            'products' => [
                13 => ['units' => 0, 'revenue' => 0, 'refunds' => 0],
                4 => ['units' => 20000, 'revenue' => 300000, 'refunds' => 5000],
                8 => ['units' => 35000, 'revenue' => 290000, 'refunds' => 0],
                7 => ['units' => 20000, 'revenue' => 300001, 'refunds' => 0]
            ]
        ]);
        $selection = $this->selection($strategy, $pins, $available);
        $catalog = (new CommercialRanking($auth, $source))->apply($selection, $this->products());
        $proposal = new Proposal(new Planner());
        $board = $proposal->build($selection, $catalog, []);
        self::assertSame($expected, array_column($board['products'], 'id'));
        self::assertSame(3, $board['period']['positive']);
        $catalog['products'][1]['sales']['refunds']++;
        self::assertNotSame($board['revision'], $proposal->build($selection, $catalog, [])['revision']);
    }

    public static function orders(): iterable
    {
        yield 'stable unit ties' => ['units', [], false, [8, 4, 7, 13]];
        yield 'fractional net revenue' => ['revenue', [], false, [7, 4, 8, 13]];
        yield 'availability' => ['units', [], true, [4, 7, 13, 8]];
        yield 'absolute pin' => ['revenue', [8 => 1], true, [8, 7, 4, 13]];
    }
}
