<?php
declare(strict_types=1);

namespace KramKit\CategoryMerchandising\Test\Unit;

use KramKit\CategoryMerchandising\Console\Command\StatusCommand;
use KramKit\CategoryMerchandising\Model\OperationalStatus;
use Magento\Framework\Console\Cli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class StatusCommandTest extends TestCase
{
    #[DataProvider('reports')]
    public function testExitCodeMatchesMachineReadableDecision(bool $drain, bool $ok): void
    {
        $service = $this->createMock(OperationalStatus::class);
        $report = ['ok' => $ok, 'mode' => $drain ? 'drain' : 'health'];
        $service->expects(self::once())->method('read')->with($drain)->willReturn($report);
        $command = new CommandTester(new StatusCommand($service));
        $code = $command->execute(['--json' => true, '--drain' => $drain]);
        self::assertSame($ok ? Cli::RETURN_SUCCESS : Cli::RETURN_FAILURE, $code);
        self::assertSame($report, json_decode($command->getDisplay(), true, 8, JSON_THROW_ON_ERROR));
    }

    public static function reports(): iterable
    {
        yield [true, true];
        yield [true, false];
        yield [false, true];
        yield [false, false];
    }

    public function testUnavailableDatabaseFailsWithoutExposingDiagnostics(): void
    {
        $service = $this->createStub(OperationalStatus::class);
        $service->method('read')->willThrowException(new \RuntimeException('Internal connection details'));
        $command = new CommandTester(new StatusCommand($service));
        self::assertSame(Cli::RETURN_FAILURE, $command->execute(['--json' => true]));
        self::assertSame(['ok' => false, 'error' => 'unavailable'], json_decode($command->getDisplay(), true));
    }
}
