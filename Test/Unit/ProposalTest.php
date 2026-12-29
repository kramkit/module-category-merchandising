<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\Planner;
use KramKit\CategoryMerchandising\Model\Proposal;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProposalTest extends TestCase
{
    private static function selection(array $overrides = []): Selection
    {
        return new Selection(json_encode($overrides + [
            'category' => 3, 'store' => 1, 'strategy' => 'current',
            'availableFirst' => false, 'pins' => [], 'restore' => false
        ], JSON_THROW_ON_ERROR));
    }

    private static function catalog(array $positions): array
    {
        $products = [];
        foreach ($positions as $id => $position) {
            $products[] = [
                'id' => $id, 'position' => $position, 'name' => 'Product ' . $id,
                'created_at' => '2025-01-01 00:00:00', 'available' => true
            ];
        }
        return ['name' => 'Category', 'products' => $products];
    }

    private static function history(array $before, array $after, int $undoOf = 0): array
    {
        return [
            'change_id' => 10, 'undo_of' => $undoOf, 'before' => $before, 'after' => $after,
            'created_at' => '2025-01-01 00:00:00', 'admin_id' => 2
        ];
    }

    public function testRevisionTracksSelectionCatalogAndHistoryIdentity(): void
    {
        $proposal = new Proposal(new Planner());
        $selection = self::selection();
        $catalog = self::catalog([1 => 0, 2 => 10]);
        $history = self::history([1 => 0, 2 => 10], [1 => 0, 2 => 10]);
        $original = $proposal->build($selection, $catalog, $history)['revision'];
        self::assertSame($original, $proposal->build($selection, $catalog, $history)['revision']);
        $otherStore = $proposal->build(self::selection(['store' => 2]), $catalog, $history);
        self::assertNotSame($original, $otherStore['revision']);
        $otherPositions = $proposal->build($selection, self::catalog([1 => 0, 2 => 11]), $history);
        self::assertNotSame($original, $otherPositions['revision']);
        $changedCatalog = $catalog;
        $changedCatalog['products'][0]['available'] = false;
        self::assertNotSame($original, $proposal->build($selection, $changedCatalog, $history)['revision']);
        $history['change_id']++;
        self::assertNotSame($original, $proposal->build($selection, $catalog, $history)['revision']);
    }

    public function testUnchangedOrderPreservesGapsAndTies(): void
    {
        $positions = [1 => -5, 2 => 0, 3 => 0, 4 => 21];
        $proposal = (new Proposal(new Planner()))->build(
            self::selection(),
            self::catalog($positions),
            []
        );
        self::assertSame(0, $proposal['changed']);
        self::assertSame(0, $proposal['moves']);
        self::assertSame(array_values($positions), array_column($proposal['products'], 'target'));
        self::assertFalse($proposal['canRestore']);
    }

    public function testRestoreUsesExactRawPositionsIncludingTiesAndNegatives(): void
    {
        $before = [1 => -9, 2 => 0, 3 => 0, 4 => 15];
        $after = [4 => 1, 2 => 2, 1 => 3, 3 => 4];
        $result = (new Proposal(new Planner()))->build(
            self::selection(['restore' => true]),
            self::catalog($after),
            self::history($before, $after)
        );
        self::assertTrue($result['canRestore']);
        self::assertSame([1, 2, 3, 4], array_column($result['products'], 'id'));
        self::assertSame([-9, 0, 0, 15], array_column($result['products'], 'target'));
        self::assertSame([3, 2, 4, 1], array_column($result['products'], 'from'));
        self::assertSame(['restore', 'restore', 'restore', 'restore'], array_column($result['products'], 'reason'));
        self::assertSame(4, $result['changed']);
        self::assertSame(3, $result['moves']);
    }

    #[DataProvider('unsafeRestores')]
    public function testRejectsUnsafeRestore(array $positions, array $history): void
    {
        $this->expectException(LocalizedException::class);
        (new Proposal(new Planner()))->build(
            self::selection(['restore' => true]),
            self::catalog($positions),
            $history
        );
    }

    public static function unsafeRestores(): iterable
    {
        $history = self::history([1 => -5, 2 => 12], [2 => 1, 1 => 2]);
        yield 'no history' => [[2 => 1, 1 => 2], []];
        yield 'position drift' => [[2 => 1, 1 => 3], $history];
        yield 'product added' => [[2 => 1, 1 => 2, 3 => 3], $history];
        yield 'product removed' => [[2 => 1], $history];
        yield 'product replaced' => [[2 => 1, 3 => 2], $history];
        yield 'already undone' => [[2 => 1, 1 => 2], self::history([1 => -5, 2 => 12], [2 => 1, 1 => 2], 8)];
        yield 'incomplete prior membership' => [[2 => 1, 1 => 2], self::history([1 => -5], [2 => 1, 1 => 2])];
        yield 'extra prior membership' => [
            [2 => 1, 1 => 2],
            self::history([1 => -5, 2 => 12, 3 => 8], [2 => 1, 1 => 2])
        ];
    }

    public function testRepeatedUndoIsUnavailableAfterUndoIsRecorded(): void
    {
        $before = [1 => -5, 2 => 12];
        $after = [2 => 1, 1 => 2];
        $proposal = new Proposal(new Planner());
        $undoneHistory = self::history($after, $before, 10);
        $preview = $proposal->build(self::selection(), self::catalog($before), $undoneHistory);
        self::assertTrue($preview['restored']);
        self::assertFalse($preview['canRestore']);
        $this->expectException(LocalizedException::class);
        $proposal->build(self::selection(['restore' => true]), self::catalog($before), $undoneHistory);
    }

    public function testDuplicatePinSlotsAreRejectedByPlanner(): void
    {
        $selection = self::selection(['pins' => [1 => 1, 2 => 1]]);
        $this->expectException(LocalizedException::class);
        (new Proposal(new Planner()))->build($selection, self::catalog([1 => 0, 2 => 1]), []);
    }
}
