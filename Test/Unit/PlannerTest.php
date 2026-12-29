<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\Planner;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PlannerTest extends TestCase
{
    private static function product(int $id, string $name, string $date, bool $available): array
    {
        return ['id' => $id, 'name' => $name, 'created_at' => $date, 'available' => $available];
    }

    public function testPinsUseAbsoluteSlotsAndOverrideAvailability(): void
    {
        $products = [
            self::product(10, 'Zebra', '2025-01-01 00:00:00', true),
            self::product(20, 'Apple', '2025-02-01 00:00:00', false),
            self::product(30, 'Berry', '2025-03-01 00:00:00', true),
            self::product(40, 'Cherry', '2025-04-01 00:00:00', false),
            self::product(50, 'Apricot', '2025-05-01 00:00:00', true),
        ];
        self::assertSame([
            ['id' => 20, 'from' => 2, 'to' => 1, 'reason' => 'pin_unavailable'],
            ['id' => 50, 'from' => 5, 'to' => 2, 'reason' => 'name'],
            ['id' => 30, 'from' => 3, 'to' => 3, 'reason' => 'name'],
            ['id' => 10, 'from' => 1, 'to' => 4, 'reason' => 'pin'],
            ['id' => 40, 'from' => 4, 'to' => 5, 'reason' => 'unavailable'],
        ], (new Planner())->plan($products, 'name', true, [10 => 4, 20 => 1]));
    }

    public function testStrategiesAndStableUnicodeTies(): void
    {
        $products = [
            self::product(3, 'ÉCLAIR', '2025-02-01 00:00:00', false),
            self::product(1, 'éclair', '2025-02-01 00:00:00', true),
            self::product(2, 'Apple', '2025-01-01 00:00:00', true),
        ];
        $planner = new Planner();
        self::assertSame([3, 1, 2], array_column($planner->plan($products, 'current', false, []), 'id'));
        self::assertSame([3, 1, 2], array_column($planner->plan($products, 'newest', false, []), 'id'));
        self::assertSame([2, 3, 1], array_column($planner->plan($products, 'name', false, []), 'id'));
        self::assertSame([1, 2, 3], array_column($planner->plan($products, 'newest', true, []), 'id'));
        self::assertSame(
            ['current', 'current', 'unavailable'],
            array_column($planner->plan($products, 'current', true, []), 'reason')
        );
        self::assertSame('pin_unavailable', $planner->plan($products, 'current', false, [3 => 3])[2]['reason']);
        self::assertSame([], $planner->plan([], 'current', true, []));
    }

    #[DataProvider('invalidInputs')]
    public function testRejectsInvalidInputs(array $products, string $strategy, array $pins): void
    {
        $this->expectException(LocalizedException::class);
        (new Planner())->plan($products, $strategy, true, $pins);
    }

    public static function invalidInputs(): iterable
    {
        $valid = self::product(1, 'One', '2024-02-29 23:59:59', true);
        $other = self::product(2, 'Two', '2025-01-01 00:00:00', false);
        yield 'unknown strategy even for empty input' => [[], 'unknown', []];
        yield 'non-list' => [[1 => $valid], 'current', []];
        yield 'non-row' => [[false], 'current', []];
        yield 'missing fields' => [[['id' => 1]], 'current', []];
        yield 'duplicate product' => [[$valid, $valid], 'current', []];
        yield 'zero ID' => [[array_replace($valid, ['id' => 0])], 'current', []];
        yield 'string ID' => [[array_replace($valid, ['id' => '1'])], 'current', []];
        yield 'non-string name' => [[array_replace($valid, ['name' => 1])], 'current', []];
        yield 'invalid UTF-8' => [[array_replace($valid, ['name' => "\xFF"])], 'current', []];
        yield 'non-bool availability' => [[array_replace($valid, ['available' => 1])], 'current', []];
        foreach (['2025-02-29 00:00:00', '2025-01-01 24:00:00', '2025-01-01 12:60:00',
            '2025-01-01 12:00:60', '2025-01-01', '2025-01-01 00:00:00Z', '0000-00-00 00:00:00'] as $date) {
            yield 'invalid date ' . $date => [[array_replace($valid, ['created_at' => $date])], 'current', []];
        }
        yield 'unknown pin' => [[$valid], 'current', [2 => 1]];
        yield 'duplicate slot' => [[$valid, $other], 'current', [1 => 1, 2 => 1]];
        yield 'zero slot' => [[$valid], 'current', [1 => 0]];
        yield 'out of range slot' => [[$valid], 'current', [1 => 2]];
        yield 'string slot' => [[$valid], 'current', [1 => '1']];
        yield 'float slot' => [[$valid], 'current', [1 => 1.0]];
        yield 'noninteger ID' => [[$valid], 'current', ['one' => 1]];
        yield 'pin on empty list' => [[], 'current', [1 => 1]];
        yield 'limit exceeded' => [array_fill(0, Planner::LIMIT + 1, $valid), 'current', []];
    }

    public function testDeterministicPermutationAndOrderingProperties(): void
    {
        $planner = new Planner();
        foreach ([1, 2, 3, 17, 101, Planner::LIMIT] as $size) {
            $products = [];
            $pins = [];
            for ($i = 0; $i < $size; $i++) {
                $id = 1000 + $i;
                $products[] = self::product(
                    $id,
                    ['Alpha', 'beta', 'Éclair', 'ALPHA'][$i % 4],
                    sprintf('2025-%02d-%02d 00:00:00', 1 + $i % 12, 1 + $i % 28),
                    $i % 3 !== 0
                ) + ['ignored' => $i];
                if ($i % 7 === 0) {
                    $pins[$id] = $size - $i;
                }
            }
            foreach (['current', 'newest', 'name'] as $strategy) {
                foreach ([false, true] as $availableFirst) {
                    $result = $planner->plan($products, $strategy, $availableFirst, $pins);
                    self::assertSame($result, $planner->plan(
                        $products,
                        $strategy,
                        $availableFirst,
                        array_reverse($pins, true)
                    ));
                    $this->assertPlanProperties($result, $products, $pins, $strategy, $availableFirst);
                }
            }
        }
    }

    private function assertPlanProperties(
        array $result,
        array $products,
        array $pins,
        string $strategy,
        bool $availableFirst
    ): void {
        self::assertCount(count($products), $result);
        self::assertSame(range(1, count($products)), array_column($result, 'to'));
        $from = array_column($result, 'from');
        sort($from);
        self::assertSame(range(1, count($products)), $from);
        $previous = null;
        foreach ($result as $row) {
            $product = $products[$row['from'] - 1];
            self::assertSame($product['id'], $row['id']);
            if (isset($pins[$row['id']])) {
                self::assertSame($pins[$row['id']], $row['to']);
                self::assertSame($product['available'] ? 'pin' : 'pin_unavailable', $row['reason']);
                continue;
            }
            self::assertSame(
                $availableFirst && !$product['available'] ? 'unavailable' : $strategy,
                $row['reason']
            );
            if ($previous !== null) {
                [$prior, $priorFrom] = $previous;
                if ($availableFirst && $prior['available'] !== $product['available']) {
                    self::assertTrue($prior['available']);
                } else {
                    $comparison = match ($strategy) {
                        'newest' => strcmp($product['created_at'], $prior['created_at']),
                        'name' => strcmp(
                            mb_convert_case($prior['name'], MB_CASE_FOLD, 'UTF-8'),
                            mb_convert_case($product['name'], MB_CASE_FOLD, 'UTF-8')
                        ),
                        default => 0,
                    };
                    self::assertLessThanOrEqual(0, $comparison);
                    if ($comparison === 0) {
                        self::assertLessThan($row['from'], $priorFrom);
                    }
                }
            }
            $previous = [$product, $row['from']];
        }
    }
}
