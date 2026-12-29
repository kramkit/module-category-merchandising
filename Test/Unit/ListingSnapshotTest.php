<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\ListingSnapshot;
use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class ListingSnapshotTest extends TestCase
{
    public function testOnlyTheSameObservationCanBeReusedWithinItsLifetime(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $data = [];
        $cache->expects(self::once())->method('save')->willReturnCallback(
            static function (string $payload, string $key, array $tags, int $ttl) use (&$data): bool {
                self::assertSame(['cat_c_12'], $tags);
                self::assertGreaterThan(0, $ttl);
                self::assertLessThanOrEqual(ListingSnapshot::LIFETIME - 10, $ttl);
                $data[$key] = $payload;
                return true;
            }
        );
        $cache->method('load')->willReturnCallback(static function (string $key) use (&$data) {
            return $data[$key] ?? false;
        });
        $observations = new ListingSnapshot($cache, new NullLogger());
        $baseline = str_repeat('a', 64);
        $views = [2 => ['state' => 'first', 'listing' => ['items' => [], 'issues' => []]]];
        $observations->save(12, $baseline, $views, time() - 10);

        self::assertSame($views, $observations->load(12, $baseline));
        self::assertSame([], $observations->load(13, $baseline));
        self::assertSame([], $observations->load(12, str_repeat('b', 64)));
        self::assertSame([], $observations->load(12, ''));
        $cached = json_decode(reset($data), true, 10, JSON_THROW_ON_ERROR);
        $cached['expires'] = time() - 1;
        $data[array_key_first($data)] = json_encode($cached, JSON_THROW_ON_ERROR);
        self::assertSame([], $observations->load(12, $baseline));
    }

    public function testFailuresAndExpiredReadsCannotPopulateTheCache(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::never())->method('save');
        $observations = new ListingSnapshot($cache, new NullLogger());
        foreach (['provider', 'stale', 'unverified', 'limited', 'inactive'] as $issue) {
            $views = [1 => ['listing' => ['issues' => []]], 2 => ['listing' => ['issues' => [$issue]]]];
            $observations->save(12, str_repeat('a', 64), $views, time());
        }
        $observations->save(12, str_repeat('a', 64), [], time() - ListingSnapshot::LIFETIME);
    }

    public function testUnavailableCacheFallsBackToTheNativeListing(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('load')->willThrowException(new \RuntimeException('Unavailable'));
        $cache->expects(self::once())->method('save')->willThrowException(new \RuntimeException('Unavailable'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning');
        $observations = new ListingSnapshot($cache, $logger);

        self::assertSame([], $observations->load(12, str_repeat('b', 64)));
        $observations->save(12, str_repeat('b', 64), [], time());
    }
}
