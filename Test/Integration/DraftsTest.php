<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Integration;

use KramKit\CategoryMerchandising\Model\DraftInput;
use KramKit\CategoryMerchandising\Model\Drafts;
use KramKit\CategoryMerchandising\Model\Selection;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Exercise the real draft tables in Magento's isolated integration database.
 */
#[DbIsolation]
class DraftsTest extends TestCase
{
    /** @var Drafts */
    private Drafts $drafts;
    /** @var Selection */
    private Selection $selection;
    /** @var int */
    private int $id;

    protected function setUp(): void
    {
        $this->drafts = Bootstrap::getObjectManager()->get(Drafts::class);
        $this->selection = $this->selection(1);
        $this->id = $this->drafts->save($this->selection, $this->reference('save', 0, 0), $this->board(), 10);
    }

    public function testStaleEditorCannotOverwriteANewerRevision(): void
    {
        $input = $this->reference('save', $this->id, 1);
        $this->drafts->save($this->selection, $input, $this->board(), 20);
        try {
            $this->drafts->save($this->selection, $input, $this->board(), 30);
            self::fail('A stale editor overwrote the latest draft.');
        } catch (LocalizedException $error) {
            self::assertStringContainsString('Another editor', $error->getMessage());
        }
        $old = $this->open(1);
        $latest = $this->open(0);
        self::assertSame(10, $old['editor']);
        self::assertSame(2, $old['head']);
        self::assertSame(10, $latest['author']);
        self::assertSame(20, $latest['editor']);
        self::assertSame(2, $latest['version']);
    }

    public function testChangedBaselineRequiresExplicitRebase(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Catalog changed');
        $this->drafts->save($this->selection, $this->reference('save', $this->id, 1), $this->board('b'), 20);
    }

    public function testRebasePreservesTheOriginalProposal(): void
    {
        $this->drafts->save($this->selection, $this->reference('rebase', $this->id, 1), $this->board('b'), 20);
        self::assertFalse($this->open(1)['rebased']);
        self::assertSame($this->board()['revision'], $this->open(1)['proposal']);
        self::assertTrue($this->open(2)['rebased']);
        self::assertSame($this->board('b')['revision'], $this->open(2)['proposal']);
    }

    public function testMissingPinCanBeReviewedWithoutEditingTheSnapshot(): void
    {
        $saved = $this->drafts->open($this->selection, $this->reference('open', $this->id, 1), []);
        self::assertSame(['BAG-8'], $saved['lost']);
        self::assertSame([], $saved['settings']['pins']);
        self::assertSame(8, $saved['snapshot'][0]['id']);
        self::assertSame([8 => 1], $this->open(1)['settings']['pins']);
    }

    public function testOtherStoreCannotReadTheDraft(): void
    {
        $this->expectException(LocalizedException::class);
        $this->drafts->open($this->selection(2), $this->reference('open', $this->id, 1), []);
    }

    private function open(int $version): array
    {
        return $this->drafts->open(
            $this->selection,
            $this->reference('open', $this->id, $version),
            $this->board()['products']
        );
    }

    private function board(string $source = 'a'): array
    {
        return [
            'baseline' => hash('sha256', $source),
            'revision' => hash('sha256', 'proposal-' . $source),
            'products' => [['id' => 8, 'sku' => 'BAG-8', 'to' => 1, 'target' => 1, 'status' => 'available']]
        ];
    }

    private function selection(int $store): Selection
    {
        return new Selection(json_encode([
            'category' => 900003,
            'store' => $store,
            'strategy' => 'current',
            'availableFirst' => false,
            'restore' => false,
            'pins' => [8 => 1]
        ], JSON_THROW_ON_ERROR));
    }

    private function reference(string $action, int $id, int $version): DraftInput
    {
        return new DraftInput(json_encode([
            'id' => $id,
            'version' => $version,
            'action' => $action,
            'title' => 'Travel collection',
            'note' => 'Review carry-on bags'
        ], JSON_THROW_ON_ERROR));
    }
}
