<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Model\AuditAccess;
use Magento\Framework\AuthorizationInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditAccessTest extends TestCase
{
    #[DataProvider('roles')]
    public function testRequiresEveryGrant(array $grants, bool $read, bool $recheck): void
    {
        $policy = $this->createStub(AuthorizationInterface::class);
        $policy->method('isAllowed')->willReturnCallback(
            static fn(string $resource): bool => in_array($resource, $grants, true)
        );
        $access = new AuditAccess($policy);
        self::assertSame($read, $access->allowed());
        self::assertSame($recheck, $access->allowed(true));
    }

    public static function roles(): iterable
    {
        $module = 'KramKit_CategoryMerchandising::';
        $review = [$module . 'preview', $module . 'bulk'];
        $reader = [...$review, $module . 'audit'];
        $request = $module . 'recheck';
        yield 'viewer' => [[$review[0]], false, false];
        yield 'exporter' => [$review, false, false];
        yield 'publisher' => [[...$review, $module . 'publish', $module . 'queue', 'Magento_Catalog::categories'],
            false, false];
        yield 'reader' => [$reader, true, false];
        yield 'recheck' => [[...$reader, $request], true, true];
        foreach ($reader as $index => $resource) {
            $partial = $reader;
            unset($partial[$index]);
            yield 'missing ' . $resource => [[...$partial, $request], false, false];
        }
    }
}
