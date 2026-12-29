<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\ExperimentInput;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ExperimentInputTest extends TestCase
{
    /**
     * Accept zero counts and independent outcome subsets of the exposed group.
     */
    public function testAcceptsIndependentOutcomeCounts(): void
    {
        $input = new ExperimentInput(json_encode(self::historical(), JSON_THROW_ON_ERROR));
        self::assertSame('analyze', $input->action);
        self::assertSame('historical', $input->comparison);
        self::assertNull($input->baseline);
        self::assertSame(0, $input->groups['control']['exposed']);
        self::assertSame(9, $input->groups['treatment']['buyers']);
    }

    /**
     * Reject invalid shapes and numeric inputs without echoing payload contents.
     *
     * @param string $payload
     */
    #[DataProvider('invalidPayloads')]
    public function testRejectsInvalidPayload(string $payload): void
    {
        $this->expectException(LocalizedException::class);
        new ExperimentInput($payload);
    }

    /**
     * Invalid request and aggregation boundaries.
     */
    public static function invalidPayloads(): iterable
    {
        yield 'malformed' => ['{'];
        yield 'scalar' => ['"action"'];
        yield 'unrecognized action' => ['{"action":"track"}'];
        yield 'oversized' => [str_repeat(' ', 1201)];
        yield 'extra text' => ['{"action":"plan","baseline":5,"mde":2,"note":"x"}'];
        yield 'numeric strings' => ['{"action":"plan","baseline":"5","mde":2}'];
        yield 'zero baseline' => ['{"action":"plan","baseline":0,"mde":2}'];
        yield 'zero detectable effect' => ['{"action":"plan","baseline":5,"mde":0}'];
        yield 'impossible alternative' => ['{"action":"plan","baseline":80,"mde":20}'];
        yield 'overly precise rate' => ['{"action":"plan","baseline":5,"mde":0.0000001}'];
        yield 'infinite rate' => ['{"action":"plan","baseline":1e999,"mde":2}'];

        foreach ([
            'too many exposures' => ['exposed' => ExperimentInput::MAX_COUNT + 1],
            'negative count' => ['cart_users' => -1],
            'fractional count' => ['cart_users' => 1.5],
            'count supplied as text' => ['clickers' => '2'],
            'more clickers than exposed' => ['clickers' => 11],
            'more cart users than exposed' => ['cart_users' => 11],
            'more buyers than exposed' => ['buyers' => 11],
            'more returning buyers than buyers' => ['returned_buyers' => 10],
            'nested extra text' => ['identifier' => 'x']
        ] as $name => $fields) {
            $data = self::historical();
            $data['treatment'] = array_replace($data['treatment'], $fields);
            yield $name => [json_encode($data, JSON_THROW_ON_ERROR)];
        }
    }

    /**
     * Aggregate historical comparisons need no planning or causal metadata.
     */
    private static function historical(): array
    {
        return [
            'action' => 'analyze',
            'comparison' => 'historical',
            'control' => array_fill_keys(ExperimentInput::COUNTS, 0),
            'treatment' => array_combine(ExperimentInput::COUNTS, [10, 2, 1, 9, 0])
        ];
    }
}
