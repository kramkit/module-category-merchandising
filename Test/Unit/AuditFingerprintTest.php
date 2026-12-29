<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use ArrayIterator;
use Generator;
use KramKit\CategoryMerchandising\Model\AuditFingerprint;
use KramKit\CategoryMerchandising\Model\BulkOrder;
use LogicException;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditFingerprintTest extends TestCase
{
    private const IDENTITY = [5, 2, 1, [1, 2, 5], 12];

    public function testMatchesSnapshotWithSignedPositionsTiesAndEscapedSkus(): void
    {
        $rows = [
            ['link' => (string) PHP_INT_MAX, 'id' => '42', 'position' => (string) PHP_INT_MIN, 'sku' => '001'],
            ['link' => 101, 'id' => '0007', 'position' => '-3', 'sku' => 'Straße / São Paulo'],
            ['link' => '+0102', 'id' => 8, 'position' => -3, 'sku' => "A/茶\"杯\\\t\n\x00 🌿"],
            ['link' => '103', 'id' => 2, 'position' => '-00', 'sku' => "e\u{0301}/é"],
            ['link' => 104, 'id' => (string) PHP_INT_MAX, 'position' => 0, 'sku' => "\u{2028}\u{2029}"],
            ['link' => 105, 'id' => 4, 'position' => (string) PHP_INT_MAX, 'sku' => '0']
        ];

        self::assertSame(
            ['baseline' => self::snapshotBaseline(self::IDENTITY, $rows), 'total' => 6],
            (new AuditFingerprint())->calculate(self::IDENTITY, new ArrayIterator($rows))
        );
    }

    public function testIncludesScopeAndLatestChangeInBaseline(): void
    {
        $rows = [['link' => 100, 'id' => 1, 'position' => 0, 'sku' => 'First']];
        $identity = [5, 3, 2, [1, 3, 5], 13];
        $fingerprint = new AuditFingerprint();
        $actual = $fingerprint->calculate($identity, $rows);

        self::assertSame(self::snapshotBaseline($identity, $rows), $actual['baseline']);
        self::assertNotSame($fingerprint->calculate(self::IDENTITY, $rows)['baseline'], $actual['baseline']);
    }

    public function testDetectsARecreatedCategoryAssignment(): void
    {
        $rows = [['link' => 100, 'id' => 1, 'position' => 0, 'sku' => 'First']];
        $fingerprint = new AuditFingerprint();
        $original = $fingerprint->calculate(self::IDENTITY, $rows);
        $rows[0]['link'] = 101;
        $actual = $fingerprint->calculate(self::IDENTITY, $rows);

        self::assertSame(self::snapshotBaseline(self::IDENTITY, $rows), $actual['baseline']);
        self::assertNotSame($original['baseline'], $actual['baseline']);
    }

    #[DataProvider('chunkBoundaries')]
    public function testMatchesSnapshotAcrossChunkBoundaries(int $count): void
    {
        self::assertSame(
            ['baseline' => self::snapshotBaseline(self::IDENTITY, self::rows($count)), 'total' => $count],
            (new AuditFingerprint())->calculate(self::IDENTITY, self::rows($count))
        );
    }

    public static function chunkBoundaries(): iterable
    {
        yield 'before a complete chunk' => [127];
        yield 'one complete chunk' => [128];
        yield 'one complete chunk and a row' => [129];
        yield 'two complete chunks' => [256];
    }

    public function testHashesAllFiftyThousandRowsAndDetectsALastRowChange(): void
    {
        $count = BulkOrder::LIMIT;
        $lastSku = 'Última / 茶 🌿';
        $fingerprint = new AuditFingerprint();
        $actual = $fingerprint->calculate(self::IDENTITY, self::rows($count));
        $changed = $fingerprint->calculate(self::IDENTITY, self::rows($count, $lastSku));

        self::assertSame(
            ['baseline' => self::snapshotBaseline(self::IDENTITY, self::rows($count)), 'total' => $count],
            $actual
        );
        self::assertSame($count, $changed['total']);
        self::assertSame(
            self::snapshotBaseline(self::IDENTITY, self::rows($count, $lastSku)),
            $changed['baseline']
        );
        self::assertNotSame($actual['baseline'], $changed['baseline']);
    }

    public function testRejectsAnEmptyCategory(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose a category with 1 to 50000 direct products.');

        (new AuditFingerprint())->calculate(self::IDENTITY, self::rows(0));
    }

    public function testRejectsOverTheLimitBeforeReadingAnyFurtherRows(): void
    {
        $rows = static function (): Generator {
            yield from self::rows(BulkOrder::LIMIT + 1);
            throw new LogicException('Read past the category size limit.');
        };
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Choose a category with 1 to 50000 direct products.');

        (new AuditFingerprint())->calculate(self::IDENTITY, $rows());
    }

    #[DataProvider('invalidRows')]
    public function testRejectsInvalidOrUnorderedRows(array $rows): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The category product order is invalid.');

        (new AuditFingerprint())->calculate(self::IDENTITY, new ArrayIterator($rows));
    }

    public static function invalidRows(): iterable
    {
        $row = ['link' => 20, 'id' => 4, 'position' => 0, 'sku' => 'Valid'];

        yield 'non-array row' => [['malformed']];
        yield 'missing link' => [[array_diff_key($row, ['link' => true])]];
        yield 'unexpected key instead of link' => [[array_diff_key($row, ['link' => true]) + ['other' => 20]]];
        yield 'float ID' => [[array_replace($row, ['id' => 4.0])]];
        yield 'boolean position' => [[array_replace($row, ['position' => false])]];
        yield 'null position' => [[array_replace($row, ['position' => null])]];
        yield 'fractional position' => [[array_replace($row, ['position' => '0.1'])]];
        yield 'exponent notation' => [[array_replace($row, ['link' => '2e1'])]];
        yield 'positive overflow' => [[array_replace($row, ['id' => PHP_INT_MAX . '0'])]];
        yield 'negative overflow' => [[array_replace($row, ['position' => PHP_INT_MIN . '0'])]];
        yield 'integer SKU' => [[array_replace($row, ['sku' => 123])]];
        yield 'invalid SKU encoding' => [[array_replace($row, ['sku' => "\xFF"])]];
        yield 'position decreases' => [[$row, array_replace($row, ['id' => 5, 'position' => -1])]];
        yield 'ID decreases at the same position' => [[$row, array_replace($row, ['id' => 3])]];
        yield 'same ID and position' => [[$row, array_replace($row, ['link' => 21])]];
    }

    public function testRejectsAnIdentityThatCannotBeEncoded(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The category product order is invalid.');

        (new AuditFingerprint())->calculate([5, 2, 1, ["\xFF"], 12], self::rows(1));
    }

    private static function rows(int $count, ?string $lastSku = null): Generator
    {
        for ($id = 1; $id <= $count; $id++) {
            yield $id * 2 => [
                'link' => (string) ($id + 100),
                'id' => (string) $id,
                'position' => (string) (intdiv($id - 1, 5) - 2),
                'sku' => $id === $count && $lastSku !== null ? $lastSku : 'Produto/' . $id
            ];
        }
    }

    private static function snapshotBaseline(array $identity, iterable $rows): string
    {
        $products = [];
        foreach ($rows as $product) {
            $product['id'] = (int) $product['id'];
            $product['link'] = (int) $product['link'];
            $product['position'] = (int) $product['position'];
            $products[] = $product;
        }

        return hash('sha256', json_encode([$identity, $products], JSON_THROW_ON_ERROR));
    }
}
