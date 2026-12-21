<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ContainerDumpingGate;
use Intakt\Gates\PhpStanWorkers;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\ScopeFailure;
use Override;
use PHPStan\Parallel\Scheduler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(PhpStanWorkers::class)]
#[CoversClass(ContainerDumpingGate::class)]
#[UsesClass(ProcessRunner::class)]
final class PhpStanWorkersTest extends SandboxTestCase
{
    private const string INCLUDE = __DIR__.'/../../config/gates/phpstan-workers.php';

    // Because these are PHPStan's own defaults for parallel.jobSize and parallel.minimumNumberOfJobsPerProcess, which this repository leaves as they are.
    private const int FILES_PER_JOB = 20;

    private const int JOBS_PER_WORKER = 2;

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
        yield 'one ending in a newline' => ["1\n"];
        yield 'two ending in a newline' => ["2\n"];
        yield 'overflowing' => ['99999999999999999999'];
    }

    public function testACapOfOneLetsTheSchedulerPlanExactlyOneWorkerForManyFilesAndProcessors(): void
    {
        self::assertSame(1, $this->workersPlannedFor(200, 8, '1'));
    }

    public function testACapOfTwoLetsTheSchedulerPlanExactlyTwoWorkersForManyFilesAndProcessors(): void
    {
        self::assertSame(2, $this->workersPlannedFor(200, 8, '2'));
    }

    public function testACapOfTwoForcesNothingOnOneProcessor(): void
    {
        self::assertSame(1, $this->workersPlannedFor(200, 1, '2'));
    }

    public function testACapOfTwoForcesNothingForASmallFileSet(): void
    {
        self::assertSame(1, $this->workersPlannedFor(5, 8, '2'));
    }

    public function testWithoutACapPhpstanPlansItsWorkersItself(): void
    {
        self::assertSame([], require self::INCLUDE);
        self::assertSame(5, $this->workersPlannedFor(200, 8, null));
    }

    public function testACapOfTwoStartsExactlyTwoRealWorkersOnTwoAllowedProcessors(): void
    {
        $processors = $this->twoAllowedProcessors();
        $tree = $this->emptySandbox();
        $configuration = "includes:\n    - ".realpath(self::INCLUDE)."\nparameters:\n    level: 0\n    tmpDir: ".$tree->root."/cache\n    paths:\n        - src\n";
        $tree->write('phpstan.neon', $configuration);

        foreach (range(1, 200) as $number) {
            $tree->write('src/File'.$number.'.php', "<?php\n");
        }

        $command = ['taskset', '--cpu-list', $processors, PHP_BINARY, dirname(__DIR__, 2).'/vendor/bin/phpstan', 'analyse', '-vvv', '--no-progress', '--no-interaction', '--memory-limit=1G', '--configuration=phpstan.neon'];
        $result = new ProcessRunner()->run($command, $tree->root, [PhpStanWorkers::VARIABLE => '2']);

        self::assertSame(1, preg_match('/# of spawned processes:\s+(\d+)/', $result->errors, $matches), $result->errors);
        self::assertSame('2', $matches[1]);
    }

    #[DataProvider('invalidValues')]
    public function testAnInvalidCapIsRefusedWithAMessageNamingTheSetting(string $value): void
    {
        putenv(PhpStanWorkers::VARIABLE.'='.$value);

        $this->expectException(ScopeFailure::class);
        $this->expectExceptionMessageMatches('/^'.PhpStanWorkers::VARIABLE.' names no number of PHPStan analysis workers/');

        PhpStanWorkers::fromEnvironment();
    }

    #[DataProvider('invalidValues')]
    public function testTheIncludeRefusesAnInvalidCap(string $value): void
    {
        putenv(PhpStanWorkers::VARIABLE.'='.$value);

        $this->expectException(ScopeFailure::class);

        require self::INCLUDE;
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
        parent::setUp();
        $this->before = getenv(PhpStanWorkers::VARIABLE);
        putenv(PhpStanWorkers::VARIABLE);
    }

    #[Override]
    protected function tearDown(): void
    {
        putenv(false === $this->before ? PhpStanWorkers::VARIABLE : PhpStanWorkers::VARIABLE.'='.$this->before);
        parent::tearDown();
    }

    // Because PHPStan's own scheduler decides the worker count from the include's setting, it plans here with a given processor count, so the host's processors do not matter.
    private function workersPlannedFor(int $files, int $processors, ?string $cap): int
    {
        if (null !== $cap) {
            putenv(PhpStanWorkers::VARIABLE.'='.$cap);
        }

        $configuration = require self::INCLUDE;
        $maximum = $configuration['parameters']['parallel']['maximumNumberOfProcesses'] ?? Scheduler::AUTO;
        $paths = array_map(static fn (int $number): string => 'src/File'.$number.'.php', range(1, $files));

        return new Scheduler(self::FILES_PER_JOB, $maximum, self::JOBS_PER_WORKER)
            ->scheduleWork($processors, $paths, static fn (): int => 1)
            ->getNumberOfProcesses();
    }

    // Because a valid processor set may leave out processor 0 or offer fewer than two, the real check takes two of the processors this process may use, or is skipped.
    private function twoAllowedProcessors(): string
    {
        $status = is_readable('/proc/self/status') ? file_get_contents('/proc/self/status') : false;

        if (false === $status || 1 !== preg_match('/^Cpus_allowed_list:\s*([\d,-]+)\s*$/m', $status, $list)) {
            self::markTestSkipped('This host names no processors this process may use.');
        }

        if ('' === trim(new ProcessRunner()->run(['sh', '-c', 'command -v taskset'], dirname(__DIR__, 2))->output)) {
            self::markTestSkipped('This host has no taskset to pin PHPStan to two processors.');
        }

        $allowed = [];

        foreach (explode(',', $list[1]) as $range) {
            $bounds = explode('-', $range);
            $allowed = [...$allowed, ...range((int) $bounds[0], (int) ($bounds[1] ?? $bounds[0]))];
        }

        if (count($allowed) < 2) {
            self::markTestSkipped('This host offers fewer than two processors to this process.');
        }

        return $allowed[0].','.$allowed[1];
    }
}
