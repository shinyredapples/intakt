<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\PhpStanWorkers;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\ScopeFailure;
use Intakt\Gates\StaticAnalysisGate;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(PhpStanWorkers::class)]
#[CoversClass(StaticAnalysisGate::class)]
#[UsesClass(ProcessRunner::class)]
final class PhpStanWorkersTest extends SandboxTestCase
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

    public function testACapOfOneStartsExactlyOneWorkerForManyFilesAndProcessors(): void
    {
        self::assertSame(1, $this->workersStartedFor(200, '0-7', '1'));
    }

    public function testACapOfTwoStartsExactlyTwoWorkersForManyFilesAndProcessors(): void
    {
        self::assertSame(2, $this->workersStartedFor(200, '0-7', '2'));
    }

    public function testACapOfTwoForcesNothingOnOneProcessor(): void
    {
        self::assertSame(1, $this->workersStartedFor(200, '0', '2'));
    }

    public function testACapOfTwoForcesNothingForASmallFileSet(): void
    {
        self::assertSame(1, $this->workersStartedFor(5, '0-7', '2'));
    }

    public function testWithoutACapPhpstanChoosesItsWorkersItself(): void
    {
        self::assertSame([], require self::INCLUDE);
        self::assertGreaterThan(2, $this->workersStartedFor(200, '0-7', null));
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

    // Because PHPStan prints what its own scheduler decided, the real binary runs with this repository's include on a tree of trivial files, pinned to the given processors.
    private function workersStartedFor(int $files, string $processors, ?string $cap): int
    {
        $tree = $this->emptySandbox();
        $configuration = "includes:\n    - ".realpath(self::INCLUDE)."\nparameters:\n    level: 0\n    tmpDir: ".$tree->root."/cache\n    paths:\n        - src\n";
        $tree->write('phpstan.neon', $configuration);

        foreach (range(1, $files) as $number) {
            $tree->write('src/File'.$number.'.php', "<?php\n");
        }

        $command = ['taskset', '--cpu-list', $processors, PHP_BINARY, dirname(__DIR__, 2).'/vendor/bin/phpstan', 'analyse', '-vvv', '--no-progress', '--no-interaction', '--memory-limit=1G', '--configuration=phpstan.neon'];
        $result = new ProcessRunner()->run($command, $tree->root, null === $cap ? [] : [PhpStanWorkers::VARIABLE => $cap]);

        if (1 !== preg_match('/# of spawned processes:\s+(\d+)/', $result->errors, $matches)) {
            self::fail($result->errors);
        }

        return (int) $matches[1];
    }
}
