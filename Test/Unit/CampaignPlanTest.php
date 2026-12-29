<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\CampaignPlan;
use KramKit\CategoryMerchandising\Model\Planner;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CampaignPlanTest extends TestCase
{
    private static function products(): array
    {
        $products = [];
        foreach ([1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D'] as $id => $sku) {
            $products[] = [
                'id' => $id,
                'sku' => $sku,
                'name' => $sku . ' product',
                'position' => $id * 10,
                'status' => 'available',
                'available' => true,
                'created_at' => '2026-01-0' . $id . ' 10:00:00',
                'type' => 'simple'
            ];
        }
        return $products;
    }

    private static function selection(array $changes = []): Selection
    {
        return new Selection(json_encode(array_replace([
            'category' => 3,
            'store' => 1,
            'strategy' => 'current',
            'availableFirst' => false,
            'pins' => [],
            'restore' => false
        ], $changes), JSON_THROW_ON_ERROR));
    }

    private static function definition(string $primary = 'C', string $backup = 'D'): array
    {
        return ['primary' => $primary, 'backup' => $backup];
    }

    public function testBuildsBothScenariosWithOtherPinsIntact(): void
    {
        $plan = (new CampaignPlan(new Planner()))->build(
            self::selection(['pins' => [2 => 3]]),
            self::definition(),
            self::products()
        );
        self::assertSame([3 => 1, 1 => 2, 2 => 3, 4 => 4], $plan['primary']);
        self::assertSame([4 => 1, 1 => 2, 2 => 3, 3 => 4], $plan['backup']);
        self::assertSame([
            ['sku' => 'C', 'name' => 'C product', 'from' => 3, 'to' => 1, 'fallback' => 4],
            ['sku' => 'A', 'name' => 'A product', 'from' => 1, 'to' => 2, 'fallback' => 2],
            ['sku' => 'B', 'name' => 'B product', 'from' => 2, 'to' => 3, 'fallback' => 3],
            ['sku' => 'D', 'name' => 'D product', 'from' => 4, 'to' => 4, 'fallback' => 1]
        ], $plan['rows']);
        self::assertSame([], $plan['warnings']);
        self::assertSame([], $plan['blocked']);
    }

    public function testUsesStrategyAvailabilityAndReplacesPrimaryPin(): void
    {
        $products = self::products();
        $products[0]['available'] = false;
        $products[2]['available'] = false;
        $plan = (new CampaignPlan(new Planner()))->build(
            self::selection(['strategy' => 'newest', 'availableFirst' => true, 'pins' => [3 => 1, 1 => 4]]),
            self::definition(),
            $products
        );
        self::assertSame([3 => 1, 4 => 2, 2 => 3, 1 => 4], $plan['primary']);
        self::assertSame([4 => 1, 2 => 2, 3 => 3, 1 => 4], $plan['backup']);
        self::assertCount(2, $plan['warnings']);
        self::assertSame([], $plan['blocked']);
    }

    public function testPreservesStrictlyIncreasingNativePositions(): void
    {
        $plan = (new CampaignPlan(new Planner()))->build(
            self::selection(),
            self::definition('A', ''),
            self::products()
        );
        self::assertSame([1 => 10, 2 => 20, 3 => 30, 4 => 40], $plan['primary']);
        self::assertSame([], $plan['backup']);
        self::assertSame([null, null, null, null], array_column($plan['rows'], 'fallback'));
        self::assertCount(1, $plan['warnings']);
    }

    public function testNormalizesTiedNativePositionsEvenWhenOrderIsUnchanged(): void
    {
        $products = self::products();
        $products[1]['position'] = 10;
        $plan = (new CampaignPlan(new Planner()))->build(self::selection(), self::definition('A', ''), $products);
        self::assertSame([1 => 1, 2 => 2, 3 => 3, 4 => 4], $plan['primary']);
    }

    public function testBlocksWhenNoProductsAreAvailable(): void
    {
        $products = self::products();
        foreach ($products as &$product) {
            $product['available'] = false;
        }
        unset($product);
        $plan = (new CampaignPlan(new Planner()))->build(
            self::selection(['pins' => [1 => 2]]),
            self::definition(),
            $products
        );
        self::assertCount(1, $plan['blocked']);
        self::assertCount(3, $plan['warnings']);
    }

    public function testBlocksWhenBothCampaignSkusAreUnavailable(): void
    {
        $products = self::products();
        $products[2]['available'] = false;
        $products[3]['available'] = false;
        $plan = (new CampaignPlan(new Planner()))->build(self::selection(), self::definition(), $products);
        self::assertCount(1, $plan['blocked']);
        self::assertCount(2, $plan['warnings']);
    }

    public function testBlocksWhenPrimaryIsUnavailableWithoutBackup(): void
    {
        $products = self::products();
        $products[2]['available'] = false;
        $plan = (new CampaignPlan(new Planner()))->build(self::selection(), self::definition('C', ''), $products);
        self::assertCount(1, $plan['blocked']);
        self::assertCount(2, $plan['warnings']);
    }

    public function testAllowsAvailableBackupWhenPrimaryIsUnavailable(): void
    {
        $products = self::products();
        $products[2]['available'] = false;
        $plan = (new CampaignPlan(new Planner()))->build(self::selection(), self::definition(), $products);
        self::assertSame([], $plan['blocked']);
        self::assertCount(1, $plan['warnings']);
        self::assertSame(4, array_key_first($plan['backup']));
    }

    #[DataProvider('invalidSettings')]
    public function testRejectsConflictingSettings(array $selection, array $definition): void
    {
        $this->expectException(LocalizedException::class);
        (new CampaignPlan(new Planner()))->build(self::selection($selection), $definition, self::products());
    }

    public static function invalidSettings(): iterable
    {
        yield 'restore' => [['restore' => true], self::definition()];
        yield 'primary not assigned' => [[], self::definition('c')];
        yield 'backup not assigned' => [[], self::definition('C', 'missing')];
        yield 'same SKU' => [[], self::definition('C', 'C')];
        yield 'other in first slot' => [['pins' => [1 => 1]], self::definition()];
        yield 'backup in first slot' => [['pins' => [4 => 1]], self::definition()];
        yield 'primary elsewhere' => [['pins' => [3 => 2]], self::definition()];
        yield 'backup elsewhere' => [['pins' => [4 => 2]], self::definition()];
        yield 'unknown pinned product' => [['pins' => [9 => 2]], self::definition()];
        yield 'slot outside category' => [['pins' => [1 => 5]], self::definition()];
        yield 'duplicate slot' => [['pins' => [1 => 2, 2 => 2]], self::definition()];
    }
}
