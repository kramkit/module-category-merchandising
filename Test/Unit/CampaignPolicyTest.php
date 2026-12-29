<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\CampaignPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CampaignPolicyTest extends TestCase
{
    private static function item(array $changes = []): array
    {
        return array_replace([
            'storeId' => 2,
            'state' => 'scheduled',
            'mode' => 'base',
            'canStop' => false,
            'readiness' => 'ready',
            'startUtc' => '2026-10-01 10:00:00',
            'endUtc' => '2026-10-01 11:00:00',
            'primary' => 'PRIMARY',
            'backup' => 'BACKUP',
            'retryAt' => null,
            'attempts' => 0
        ], $changes);
    }

    #[DataProvider('actionCases')]
    public function testActionsRequireTheStoreAndMappedPermission(
        array $changes,
        array $permissions,
        array $expected
    ): void {
        $policy = new CampaignPolicy();
        $item = self::item($changes);
        self::assertSame($expected, $policy->actions($item, $permissions, 2));
        self::assertSame([], $policy->actions($item, $permissions, 3));
        self::assertSame([], $policy->actions($item, [], 2));
    }

    public static function actionCases(): iterable
    {
        yield 'draft approval and cancellation' => [
            ['state' => 'draft'],
            ['approve' => true, 'cancel' => true],
            ['approve', 'cancel']
        ];
        yield 'draft design alone' => [['state' => 'draft'], ['design' => true], []];
        yield 'approved scheduling' => [
            ['state' => 'approved'],
            ['schedule' => true, 'cancel' => false],
            ['schedule']
        ];
        yield 'scheduled cancellation' => [
            ['state' => 'scheduled'],
            ['cancel' => true, 'schedule' => true],
            ['cancel']
        ];
        yield 'active recovery' => [
            ['state' => 'active', 'mode' => 'primary'],
            ['recover' => true],
            ['stop']
        ];
        yield 'action name is not a permission' => [
            ['state' => 'active'],
            ['stop' => true, 'recover' => false],
            []
        ];
        yield 'conflict release' => [
            ['state' => 'conflict'],
            ['recover' => true],
            ['release']
        ];
        yield 'conflict stop when safe' => [
            ['state' => 'conflict', 'mode' => 'backup', 'canStop' => true],
            ['recover' => true],
            ['release', 'stop']
        ];
        yield 'conflict cannot stop without a safe base' => [
            ['state' => 'conflict', 'mode' => 'primary', 'canStop' => false],
            ['recover' => true],
            ['release']
        ];
        yield 'base conflict cannot stop' => [
            ['state' => 'conflict', 'mode' => 'base', 'canStop' => true],
            ['recover' => true],
            ['release']
        ];
        foreach (['active', 'ended', 'stopped'] as $state) {
            foreach (['pending', 'review', 'failed'] as $readiness) {
                $actions = $state === 'active' ? ['stop', 'retry'] : ['retry'];
                yield $state . ' ' . $readiness => [
                    compact('state', 'readiness'),
                    ['recover' => true],
                    $actions
                ];
            }
        }
        yield 'finished verification has no retry' => [['state' => 'ended'], ['recover' => true], []];
    }

    #[DataProvider('transitions')]
    public function testScheduledAndActiveTransitions(
        array $changes,
        string $now,
        array $available,
        string $expected
    ): void {
        self::assertSame($expected, (new CampaignPolicy())->next(self::item($changes), $now, $available));
    }

    public static function transitions(): iterable
    {
        $both = ['PRIMARY' => true, 'BACKUP' => true];
        $backup = ['PRIMARY' => false, 'BACKUP' => true];
        $none = ['PRIMARY' => false, 'BACKUP' => false];
        yield 'before start' => [[], '2026-10-01 09:59:59', $both, 'wait'];
        yield 'at start' => [[], '2026-10-01 10:00:00', $both, 'primary'];
        yield 'late within window' => [[], '2026-10-01 10:59:59', $both, 'primary'];
        yield 'at end missed' => [[], '2026-10-01 11:00:00', $both, 'missed'];
        yield 'after end missed' => [[], '2026-10-01 12:00:00', $both, 'missed'];
        yield 'no stock at start' => [[], '2026-10-01 10:00:00', $none, 'unavailable'];
        yield 'start with backup' => [[], '2026-10-01 10:00:00', $backup, 'backup'];
        yield 'no backup configured' => [
            ['backup' => ''],
            '2026-10-01 10:00:00',
            $backup,
            'unavailable'
        ];
        yield 'active primary remains' => [
            ['state' => 'active', 'mode' => 'primary'],
            '2026-10-01 10:15:00',
            $both,
            'wait'
        ];
        yield 'switch to backup' => [
            ['state' => 'active', 'mode' => 'primary'],
            '2026-10-01 10:15:00',
            $backup,
            'backup'
        ];
        yield 'switch back to primary' => [
            ['state' => 'active', 'mode' => 'backup'],
            '2026-10-01 10:15:00',
            $both,
            'primary'
        ];
        yield 'active stock lost' => [
            ['state' => 'active', 'mode' => 'primary'],
            '2026-10-01 10:15:00',
            $none,
            'abort'
        ];
        yield 'active expires before stock evaluation' => [
            ['state' => 'active', 'mode' => 'primary'],
            '2026-10-01 11:00:00',
            $none,
            'expire'
        ];
    }

    #[DataProvider('idleStates')]
    public function testNonScheduledStatesDoNotStart(string $state): void
    {
        self::assertSame('wait', (new CampaignPolicy())->next(
            self::item(['state' => $state]),
            '2026-10-01 10:00:00',
            ['PRIMARY' => true]
        ));
    }

    public static function idleStates(): iterable
    {
        foreach (['draft', 'approved', 'conflict', 'ended', 'stopped'] as $state) {
            yield [$state];
        }
    }

    #[DataProvider('retryCases')]
    public function testBoundsVerificationRetries(array $changes, string $expected): void
    {
        $item = self::item(array_replace([
            'state' => 'ended',
            'readiness' => 'pending',
            'retryAt' => '2026-10-01 11:05:00',
            'attempts' => 0
        ], $changes));
        self::assertSame($expected, (new CampaignPolicy())->next($item, '2026-10-01 11:05:00', []));
    }

    public static function retryCases(): iterable
    {
        yield 'first verification due' => [[], 'retry'];
        yield 'last allowed verification' => [['attempts' => 2], 'retry'];
        yield 'limit reached' => [['attempts' => 3], 'wait'];
        yield 'past limit' => [['attempts' => 4], 'wait'];
        yield 'not yet due' => [['retryAt' => '2026-10-01 11:05:01'], 'wait'];
        yield 'no retry time' => [['retryAt' => null], 'wait'];
        yield 'manual review' => [['readiness' => 'review'], 'wait'];
        yield 'failure requires action' => [['readiness' => 'failed'], 'wait'];
    }
}
