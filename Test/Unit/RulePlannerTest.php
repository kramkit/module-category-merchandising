<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\RulePlanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RulePlannerTest extends TestCase
{
    private static function rule(array $changes = []): array
    {
        return array_replace([
            'name' => 'Seasonal selection',
            'source' => 12,
            'mode' => 'all',
            'conditions' => [['field' => 'sku', 'operator' => 'prefix', 'value' => 'SKU-']],
            'minimum' => 0,
            'exclude' => [],
            'keep' => [],
            'boost' => [],
            'demote' => [],
            'locks' => [],
            'automatic' => true
        ], $changes);
    }

    private static function product(int $id, array $changes = []): array
    {
        return array_replace([
            'id' => $id,
            'name' => 'Product ' . $id,
            'sku' => 'SKU-' . $id,
            'type' => 'simple',
            'manufacturer' => '7',
            'price' => '19.9900',
            'status' => 'available',
            'available' => true,
            'created_at' => '2026-06-15 12:00:00',
            'coverage' => null
        ], $changes);
    }

    private static function products(int $count): array
    {
        $products = [];
        for ($id = 1; $id <= $count; $id++) {
            $products[$id] = self::product($id);
        }
        return $products;
    }

    public function testRepeatedPlanPreservesSparsePositionsAndOwnership(): void
    {
        $planner = new RulePlanner();
        $current = [1 => 10, 2 => 30, 3 => 90];
        $products = self::products(3);
        $result = $planner->plan(self::rule(), $products, $current, [1, 2, 3], [2, 3], []);

        self::assertSame([], $result['blocked']);
        self::assertSame($current, $result['after']);
        self::assertEqualsCanonicalizing([2, 3], $result['owned']);
        self::assertSame(0, $result['counts']['added']);
        self::assertSame(0, $result['counts']['removed']);
        self::assertSame(0, $result['counts']['moved']);

        $again = $planner->plan(self::rule(), $products, $result['after'], [1, 2, 3], $result['owned'], []);
        self::assertSame($result['after'], $again['after']);
        self::assertEqualsCanonicalizing($result['owned'], $again['owned']);
        self::assertSame(0, $again['counts']['added']);
        self::assertSame(0, $again['counts']['removed']);
        self::assertSame(0, $again['counts']['moved']);
    }

    #[DataProvider('conditionCases')]
    public function testConditionEvaluation(array $conditions, string $mode, array $expected): void
    {
        $products = [
            1 => self::product(1, ['name' => 'Red Coat', 'price' => '10.0000']),
            2 => self::product(2, ['name' => 'Blue Coat', 'price' => '20.0000']),
            3 => self::product(3, ['name' => 'Red Hat', 'price' => '30.0000'])
        ];
        $result = (new RulePlanner())->plan(
            self::rule(['conditions' => $conditions, 'mode' => $mode]),
            $products,
            [],
            [1, 2, 3],
            [],
            []
        );

        self::assertSame([], $result['blocked']);
        self::assertSame($expected, array_keys($result['after']));
    }

    public static function conditionCases(): iterable
    {
        yield 'SKU equality' => [[['field' => 'sku', 'operator' => 'eq', 'value' => 'SKU-2']], 'all', [2]];
        yield 'name prefix' => [[['field' => 'name', 'operator' => 'prefix', 'value' => 'Red']], 'all', [1, 3]];
        yield 'name contains' => [[['field' => 'name', 'operator' => 'contains', 'value' => 'Coat']], 'all', [1, 2]];
        yield 'inclusive decimal range' => [[
            ['field' => 'price', 'operator' => 'gte', 'value' => '10.0000'],
            ['field' => 'price', 'operator' => 'lte', 'value' => '20.0000']
        ], 'all', [1, 2]];
        yield 'inclusive calendar range' => [[
            ['field' => 'created_at', 'operator' => 'gte', 'value' => '2026-06-15'],
            ['field' => 'created_at', 'operator' => 'lte', 'value' => '2026-06-15']
        ], 'all', [1, 2, 3]];
        yield 'any condition' => [[
            ['field' => 'sku', 'operator' => 'eq', 'value' => 'SKU-1'],
            ['field' => 'sku', 'operator' => 'eq', 'value' => 'SKU-3']
        ], 'any', [1, 3]];
        yield 'type and manufacturer' => [[
            ['field' => 'type', 'operator' => 'eq', 'value' => 'simple'],
            ['field' => 'manufacturer', 'operator' => 'eq', 'value' => '7'],
            ['field' => 'available', 'operator' => 'eq', 'value' => '1']
        ], 'all', [1, 2, 3]];
    }

    public function testManualKeepExcludeAndSuppressionRespectOwnership(): void
    {
        $products = self::products(5);
        $products[2]['sku'] = 'OTHER-2';
        $products[3]['sku'] = 'OTHER-3';
        $rule = self::rule(['keep' => ['OTHER-2'], 'exclude' => ['SKU-4']]);
        $result = (new RulePlanner())->plan($rule, $products, [
            1 => 10, 2 => 20, 3 => 30, 4 => 40
        ], [1, 2, 3, 4, 5], [2, 4], [5]);

        self::assertSame([], $result['blocked']);
        self::assertSame([1, 2, 3], array_keys($result['after']));
        self::assertSame([2], array_values($result['owned']));
        self::assertSame(1, $result['counts']['removed']);
        foreach ($result['rows'] as $row) {
            self::assertArrayHasKey('sku', $row);
            self::assertArrayHasKey('action', $row);
            self::assertArrayHasKey('source', $row);
            self::assertArrayHasKey('reason', $row);
            self::assertArrayHasKey('from', $row);
            self::assertArrayHasKey('to', $row);
            self::assertArrayHasKey('coverage', $row);
            self::assertNotEmpty($row['reason']);
        }
    }

    public function testCoverageAppliesOnlyToConfigurableProducts(): void
    {
        $products = self::products(4);
        $products[2] = self::product(2, ['type' => 'configurable', 'coverage' => 2]);
        $products[3] = self::product(3, ['type' => 'configurable', 'coverage' => 1]);
        $products[4] = self::product(4, ['status' => 'hidden']);
        $result = (new RulePlanner())->plan(self::rule(['minimum' => 2]), $products, [], [1, 2, 3, 4], [], []);

        self::assertSame([], $result['blocked']);
        self::assertSame([1, 2], array_keys($result['after']));
        self::assertEqualsCanonicalizing([1, 2], $result['owned']);
    }

    public function testCandidatesAndVisibilityLimitAutomaticMembership(): void
    {
        $products = self::products(5);
        $products[2]['status'] = 'disabled';
        $products[3]['status'] = 'website';
        $products[4]['status'] = 'unsalable';
        $products[4]['available'] = false;
        $result = (new RulePlanner())->plan(self::rule(), $products, [], [1, 2, 3, 4], [], []);

        self::assertSame([], $result['blocked']);
        self::assertSame([1, 4], array_keys($result['after']));
        self::assertSame([1, 4], $result['owned']);
    }

    public function testStableBoostDemoteAndLockedSlots(): void
    {
        $rule = self::rule([
            'boost' => ['SKU-4', 'SKU-2'],
            'demote' => ['SKU-1', 'SKU-5'],
            'locks' => [['sku' => 'SKU-3', 'slot' => 1]]
        ]);
        $result = (new RulePlanner())->plan(
            $rule,
            self::products(5),
            [1 => 10, 2 => 20, 3 => 30, 4 => 40, 5 => 50],
            [1, 2, 3, 4, 5],
            [1, 2, 3, 4, 5],
            []
        );

        self::assertSame([], $result['blocked']);
        self::assertSame([3, 2, 4, 1, 5], array_keys($result['after']));
    }

    public function testBlocksEmptyAndExcessivelyDestructivePlans(): void
    {
        $planner = new RulePlanner();
        $products = self::products(8);
        $empty = $planner->plan(self::rule(), $products, [], [], [], []);
        self::assertNotEmpty($empty['blocked']);

        $current = [1 => 10, 2 => 20, 3 => 30, 4 => 40, 5 => 50, 6 => 60, 7 => 70, 8 => 80];
        $result = $planner->plan(
            self::rule(['exclude' => ['SKU-1', 'SKU-2', 'SKU-3']]),
            $products,
            $current,
            array_keys($products),
            [1, 2, 3],
            []
        );
        self::assertNotEmpty($result['blocked']);
    }

    public function testMissingInventoryCannotSilentlyRemoveAnOwnedAssignment(): void
    {
        $products = self::products(5);
        $products[4]['status'] = 'unknown';
        $current = [1 => 10, 2 => 20, 3 => 30, 4 => 40, 5 => 50];
        $result = (new RulePlanner())->plan(self::rule(), $products, $current, [4], [4], [], false);

        self::assertSame(1, $result['counts']['removed']);
        self::assertStringContainsString('Stock data', $result['blocked'][0]);
    }

    public function testScheduledChecksMatchInteractiveDecisionsAndCounts(): void
    {
        $planner = new RulePlanner();
        $items = self::products(10);
        $current = [1 => 10, 2 => 20, 3 => 30, 4 => 40];
        foreach (['all', 'any'] as $mode) {
            $rule = self::rule([
                'mode' => $mode,
                'conditions' => [
                    ['field' => 'sku', 'operator' => 'eq', 'value' => 'SKU-6'],
                    ['field' => 'available', 'operator' => 'eq', 'value' => '1']
                ],
                'boost' => ['SKU-6']
            ]);
            $preview = $planner->plan($rule, $items, $current, array_keys($items), [2], []);
            $run = $planner->plan($rule, $items, $current, array_keys($items), [2], [], false);
            self::assertNotEmpty($preview['rows']);
            $preview['rows'] = [];
            self::assertSame($preview, $run);
        }
    }

    public function testBlocksMoreThanFiveHundredResults(): void
    {
        $products = self::products(501);
        $result = (new RulePlanner())->plan(self::rule(), $products, [], array_keys($products), [], []);

        self::assertNotEmpty($result['blocked']);
    }
}
