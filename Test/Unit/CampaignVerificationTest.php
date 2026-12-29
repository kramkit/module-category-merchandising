<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\CampaignVerification;
use KramKit\CategoryMerchandising\Model\Catalog;
use KramKit\CategoryMerchandising\Model\NativeListing;
use KramKit\CategoryMerchandising\Model\Refresh;
use KramKit\CategoryMerchandising\Model\RuleReview;
use KramKit\CategoryMerchandising\Model\Selection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CampaignVerificationTest extends TestCase
{
    private static function entry(): array
    {
        return [
            'categoryId' => 9,
            'mode' => 'primary',
            'selected' => 'A',
            'refreshIds' => [1, 2],
            'snapshot' => [
                'path' => [1, 2, 9],
                'views' => [2 => 'English', 3 => 'German'],
                'primary' => [1 => 1, 2 => 2]
            ]
        ];
    }

    private static function facts(): array
    {
        return [
            'active' => true,
            'sort' => 'position',
            'products' => [['id' => 1, 'available' => true], ['id' => 2, 'available' => true]]
        ];
    }

    private static function listing(): array
    {
        return [
            'issues' => [],
            'items' => [
                ['id' => 1, 'sku' => 'A', 'position' => 1],
                ['id' => 2, 'sku' => 'B', 'position' => 2]
            ]
        ];
    }

    private function verifier(
        string $refreshStatus,
        array $factsByStore,
        array $listingsByStore,
        int $listingCalls
    ): CampaignVerification {
        $refresh = $this->createMock(Refresh::class);
        $refresh->expects(self::once())->method('execute')->with([1, 2, 9], [1, 2])->willReturn($refreshStatus);
        $context = $this->createStub(RuleReview::class);
        $context->method('selection')->willReturnCallback(
            static fn (int $category, int $store): Selection => new Selection(json_encode([
                'category' => $category, 'store' => $store, 'strategy' => 'current',
                'availableFirst' => false, 'pins' => [], 'restore' => false
            ], JSON_THROW_ON_ERROR))
        );
        $catalog = $this->createStub(Catalog::class);
        $catalog->method('read')->willReturnCallback(
            static function (
                Selection $selection,
                array $positions,
                array $attributes,
                bool $images
            ) use ($factsByStore): array {
                self::assertSame(9, $selection->categoryId);
                self::assertSame([1 => 1, 2 => 2], $positions);
                self::assertSame([], $attributes);
                self::assertFalse($images);
                return $factsByStore[$selection->storeId];
            }
        );
        $listing = $this->createMock(NativeListing::class);
        $listing->expects(self::exactly($listingCalls))->method('read')->willReturnCallback(
            static function (int $category, int $store, string $sort) use ($listingsByStore): array {
                self::assertSame(9, $category);
                self::assertSame('position', $sort);
                return $listingsByStore[$store];
            }
        );
        return new CampaignVerification($refresh, $listing, $catalog, $context);
    }

    public function testVerifiesAllViewsAfterRefresh(): void
    {
        $verifier = $this->verifier(
            'scheduled',
            [2 => self::facts(), 3 => self::facts()],
            [2 => self::listing(), 3 => self::listing()],
            2
        );
        self::assertSame('verified', $verifier->check(self::entry())[0]);
    }

    public function testWaitsWhenALaterViewIsStale(): void
    {
        $stale = array_replace(self::listing(), ['issues' => ['stale']]);
        $verifier = $this->verifier(
            'ready',
            [2 => self::facts(), 3 => self::facts()],
            [2 => self::listing(), 3 => $stale],
            2
        );
        self::assertSame('pending', $verifier->check(self::entry())[0]);
    }

    #[DataProvider('refreshFailures')]
    public function testInvalidRefreshDoesNotInspectTheListing(string $status): void
    {
        $verifier = $this->verifier($status, [], [], 0);
        self::assertSame('pending', $verifier->check(self::entry())[0]);
    }

    public static function refreshFailures(): iterable
    {
        yield ['failed'];
        yield ['invalid'];
    }

    #[DataProvider('scopeFailures')]
    public function testScopeRequiresReview(array $changes): void
    {
        $verifier = $this->verifier('ready', [2 => array_replace(self::facts(), $changes)], [], 0);
        self::assertSame('review', $verifier->check(self::entry())[0]);
    }

    public static function scopeFailures(): iterable
    {
        yield 'inactive category' => [['active' => false]];
        yield 'alternate default sort' => [['sort' => 'name']];
    }

    #[DataProvider('listingIssues')]
    public function testListingIssuesRequireReviewOrWait(string $issue, string $expected): void
    {
        $listing = array_replace(self::listing(), ['issues' => [$issue]]);
        $verifier = $this->verifier('ready', [2 => self::facts()], [2 => $listing], 1);
        self::assertSame($expected, $verifier->check(self::entry())[0]);
    }

    public static function listingIssues(): iterable
    {
        yield 'inactive' => ['inactive', 'review'];
        yield 'external provider' => ['provider', 'review'];
        yield 'limited' => ['limited', 'review'];
        yield 'stale index' => ['stale', 'pending'];
    }

    #[DataProvider('incompleteListings')]
    public function testWaitsForExpectedAvailableProductsAndSelectedSku(array $items): void
    {
        $listing = ['issues' => [], 'items' => $items];
        $verifier = $this->verifier('ready', [2 => self::facts()], [2 => $listing], 1);
        self::assertSame('pending', $verifier->check(self::entry())[0]);
    }

    public static function incompleteListings(): iterable
    {
        yield 'empty' => [[]];
        yield 'missing available product' => [[['id' => 1, 'sku' => 'A', 'position' => 1]]];
        yield 'stale position' => [[
            ['id' => 1, 'sku' => 'A', 'position' => 1],
            ['id' => 2, 'sku' => 'B', 'position' => 9]
        ]];
        yield 'wrong selected SKU' => [[
            ['id' => 1, 'sku' => 'WRONG', 'position' => 1],
            ['id' => 2, 'sku' => 'B', 'position' => 2]
        ]];
    }

    public function testUnavailableProductsNeedNotAppearInGuestListing(): void
    {
        $facts = self::facts();
        $facts['products'][1]['available'] = false;
        $listing = ['issues' => [], 'items' => [['id' => 1, 'sku' => 'A', 'position' => 1]]];
        $verifier = $this->verifier(
            'ready',
            [2 => $facts, 3 => $facts],
            [2 => $listing, 3 => $listing],
            2
        );
        self::assertSame('verified', $verifier->check(self::entry())[0]);
    }
}
