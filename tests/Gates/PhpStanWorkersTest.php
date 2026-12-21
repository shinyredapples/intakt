<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\PhpStanWorkers;
use Intakt\Gates\ScopeFailure;
use Intakt\Gates\StaticAnalysisGate;
use Override;
use PHPStan\Parallel\Scheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpStanWorkers::class)]
#[CoversClass(StaticAnalysisGate::class)]
final class PhpStanWorkersTest extends TestCase
{
    private const string INCLUDE = __DIR__.'/../../config/gates/phpstan-workers.php';

    private string|false $before = false;

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidValues(): iterable
    {
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'negative' => ['-2'];
        yield 'fractional' => ['1.5'];
        yield 'not a number' => ['many'];
        yield 'padded' => [' 2'];
        yield 'overflowing' => ['99999999999999999999'];
    }

    public function testACapOfOneSchedulesExactlyOneWorkerForManyFilesAndProcessors(): void
    {
        putenv(PhpStanWorkers::VARIABLE.'=1');

        self::assertSame(1, $this->workersFor(200, 8));
    }

    public function testACapOfTwoSchedulesExactlyTwoWorkersForManyFilesAndProcessors(): void
    {
        putenv(PhpStanWorkers::VARIABLE.'=2');

        self::assertSame(2, $this->workersFor(200, 8));
    }

    public function testACapOfTwoForcesNothingOnOneProcessor(): void
    {
        putenv(PhpStanWorkers::VARIABLE.'=2');

        self::assertSame(1, $this->workersFor(200, 1));
    }

    public function testACapOfTwoForcesNothingForASmallFileSet(): void
    {
        putenv(PhpStanWorkers::VARIABLE.'=2');

        self::assertSame(1, $this->workersFor(5, 8));
    }

    public function testWithoutACapPhpstanChoosesItsWorkersItself(): void
    {
        self::assertSame([], require self::INCLUDE);
        self::assertGreaterThan(2, $this->workersFor(400, 8));
    }

    #[DataProvider('invalidValues')]
    public function testAnInvalidCapIsRefusedWithAMessageNamingTheSetting(string $value): void
    {
        putenv(PhpStanWorkers::VARIABLE.'='.$value);

        $this->expectException(ScopeFailure::class);
        $this->expectExceptionMessage(PhpStanWorkers::VARIABLE.' names no number of PHPStan analysis workers');

        PhpStanWorkers::fromEnvironment();
    }

    #[DataProvider('invalidValues')]
    public function testAnInvalidCapFailsOnlyThePhpstanGate(string $value): void
    {
        $sandbox = Sandbox::withFixturesInFolders('loose-condition');

        try {
            $run = $sandbox->checkWith([PhpStanWorkers::VARIABLE => $value], '--only=phpstan');
        } finally {
            $sandbox->remove();
        }

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertTrue($run->failed('phpstan'), $run->output());
        self::assertStringContainsString(PhpStanWorkers::VARIABLE.' names no number', $run->findingsOf('phpstan'));
    }

    public function testACappedRunStillReportsTheKnownFinding(): void
    {
        $sandbox = Sandbox::withFixturesInFolders('loose-condition');
        $sandbox->borrowKernel();

        try {
            $run = $sandbox->checkWith([PhpStanWorkers::VARIABLE => '1'], '--only=phpstan');
        } finally {
            $sandbox->remove();
        }

        self::assertTrue($run->failed('phpstan'), $run->output());
        self::assertMatchesRegularExpression('~ if\.condNotBoolean ~', $run->findingsOf('phpstan'));
    }

    #[Override]
    protected function setUp(): void
    {
        $this->before = getenv(PhpStanWorkers::VARIABLE);
        putenv(PhpStanWorkers::VARIABLE);
    }

    #[Override]
    protected function tearDown(): void
    {
        putenv(false === $this->before ? PhpStanWorkers::VARIABLE : PhpStanWorkers::VARIABLE.'='.$this->before);
    }

    // the scheduler is PHPStan's own, built with its defaults (20 files a job, 2 jobs a process) and the ceiling the include sets
    private function workersFor(int $files, int $processors): int
    {
        $configuration = require self::INCLUDE;
        $ceiling = $configuration['parameters']['parallel']['maximumNumberOfProcesses'] ?? Scheduler::AUTO;
        $schedule = new Scheduler(20, $ceiling, 2)->scheduleWork($processors, array_map(static fn (int $n): string => 'File'.$n.'.php', range(1, $files)), static fn (): int => 1);

        return $schedule->getNumberOfProcesses();
    }
}
