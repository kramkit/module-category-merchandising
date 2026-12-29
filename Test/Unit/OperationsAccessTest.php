<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\OperationsAccess;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\TestCase;

class OperationsAccessTest extends TestCase
{
    public function testEveryReadGrantIsRequiredWithoutWritePermissions(): void
    {
        $grants = OperationsAccess::READ;
        $policy = $this->createStub(AuthorizationInterface::class);
        $policy->method('isAllowed')->willReturnCallback(
            static function (string $resource) use (&$grants): bool {
                return in_array($resource, $grants, true);
            }
        );
        $access = new OperationsAccess($policy);
        self::assertTrue($access->allowed());
        foreach (OperationsAccess::READ as $missing) {
            $grants = array_values(array_diff(OperationsAccess::READ, [$missing]));
            self::assertFalse($access->allowed(), $missing);
        }
        $grants = [
            'KramKit_CategoryMerchandising::preview', 'KramKit_CategoryMerchandising::publish',
            'KramKit_CategoryMerchandising::queue', 'KramKit_CategoryMerchandising::recheck'
        ];
        self::assertFalse($access->allowed());
    }
}
