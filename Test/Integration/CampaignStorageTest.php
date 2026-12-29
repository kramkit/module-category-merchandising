<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Integration;

use KramKit\CategoryMerchandising\Model\CampaignConflict;
use KramKit\CategoryMerchandising\Model\CampaignStorage;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Exercise real schedule windows, immutable snapshots, event history and queue pagination.
 */
#[DbIsolation]
class CampaignStorageTest extends TestCase
{
    private const CATEGORY = 900004;

    public function testReservationHistoryAndDuePages(): void
    {
        $manager = Bootstrap::getObjectManager();
        $storage = $manager->get(CampaignStorage::class);
        $resource = $manager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $ownTransaction = !$db->getTransactionLevel();
        if ($ownTransaction) {
            $db->beginTransaction();
        }
        try {
            $definition = [
                'id' => 0, 'version' => 0, 'categoryId' => self::CATEGORY, 'storeId' => 1,
                'state' => 'draft', 'startUtc' => '2030-04-10 10:00:00', 'endUtc' => '2030-04-10 11:00:00',
                'retryAt' => null, 'snapshot' => ['base' => [5 => 100, 2 => 900]]
            ];
            $draft = $storage->save($definition, 'create', 1);
            self::assertSame(0, $storage->overlap(self::CATEGORY, $definition));
            $approval = $draft;
            $approval['state'] = 'approved';
            $approved = $storage->save($approval, 'approve', 2);
            self::assertSame($approved['id'], $storage->overlap(self::CATEGORY, $definition));
            self::assertSame(0, $storage->overlap(self::CATEGORY, [
                'startUtc' => $definition['endUtc'], 'endUtc' => '2030-04-11 18:00:00'
            ]));
            self::assertSame($approved, $storage->get(self::CATEGORY, $approved['id'], 2));
            self::assertArrayNotHasKey('snapshot', $storage->calendar(self::CATEGORY)[0]);
            try {
                $storage->save($draft, 'cancel', 1);
                self::fail('The superseded draft cannot be cancelled.');
            } catch (CampaignConflict $error) {
                self::assertStringContainsString('changed', $error->getMessage());
            }
            $events = $resource->getTableName('kramkit_merch_campaign_event');
            self::assertSame(['create', 'approve'], $db->fetchCol(
                $db->select()->from($events, ['operation'])
                    ->where('campaign_id = ?', $approved['id'])->order('version ASC')
            ));
            $audit = $storage->events($approved['id']);
            self::assertSame(['approve', 'create'], array_column($audit, 'operation'));
            self::assertSame([2, 1], array_column($audit, 'actor'));
            $definition['state'] = 'scheduled';
            $wanted = [];
            foreach (range(1, 55) as $offset) {
                $definition['categoryId'] = self::CATEGORY + $offset;
                $wanted[] = $storage->save($definition, 'schedule', 3)['id'];
            }
            $actual = [];
            foreach ($storage->due($definition['startUtc']) as $row) {
                if (in_array((int)$row['campaign_id'], $wanted, true)) {
                    $actual[] = (int)$row['campaign_id'];
                }
            }
            self::assertSame($wanted, $actual);
            $db->insert($resource->getTableName('kramkit_merch_change'), [
                'category_id' => self::CATEGORY, 'store_id' => 1, 'admin_id' => 3,
                'campaign_id' => $approved['id'], 'settings' => '{"action":"ended"}',
                'before_positions' => '{}', 'after_positions' => '{}'
            ]);
            $last = $manager->get(RuleStorage::class)->last(self::CATEGORY);
            self::assertSame($approved['id'], (int)$last['campaign_id']);
        } finally {
            if ($ownTransaction) {
                $db->rollBack();
            }
        }
    }
}
