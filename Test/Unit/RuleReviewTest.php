<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\RuleCatalog;
use KramKit\CategoryMerchandising\Model\RulePlanner;
use KramKit\CategoryMerchandising\Model\RuleReview;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class RuleReviewTest extends TestCase
{
    private function selection(int $store): Selection
    {
        return new Selection(json_encode([
            'category' => 7, 'store' => $store, 'strategy' => 'current',
            'availableFirst' => false, 'pins' => [], 'restore' => false
        ], JSON_THROW_ON_ERROR));
    }

    private function rule(): array
    {
        return [
            'name' => 'Seasonal selection', 'source' => 12, 'mode' => 'all',
            'conditions' => [['field' => 'sku', 'operator' => 'prefix', 'value' => 'SKU-']],
            'minimum' => 0, 'exclude' => [], 'keep' => [], 'boost' => [], 'demote' => [],
            'locks' => [], 'automatic' => true
        ];
    }

    private function head(): array
    {
        return [
            'version' => 3, 'owner' => 14, 'store' => 1, 'rule' => $this->rule(),
            'links' => [1 => 101, 2 => 102, 3 => 103],
            'positions' => [1 => 10, 2 => 30, 3 => 90],
            'owned' => [2, 3], 'suppressed' => []
        ];
    }

    private function review(array $head, array $current, array $last = [], ?array $sourceHead = null): RuleReview
    {
        $storage = $this->createStub(RuleStorage::class);
        $storage->method('head')->willReturnCallback(
            static fn (int $category): array => $category === 7 ? $head : ($sourceHead ?? ['rule' => null])
        );
        $storage->method('links')->willReturnCallback(
            static fn (int $category, bool $lock): array => $category === 7 ? $current : [
                'links' => [1 => 201, 2 => 202, 3 => 203],
                'positions' => [1 => 10, 2 => 20, 3 => 30]
            ]
        );
        $storage->method('last')->willReturn($last);
        $products = [];
        foreach (range(1, 3) as $id) {
            $products[$id] = [
                'sku' => 'SKU-' . $id, 'name' => 'Product ' . $id,
                'type' => 'simple', 'status' => 'available'
            ];
        }
        $catalog = $this->createStub(RuleCatalog::class);
        $catalog->method('read')->willReturn([
            'products' => $products, 'views' => [], 'context' => ['path' => [2, 7]]
        ]);
        $catalog->method('options')->willReturn([]);
        return new RuleReview($storage, $catalog, new RulePlanner());
    }

    public function testUnchangedScheduledReplayPreservesNativePositionsAndOwnership(): void
    {
        $head = $this->head();
        $current = ['links' => $head['links'], 'positions' => $head['positions']];
        $plan = $this->review($head, $current)->build($this->selection(1), 3, $head['rule'], 'scheduled', true);

        self::assertFalse($plan['changed']);
        self::assertSame([], $plan['blocked']);
        self::assertSame($head, $plan['next']);
        self::assertSame(['added' => 0, 'removed' => 0, 'held' => 3, 'moved' => 0], $plan['counts']);
    }

    public function testRecreatedLinkBecomesManualAndBlocksScheduledReplay(): void
    {
        $head = $this->head();
        $head['rule']['exclude'] = ['SKU-2'];
        $current = ['links' => [1 => 101, 2 => 999, 3 => 103], 'positions' => $head['positions']];
        $review = $this->review($head, $current);
        $plan = $review->build($this->selection(1), 3, $head['rule'], 'scheduled', true);

        self::assertNotEmpty($plan['blocked']);
        self::assertSame([3], $plan['before']['owned']);
        self::assertSame([3], $plan['next']['owned']);
        self::assertArrayHasKey(2, $plan['next']['positions']);
        self::assertSame(999, $plan['before']['links'][2]);
        $manual = $review->build($this->selection(1), 3, $head['rule'], 'apply', true);
        $rows = array_column($manual['rows'], null, 'sku');
        self::assertSame('Manual', $rows['SKU-2']['source']);
        self::assertSame([], $manual['blocked']);
        self::assertNotEmpty($manual['warnings']);
    }

    public function testExternallyRemovedProductStaysSuppressedDuringManualReview(): void
    {
        $head = $this->head();
        $current = [
            'links' => [1 => 101, 2 => 102],
            'positions' => [1 => 10, 2 => 30]
        ];
        $review = $this->review($head, $current);
        $scheduled = $review->build($this->selection(1), 3, $head['rule'], 'scheduled', true);
        self::assertNotEmpty($scheduled['blocked']);

        $plan = $review->build($this->selection(1), 3, $head['rule'], 'apply', true);
        self::assertSame([3], $plan['before']['suppressed']);
        self::assertSame([3], $plan['next']['suppressed']);
        self::assertArrayNotHasKey(3, $plan['next']['positions']);
        self::assertSame(0, $plan['counts']['added']);
    }

    public function testRestoreUsesSavedMembershipAndPausesScheduling(): void
    {
        $head = $this->head();
        $previous = $head;
        $previous['positions'] = [1 => 10];
        $previous['links'] = [1 => 101];
        $last = ['change_id' => 21, 'rule_version' => 3, 'undo_of' => null, 'rule_before' => json_encode($previous)];
        $current = ['links' => $head['links'], 'positions' => $head['positions']];
        $review = $this->review($head, $current, $last);
        $plan = $review->build($this->selection(1), 3, null, 'restore', true);

        self::assertTrue($plan['changed']);
        self::assertSame([1 => 10], $plan['next']['positions']);
        self::assertFalse($plan['next']['rule']['automatic']);
        self::assertSame(2, $plan['counts']['removed']);
        self::assertSame([], $plan['blocked']);
        self::assertSame(21, $plan['lastId']);
    }

    public function testRestoreRejectsRecreatedLink(): void
    {
        $head = $this->head();
        $current = ['links' => [1 => 101, 2 => 999, 3 => 103], 'positions' => $head['positions']];
        $last = ['change_id' => 21, 'rule_version' => 3, 'undo_of' => null, 'rule_before' => json_encode($head)];
        $review = $this->review($head, $current, $last);
        $this->expectException(LocalizedException::class);
        $review->build($this->selection(1), 3, null, 'restore', true);
    }

    public function testDifferentEvaluationStoreIsRejected(): void
    {
        $head = $this->head();
        $current = ['links' => $head['links'], 'positions' => $head['positions']];
        $review = $this->review($head, $current);
        $this->expectException(LocalizedException::class);
        $review->build($this->selection(2), 3, $head['rule'], 'scheduled', true);
    }

    public function testSourceCycleIsRejected(): void
    {
        $head = $this->head();
        $current = ['links' => $head['links'], 'positions' => $head['positions']];
        $review = $this->review($head, $current, [], ['rule' => ['source' => 7]]);
        $this->expectException(LocalizedException::class);
        $review->build($this->selection(1), 3, $head['rule'], 'scheduled', true);
    }
}
