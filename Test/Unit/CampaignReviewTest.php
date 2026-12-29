<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\CampaignClock;
use KramKit\CategoryMerchandising\Model\CampaignPlan;
use KramKit\CategoryMerchandising\Model\CampaignReview;
use KramKit\CategoryMerchandising\Model\CampaignStorage;
use KramKit\CategoryMerchandising\Model\Catalog;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CampaignReviewTest extends TestCase
{
    private static function entry(string $mode = 'base'): array
    {
        return [
            'categoryId' => 9,
            'changeId' => 7,
            'mode' => $mode,
            'snapshot' => [
                'links' => [1 => 101, 2 => 102],
                'base' => [1 => 10, 2 => 20],
                'primary' => [2 => 1, 1 => 2],
                'backup' => [1 => 1, 2 => 2]
            ]
        ];
    }

    private function review(array $last): CampaignReview
    {
        $rules = $this->createStub(RuleStorage::class);
        $rules->method('last')->willReturnCallback(static function (int $category) use ($last): array {
            self::assertSame(9, $category);
            return $last;
        });
        return new CampaignReview(
            $this->createStub(CampaignStorage::class),
            $this->createStub(CampaignClock::class),
            $this->createStub(CampaignPlan::class),
            $this->createStub(Catalog::class),
            $rules,
            $this->createStub(StoreManagerInterface::class)
        );
    }

    public function testAcceptsUnchangedIdentityAndHistory(): void
    {
        $entry = self::entry();
        $native = ['links' => $entry['snapshot']['links'], 'positions' => $entry['snapshot']['base']];
        self::assertTrue($this->review(['change_id' => '7'])->intact($entry, $native));
    }

    public function testRejectsRecreatedLinksAndChangedPositions(): void
    {
        $entry = self::entry();
        $review = $this->review(['change_id' => 7]);
        self::assertFalse($review->intact($entry, [
            'links' => [1 => 101, 2 => 999],
            'positions' => $entry['snapshot']['base']
        ]));
        self::assertFalse($review->intact($entry, [
            'links' => $entry['snapshot']['links'],
            'positions' => [1 => 10, 2 => 21]
        ]));
    }

    #[DataProvider('previousHistory')]
    public function testOnlyPriorCampaignRestoresCanPreserveTheBase(
        array $last,
        bool $expected
    ): void {
        $entry = self::entry();
        $native = ['links' => $entry['snapshot']['links'], 'positions' => $entry['snapshot']['base']];
        self::assertSame($expected, $this->review($last)->intact($entry, $native));
    }

    public static function previousHistory(): iterable
    {
        yield 'adjacent ended campaign' => [[
            'change_id' => 8, 'campaign_id' => 4, 'settings' => '{"action":"ended"}'
        ], true];
        yield 'adjacent stopped campaign' => [[
            'change_id' => 8, 'campaign_id' => 4, 'settings' => '{"action":"stopped"}'
        ], true];
        yield 'manual change' => [[
            'change_id' => 8, 'campaign_id' => null, 'settings' => '{"action":"ended"}'
        ], false];
        yield 'campaign publication' => [[
            'change_id' => 8, 'campaign_id' => 4, 'settings' => '{"action":"active"}'
        ], false];
        yield 'manual reorder' => [[
            'change_id' => 8, 'campaign_id' => 0, 'settings' => '{"action":"publish"}'
        ], false];
    }

    #[DataProvider('campaignModes')]
    public function testChecksTheCurrentModeAndRejectsLaterHistory(string $mode): void
    {
        $entry = self::entry($mode);
        $native = ['links' => $entry['snapshot']['links'], 'positions' => $entry['snapshot'][$mode]];
        self::assertTrue($this->review(['change_id' => 7])->intact($entry, $native));
        self::assertFalse($this->review([
            'change_id' => 8, 'campaign_id' => 4, 'settings' => '{"action":"ended"}'
        ])->intact($entry, $native));
        $native['positions'] = $entry['snapshot']['base'];
        self::assertFalse($this->review(['change_id' => 7])->intact($entry, $native));
    }

    public static function campaignModes(): iterable
    {
        yield ['primary'];
        yield ['backup'];
    }

    public function testPriorRestoreCannotHideRecreatedLinks(): void
    {
        $entry = self::entry();
        $native = ['links' => [1 => 101, 2 => 999], 'positions' => $entry['snapshot']['base']];
        $review = $this->review(['change_id' => 8, 'campaign_id' => 4, 'settings' => '{"action":"ended"}']);
        self::assertFalse($review->intact($entry, $native));
    }
}
