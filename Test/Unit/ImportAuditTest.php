<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\AuditAccess;
use KramKit\CategoryMerchandising\Model\AuditFingerprint;
use KramKit\CategoryMerchandising\Model\AuditHistory;
use KramKit\CategoryMerchandising\Model\AuditIndex;
use KramKit\CategoryMerchandising\Model\BulkAccess;
use KramKit\CategoryMerchandising\Model\BulkReview;
use KramKit\CategoryMerchandising\Model\Catalog;
use KramKit\CategoryMerchandising\Model\ImportAudit;
use KramKit\CategoryMerchandising\Model\RuleReview;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ImportAuditTest extends TestCase
{
    #[DataProvider('stops')]
    public function testEarlyExitSkipsAllProductAndGuestReads(
        string $operation,
        bool $allowed,
        int $latest,
        string $expected
    ): void {
        $row = [
            'actor_id' => 8, 'operation' => $operation, 'category_id' => 24, 'job_state' => 'applied',
            'change_id' => 26, 'publication' => 26, 'restoration' => 0, 'due_at' => '2000-01-01 00:00:00'
        ];
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('kramkit_merch_audit_12', 0)->willReturn(true);
        $locks->expects(self::once())->method('unlock')->with('kramkit_merch_audit_12')->willReturn(true);
        $history = $this->createMock(AuditHistory::class);
        $history->expects(self::once())->method('entry')->with(12)->willReturn($row);
        $history->expects(self::once())->method('finish')->with(
            $row,
            self::callback(static fn(array $result): bool => $result['state'] === $expected && !isset($result['views']))
        );
        $access = $this->createMock(BulkAccess::class);
        if ($operation === 'recheck') {
            $access->expects(self::never())->method('authorized');
            $access->expects(self::once())->method('hasRights')->with(8, AuditAccess::RECHECK)->willReturn($allowed);
        } else {
            $access->expects(self::never())->method('hasRights');
            $access->expects(self::once())->method('authorized')->with(8)->willReturn($allowed);
        }
        $rules = $this->createMock(RuleStorage::class);
        $rules->expects($allowed ? self::once() : self::never())->method('last')->with(24)
            ->willReturn(['change_id' => $latest]);
        $index = $this->createMock(AuditIndex::class);
        $index->expects($expected === 'waiting' ? self::once() : self::never())->method('ready')->willReturn(false);
        $index->expects(self::never())->method('inspect');
        $review = $this->createMock(BulkReview::class);
        $review->expects(self::never())->method('rows');
        $review->expects(self::never())->method('snapshot');
        $catalog = $this->createMock(Catalog::class);
        $catalog->expects(self::never())->method('read');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');
        $worker = new ImportAudit(
            $history,
            $index,
            new AuditFingerprint(),
            $review,
            $access,
            $catalog,
            $this->createStub(RuleReview::class),
            $rules,
            $this->createStub(StoreManagerInterface::class),
            $locks,
            $logger
        );
        $worker->run(12);
    }

    public static function stops(): iterable
    {
        yield 'revoked publisher' => ['apply', false, 26, 'review'];
        yield 'revoked reviewer' => ['recheck', false, 26, 'review'];
        yield 'stale publication' => ['apply', true, 27, 'superseded'];
        yield 'stale recheck' => ['recheck', true, 27, 'superseded'];
        yield 'scheduled backlog' => ['apply', true, 26, 'waiting'];
        yield 'reviewer without publishing' => ['recheck', true, 26, 'waiting'];
    }
}
