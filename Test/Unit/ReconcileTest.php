<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Cron\Reconcile;
use KramKit\CategoryMerchandising\Model\RuleManager;
use KramKit\CategoryMerchandising\Model\RuleStorage;
use KramKit\CategoryMerchandising\Model\WorkerAccess;
use Magento\Framework\Acl;
use Magento\Framework\Acl\Builder;
use Magento\Framework\Acl\BuilderFactory;
use Magento\Framework\Authorization\Policy\Acl as Policy;
use Magento\Framework\Authorization\Policy\AclFactory;
use Magento\User\Model\ResourceModel\User as UserResource;
use Magento\User\Model\User;
use Magento\User\Model\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ReconcileTest extends TestCase
{
    private const RESOURCES = [
        'KramKit_CategoryMerchandising::preview',
        'KramKit_CategoryMerchandising::rules',
        'KramKit_CategoryMerchandising::publish',
        'Magento_Catalog::categories'
    ];

    private function worker(UserFactory $users, UserResource $resource, Policy $policy): WorkerAccess
    {
        $acl = $this->createStub(Acl::class);
        $acl->method('hasResource')->willReturn(true);
        $builder = $this->createStub(Builder::class);
        $builder->method('getAcl')->willReturn($acl);
        $builders = $this->createStub(BuilderFactory::class);
        $builders->method('create')->willReturn($builder);
        $policies = $this->createStub(AclFactory::class);
        $policies->method('create')->willReturn($policy);
        return new WorkerAccess($users, $resource, $builders, $policies);
    }

    private function storage(array $rows): RuleStorage
    {
        $storage = $this->createStub(RuleStorage::class);
        $storage->method('scheduled')->willReturn((static function () use ($rows): \Generator {
            yield from $rows;
        })());
        return $storage;
    }

    #[DataProvider('unauthorizedOwners')]
    public function testUnauthorizedOwnerCannotReconcile(
        int $id,
        bool $active,
        ?int $role,
        ?string $denied
    ): void {
        $storage = $this->storage([['category_id' => 7, 'owner_id' => 12, 'version' => 3]]);
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getIsActive')->willReturn($active);
        $user->method('getAclRole')->willReturn($role);
        $users = $this->createMock(UserFactory::class);
        $users->expects(self::once())->method('create')->willReturn($user);
        $resource = $this->createMock(UserResource::class);
        $resource->expects(self::once())->method('load')->with($user, 12);
        $policy = $denied === null ? $this->createMock(Policy::class) : $this->createStub(Policy::class);
        if ($denied === null) {
            $policy->expects(self::never())->method('isAllowed');
        } else {
            $policy->method('isAllowed')->willReturnCallback(
                static function ($roleId, $resourceId) use ($denied): bool {
                    self::assertSame('23', $roleId);
                    return $resourceId !== $denied;
                }
            );
        }
        $manager = $this->createMock(RuleManager::class);
        $manager->expects(self::never())->method('reconcile');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            'Scheduled category rule requires an authorized owner.',
            ['category' => 7, 'owner' => 12, 'version' => 3]
        );
        $logger->expects(self::never())->method('error');

        (new Reconcile($storage, $manager, $this->worker($users, $resource, $policy), $logger))->execute();
    }

    public static function unauthorizedOwners(): iterable
    {
        yield 'missing user' => [0, false, null, null];
        yield 'inactive user' => [12, false, 23, null];
        yield 'missing role' => [12, true, null, null];
        foreach (self::RESOURCES as $resource) {
            yield 'denied ' . $resource => [12, true, 23, $resource];
        }
    }

    public function testAuthorizedRulesContinueAfterFailureAndLogRefreshProblems(): void
    {
        $storage = $this->storage([
            ['category_id' => 7, 'owner_id' => 12, 'version' => 3],
            ['category_id' => 8, 'owner_id' => 12, 'version' => 4],
            ['category_id' => 9, 'owner_id' => 12, 'version' => 5],
            ['category_id' => 10, 'owner_id' => 12, 'version' => 6]
        ]);
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(12);
        $user->method('getIsActive')->willReturn(true);
        $user->method('getAclRole')->willReturn(23);
        $users = $this->createMock(UserFactory::class);
        $users->expects(self::exactly(4))->method('create')->willReturn($user);
        $resource = $this->createMock(UserResource::class);
        $resource->expects(self::exactly(4))->method('load')->with($user, 12);
        $policy = $this->createMock(Policy::class);
        $checked = [];
        $policy->expects(self::exactly(16))->method('isAllowed')->willReturnCallback(
            static function ($role, $resourceId) use (&$checked): bool {
                self::assertSame('23', $role);
                $checked[] = $resourceId;
                return true;
            }
        );
        $failure = new \RuntimeException('Reconciliation failed');
        $manager = $this->createMock(RuleManager::class);
        $manager->expects(self::exactly(4))->method('reconcile')->willReturnCallback(
            static function (int $category, int $version, int $owner) use ($failure): array {
                self::assertSame(12, $owner);
                self::assertSame($category - 4, $version);
                return match ($category) {
                    7 => throw $failure,
                    8 => ['refresh' => 'failed'],
                    9 => ['refresh' => 'invalid'],
                    10 => ['refresh' => 'ready']
                };
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $errors = [];
        $logger->expects(self::exactly(3))->method('error')->willReturnCallback(
            static function ($message, $context) use (&$errors): void {
                $errors[] = [$message, $context];
            }
        );
        $logger->expects(self::never())->method('warning');

        (new Reconcile($storage, $manager, $this->worker($users, $resource, $policy), $logger))->execute();

        self::assertSame(array_merge(...array_fill(0, 4, self::RESOURCES)), $checked);
        self::assertSame([
            ['Scheduled category rule failed.', [
                'category' => 7, 'owner' => 12, 'version' => 3, 'exception' => $failure
            ]],
            ['Scheduled category rule requires indexer attention.', ['category' => 8, 'owner' => 12, 'version' => 4]],
            ['Scheduled category rule requires indexer attention.', ['category' => 9, 'owner' => 12, 'version' => 5]]
        ], $errors);
    }
}
