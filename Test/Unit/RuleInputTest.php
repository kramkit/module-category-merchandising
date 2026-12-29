<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\RuleInput;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RuleInputTest extends TestCase
{
    private static function data(): array
    {
        return [
            'name' => 'Summer selection',
            'source' => 2,
            'mode' => 'all',
            'conditions' => [['field' => 'sku', 'operator' => 'prefix', 'value' => 'SUM-']],
            'minimum' => 0,
            'exclude' => [],
            'keep' => [],
            'boost' => [],
            'demote' => [],
            'locks' => [],
            'automatic' => false
        ];
    }

    private static function payload(array $changes = []): string
    {
        return json_encode(array_replace(self::data(), $changes), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function testNormalizesOrderAndPreservesConditionsAndCase(): void
    {
        $conditions = [
            ['value' => '  12.3456 ', 'operator' => 'gte', 'field' => 'price'],
            ['field' => 'name', 'operator' => 'contains', 'value' => ' Café ']
        ];
        $input = new RuleInput(self::payload([
            'name' => '  Été  ',
            'source' => 3,
            'mode' => 'any',
            'conditions' => $conditions,
            'minimum' => 100,
            'exclude' => ['z', ' A '],
            'keep' => ['b', 'B'],
            'boost' => ['b'],
            'demote' => ['c'],
            'locks' => [['slot' => 500, 'sku' => 'b'], ['sku' => 'B', 'slot' => 1]],
            'automatic' => true
        ]));

        self::assertSame([
            'name' => 'Été',
            'source' => 3,
            'mode' => 'any',
            'conditions' => [
                ['field' => 'price', 'operator' => 'gte', 'value' => '12.3456'],
                ['field' => 'name', 'operator' => 'contains', 'value' => 'Café']
            ],
            'minimum' => 100,
            'exclude' => ['A', 'z'],
            'keep' => ['B', 'b'],
            'boost' => ['b'],
            'demote' => ['c'],
            'locks' => [['sku' => 'B', 'slot' => 1], ['sku' => 'b', 'slot' => 500]],
            'automatic' => true
        ], $input->data);
    }

    public function testAcceptsUnicodeCharacterAndPayloadBoundaries(): void
    {
        $name = str_repeat('界', 100);
        $sku = str_repeat('é', 64);
        $payload = self::payload(['name' => ' ' . $name . ' ', 'keep' => [' ' . $sku . ' ']]);
        $input = new RuleInput(str_pad($payload, 131072, ' '));

        self::assertSame($name, $input->data['name']);
        self::assertSame([$sku], $input->data['keep']);
    }

    public function testAcceptsMaximumListSizes(): void
    {
        $conditions = array_fill(0, 12, ['field' => 'available', 'operator' => 'eq', 'value' => '1']);
        $skus = array_map('strval', range(1, 500));
        $locks = [];
        foreach (range(1, 500) as $slot) {
            $locks[] = ['sku' => 'lock-' . $slot, 'slot' => $slot];
        }
        $input = new RuleInput(self::payload(['conditions' => $conditions, 'keep' => $skus, 'locks' => $locks]));

        self::assertCount(12, $input->data['conditions']);
        self::assertCount(500, $input->data['keep']);
        self::assertCount(500, $input->data['locks']);
    }

    #[DataProvider('validConditions')]
    public function testAcceptsSupportedConditions(string $field, string $operator, string $value): void
    {
        $row = compact('field', 'operator', 'value');
        $input = new RuleInput(self::payload(['conditions' => [$row]]));

        self::assertSame([$row], $input->data['conditions']);
    }

    public static function validConditions(): iterable
    {
        foreach (['sku', 'name'] as $field) {
            foreach (['eq', 'contains', 'prefix'] as $operator) {
                yield $field . ' ' . $operator => [$field, $operator, 'Été'];
            }
        }
        foreach (['type', 'manufacturer', 'color', 'size'] as $field) {
            yield $field => [$field, 'eq', 'Blue'];
        }
        yield 'minimum price' => ['price', 'gte', '0'];
        yield 'maximum precision' => ['price', 'lte', '123.4567'];
        yield 'leap day' => ['created_at', 'gte', '2024-02-29'];
        yield 'upper date' => ['created_at', 'lte', '9999-12-31'];
        yield 'available' => ['available', 'eq', '1'];
        yield 'unavailable' => ['available', 'eq', '0'];
    }

    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidPayload(string $payload): void
    {
        $this->expectException(LocalizedException::class);
        new RuleInput($payload);
    }

    public static function invalidPayloads(): iterable
    {
        yield 'malformed JSON' => ['{'];
        yield 'null' => ['null'];
        yield 'scalar' => ['42'];
        yield 'list' => ['[]'];
        yield 'invalid UTF-8' => [str_replace('Summer', "\xFF", self::payload())];
        yield 'oversized' => [str_pad(self::payload(), 131073, ' ')];
        yield 'duplicate key' => [str_replace('"source":2', '"source":1,"source":2', self::payload())];
        yield 'escaped duplicate key' => [
            str_replace('"source":2', '"source":1,"\\u0073ource":2', self::payload())
        ];
        yield 'duplicate row key' => [
            str_replace('"field":"sku"', '"field":"name","field":"sku"', self::payload())
        ];
        yield 'extra key' => [self::payload(['unexpected' => true])];
        foreach (array_keys(self::data()) as $key) {
            $data = self::data();
            unset($data[$key]);
            yield 'missing ' . $key => [json_encode($data, JSON_THROW_ON_ERROR)];
        }

        foreach ([
            'name' => [null, 1, '', '   ', "\u{00A0}", str_repeat('界', 101), "a\nb", "a\x00b", "a\u{202E}b"],
            'source' => [1, 4294967296, 2.5, '2', true, null],
            'mode' => ['ALL', '', null, 1],
            'minimum' => [-1, 101, '0', 0.5, false],
            'automatic' => [0, 1, 'true', null],
            'conditions' => [[], array_fill(0, 13, []), (object)[], [null], [['field' => 'sku']]],
            'exclude' => [(object)[], [''], ['  '], [1], [str_repeat('x', 65)], ['A', ' A '], ["a\x7Fb"]],
            'keep' => [array_fill(0, 501, 'x'), ['A', 'A']],
            'boost' => [null, ['A', 'A']],
            'demote' => ['A', ['A', 'A']],
            'locks' => [
                (object)[],
                array_fill(0, 501, []),
                [['sku' => 'A']],
                [['sku' => 'A', 'slot' => 0]],
                [['sku' => 'A', 'slot' => 501]],
                [['sku' => 'A', 'slot' => '1']],
                [['sku' => 'A', 'slot' => 1, 'extra' => 1]],
                [['sku' => 'A', 'slot' => 1], ['sku' => 'B', 'slot' => 1]],
                [['sku' => 'A', 'slot' => 1], ['sku' => ' A ', 'slot' => 2]]
            ]
        ] as $field => $values) {
            foreach ($values as $index => $value) {
                yield $field . ' invalid ' . $index => [self::payload([$field => $value])];
            }
        }

        foreach ([
            ['field' => 'name', 'operator' => 'eq', 'value' => str_repeat('a', 256)],
            ['field' => 'custom', 'operator' => 'eq', 'value' => 'x'],
            ['field' => 'type', 'operator' => 'contains', 'value' => 'x'],
            ['field' => 'price', 'operator' => 'eq', 'value' => '1'],
            ['field' => 'sku', 'operator' => 'gte', 'value' => 'A'],
            ['field' => 'available', 'operator' => 'eq', 'value' => 'true'],
            ['field' => 'available', 'operator' => 'eq', 'value' => 1],
            ['field' => 'name', 'operator' => 'eq', 'value' => "\u{00A0}"],
            ['field' => 'name', 'operator' => 'eq', 'value' => "a\tb"],
            ['field' => 'name', 'operator' => 'eq', 'value' => 'a', 'extra' => 1]
        ] as $index => $row) {
            yield 'invalid condition ' . $index => [self::payload(['conditions' => [$row]])];
        }
        foreach (['-1', '+1', '1e2', '.1', '1.', '1.23456', 'NaN'] as $value) {
            yield 'invalid price ' . $value => [self::payload([
                'conditions' => [['field' => 'price', 'operator' => 'gte', 'value' => $value]]
            ])];
        }
        foreach (['2023-02-29', '2024-2-01', '2024-13-01', '0000-01-01', '2024-01-01T00:00:00Z'] as $value) {
            yield 'invalid date ' . $value => [self::payload([
                'conditions' => [['field' => 'created_at', 'operator' => 'lte', 'value' => $value]]
            ])];
        }
        foreach (['keep', 'boost', 'demote', 'locks'] as $key) {
            $directive = $key === 'locks' ? [['sku' => 'A', 'slot' => 1]] : ['A'];
            yield 'exclude conflicts with ' . $key => [self::payload(['exclude' => ['A'], $key => $directive])];
        }
        yield 'boost conflicts with demote' => [self::payload(['boost' => ['A'], 'demote' => ['A']])];
    }
}
