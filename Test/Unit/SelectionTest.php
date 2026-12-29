<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\Planner;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SelectionTest extends TestCase
{
    private static function data(): array
    {
        return [
            'category' => 3, 'store' => 1, 'strategy' => 'name',
            'availableFirst' => true, 'pins' => [12 => 2, 4 => 1], 'restore' => false
        ];
    }

    public function testValidSelectionNormalizesPinOrder(): void
    {
        $selection = new Selection(json_encode(self::data(), JSON_THROW_ON_ERROR));
        self::assertSame(3, $selection->categoryId);
        self::assertSame(1, $selection->storeId);
        self::assertSame('name', $selection->strategy);
        self::assertTrue($selection->availableFirst);
        self::assertFalse($selection->restore);
        self::assertSame([4 => 1, 12 => 2], $selection->pins);
    }

    public function testRestoreAcceptsOnlyUnmodifiedCurrentOrderControls(): void
    {
        $data = array_replace(self::data(), [
            'strategy' => 'current', 'availableFirst' => false, 'pins' => [], 'restore' => true
        ]);
        $selection = new Selection(json_encode($data, JSON_THROW_ON_ERROR));
        self::assertTrue($selection->restore);
        self::assertSame([], $selection->pins);
    }

    #[DataProvider('invalidRequests')]
    public function testRejectsMalformedControls(string $request): void
    {
        $this->expectException(LocalizedException::class);
        new Selection($request);
    }

    public static function invalidRequests(): iterable
    {
        yield 'invalid JSON' => ['{'];
        yield 'JSON null' => ['null'];
        yield 'JSON scalar' => ['42'];
        yield 'empty object' => ['{}'];
        yield 'unknown control' => [json_encode(self::data() + ['unexpected' => true], JSON_THROW_ON_ERROR)];
        yield 'oversized request' => [str_repeat(' ', 16001)];
        foreach ([
            'category' => [1, 0, -1, '3', 3.5, null],
            'store' => [0, -1, '1', null],
            'strategy' => ['unknown', '', 1, null],
            'availableFirst' => [0, 'false', null],
            'restore' => [0, 'true', null],
            'pins' => [null, '1:2', [0 => 1], ['sku' => 1], [4 => 0], [4 => -1],
                [4 => '1'], [4 => 1.5], [4 => Planner::LIMIT + 1]]
        ] as $field => $values) {
            foreach ($values as $index => $value) {
                yield $field . ' invalid ' . $index => [json_encode(
                    array_replace(self::data(), [$field => $value]),
                    JSON_THROW_ON_ERROR
                )];
            }
        }
        $tooMany = array_fill(1, Planner::LIMIT + 1, 1);
        yield 'too many pins' => [json_encode(array_replace(self::data(), ['pins' => $tooMany]), JSON_THROW_ON_ERROR)];
        foreach ([
            ['strategy' => 'name', 'availableFirst' => false, 'pins' => []],
            ['strategy' => 'current', 'availableFirst' => true, 'pins' => []],
            ['strategy' => 'current', 'availableFirst' => false, 'pins' => [4 => 1]]
        ] as $index => $controls) {
            yield 'restore with ranking controls ' . $index => [json_encode(
                array_replace(self::data(), $controls, ['restore' => true]),
                JSON_THROW_ON_ERROR
            )];
        }
    }
}
