<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\ListingProjection;
use PHPUnit\Framework\TestCase;

class ListingProjectionTest extends TestCase
{
    private static function product(
        int $id,
        int $position,
        int $target,
        string $status = 'available',
        bool $pinned = false,
        array $variants = []
    ): array {
        return [
            'id' => $id,
            'sku' => 'SKU-' . $id,
            'position' => $position,
            'target' => $target,
            'status' => $status,
            'pinned' => $pinned,
            'variants' => $variants,
        ];
    }

    private static function listing(int $id, int $position): array
    {
        return ['id' => $id, 'sku' => 'SKU-' . $id, 'name' => 'Product ' . $id, 'position' => $position];
    }

    public function testEmptyListingDoesNotInventProducts(): void
    {
        $projection = new ListingProjection();
        $empty = $projection->project([], [], 'position');
        self::assertSame([], $empty['current']);
        self::assertSame([], $empty['projected']);
        self::assertSame([], $empty['issues']);

        $result = $projection->project([self::product(1, 10, 1, 'available', true)], [], 'position');
        self::assertSame([], $result['current']);
        self::assertSame([], $result['projected']);
        self::assertSame(['pin'], $result['issues']);
    }

    public function testIncompleteSearchCannotEstablishThatAPinIsMissing(): void
    {
        $projection = new ListingProjection();
        $products = [self::product(1, 1, 2), self::product(2, 2, 1, 'available', true)];
        foreach ([[], [self::listing(1, 1)]] as $items) {
            $result = $projection->project($products, $items, 'position', false);
            self::assertNotContains('pin', $result['issues']);
            self::assertSame([], $result['absent']);
            self::assertSame([], $result['projected']);
            self::assertSame([], $result['leaving']);
            self::assertCount(count($items), $result['current']);
        }
        $products[1]['status'] = 'unsalable';
        self::assertContains('pin', $projection->project($products, [], 'position', false)['issues']);
    }

    public function testProductsOutsideCurrentFirstPageCanMoveIntoProjection(): void
    {
        $products = [];
        $listing = [];
        for ($id = 1; $id <= 15; $id++) {
            $products[] = self::product($id, $id * 10, $id === 15 ? 0 : $id * 10);
            $listing[] = self::listing($id, $id * 10);
        }

        $result = (new ListingProjection())->project($products, $listing, 'position');
        self::assertSame(range(1, 12), array_column($result['current'], 'id'));
        self::assertSame([15, ...range(1, 11)], array_column($result['projected'], 'id'));
        self::assertFalse($result['projected'][0]['inherited']);
        self::assertSame('SKU-15', $result['projected'][0]['sku']);
        self::assertSame('Product 15', $result['projected'][0]['name']);
        self::assertSame([], $result['issues']);
    }

    public function testPositionTiesKeepNativeOrderAndAreReported(): void
    {
        $products = [self::product(1, 10, 5), self::product(2, 20, 5), self::product(3, 30, 2)];
        $listing = [self::listing(2, 20), self::listing(1, 10), self::listing(3, 30)];
        $result = (new ListingProjection())->project($products, $listing, 'position');

        self::assertSame([2, 1, 3], array_column($result['current'], 'id'));
        self::assertSame([3, 2, 1], array_column($result['projected'], 'id'));
        self::assertContains('ties', $result['issues']);
    }

    public function testNonPositionSortPreservesNativeOrder(): void
    {
        $products = [self::product(1, 10, 50), self::product(2, 20, 1)];
        $listing = [self::listing(1, 10), self::listing(2, 20)];
        $result = (new ListingProjection())->project($products, $listing, 'name');

        self::assertSame([1, 2], array_column($result['current'], 'id'));
        self::assertSame([1, 2], array_column($result['projected'], 'id'));
        self::assertContains('sort', $result['issues']);
        self::assertNotContains('ties', $result['issues']);
    }

    public function testInheritedStalePinnedAndVariantIssues(): void
    {
        $products = [
            self::product(1, 10, 40, 'available', false, ['CHILD-1']),
            self::product(2, 20, 2, 'unsalable', true),
            self::product(3, 30, 3, 'disabled', true),
        ];
        $listing = [self::listing(1, 11), self::listing(9, 25)];
        $result = (new ListingProjection())->project($products, $listing, 'position');

        self::assertSame([1, 9], array_column($result['current'], 'id'));
        self::assertSame([9, 1], array_column($result['projected'], 'id'));
        self::assertTrue($result['current'][1]['inherited']);
        self::assertTrue($result['projected'][0]['inherited']);
        self::assertFalse($result['current'][0]['inherited']);
        self::assertEqualsCanonicalizing(['inherited', 'stale', 'pin', 'variants'], $result['issues']);
    }

    public function testPinnedVisibleButUnavailableProductIsReported(): void
    {
        $products = [self::product(1, 10, 10, 'hidden', true)];
        $listing = [self::listing(1, 10)];
        $result = (new ListingProjection())->project($products, $listing, 'position');

        self::assertSame([1], array_column($result['projected'], 'id'));
        self::assertContains('pin', $result['issues']);
        self::assertNotContains('stale', $result['issues']);
    }
}
