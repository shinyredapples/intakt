<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

// A pull request's analyser caches must never reach main's scope: PHPStan's result cache is PHP that a later run includes.
#[CoversNothing]
final class GatesCacheWorkflowTest extends TestCase
{
    private const string WORKFLOW = __DIR__.'/../../.github/workflows/ci.yml';

    public function testTheCheckJobRestoresTheGatesCacheWithOnlyMainsLatestAsTheFallback(): void
    {
        $restore = $this->step('Restore the gates cache');

        self::assertStringStartsWith('actions/cache/restore@', $restore['uses'] ?? '');
        self::assertSame('${{ runner.temp }}/gates-cache', $restore['with']['path'] ?? null);
        self::assertSame('${{ steps.gates-cache-name.outputs.name }}', $restore['with']['key'] ?? null);
        // Because a pull request's own ref names no saved entry: only main's runs save.
        self::assertSame('gates-${{ runner.os }}-main-${{ hashFiles(\'composer.lock\', \'config/gates/**\') }}-', $restore['with']['restore-keys'] ?? null);
    }

    public function testTheGatesCacheKeyHashesTheLockAndEverythingUnderTheGatesConfiguration(): void
    {
        $name = $this->step('Name the gates cache');

        self::assertSame('${{ hashFiles(\'composer.lock\', \'config/gates/**\') }}', $name['env']['CONFIG_HASH'] ?? null);
        self::assertStringContainsString('$GITHUB_REF_NAME-$CONFIG_HASH-$GITHUB_SHA', $name['run'] ?? '');
    }

    // Because PHP CS Fixer's own cache signature ignores the code of Intakt's fixers, a key that missed them would let a changed fixer skip files.
    public function testTheGatesCacheKeyCoversTheSourcesUnderConfigGatesSrc(): void
    {
        $pattern = 'config/gates/**';
        $sources = glob(__DIR__.'/../../config/gates/src/PhpCsFixer/*.php');

        self::assertIsArray($sources);
        self::assertNotSame([], $sources);
        self::assertStringContainsString("'".$pattern."'", $this->step('Name the gates cache')['env']['CONFIG_HASH'] ?? '');
        self::assertStringContainsString("'".$pattern."'", $this->step('Restore the gates cache')['with']['restore-keys'] ?? '');

        foreach ($sources as $source) {
            self::assertTrue(fnmatch($pattern, 'config/gates/src/PhpCsFixer/'.basename($source)), $source);
        }
    }

    public function testOnlyARunOnMainSavesTheGatesCache(): void
    {
        $save = $this->step('Save the gates cache');

        self::assertSame("\${{ !cancelled() && (steps.gates.outcome == 'success' || steps.gates.outcome == 'failure') && ((github.event_name == 'push' && github.ref == 'refs/heads/main') || needs.ref.outputs.main == 'true') }}", $save['if'] ?? null);
        self::assertStringStartsWith('actions/cache/save@', $save['uses'] ?? '');
        self::assertSame('${{ steps.gates-cache-name.outputs.name }}', $save['with']['key'] ?? null);
    }

    // Because an Actions cache entry cannot be overwritten, a later run on the same commit must save what it added under a key of its own.
    public function testEachRunOnMainSavesUnderItsOwnKeyThatMainsRestorePrefixFinds(): void
    {
        $runs = [['GITHUB_RUN_ID' => '1', 'GITHUB_RUN_ATTEMPT' => '1'], ['GITHUB_RUN_ID' => '1', 'GITHUB_RUN_ATTEMPT' => '2'], ['GITHUB_RUN_ID' => '2', 'GITHUB_RUN_ATTEMPT' => '1']];
        $keys = array_map(fn (array $run): string => $this->outputOf('Name the gates cache', $run), $runs);

        self::assertCount(3, array_unique($keys));
        foreach ($keys as $key) {
            self::assertStringStartsWith('name=gates-Linux-main-hash-sha-', $key);
        }
    }

    // Because setup counts against the job's 20 minutes, the gates are timed from the job's first step.
    public function testTheGatesStepTakesItsLimitFromTheJobsStartInsideTheJobsTwentyMinutes(): void
    {
        $job = $this->checkJob();
        $gates = array_find($job['steps'], static fn (array $step): bool => 'Run the gates' === ($step['name'] ?? null));

        self::assertSame(20, $job['timeout-minutes'] ?? null);
        self::assertSame("Note the job's start", $job['steps'][0]['name'] ?? null);
        self::assertSame(['MAIN' => '${{ needs.ref.outputs.main }}', 'STARTED' => '${{ steps.job-start.outputs.at }}'], $this->step('Time the gates')['env'] ?? null);
        self::assertSame(['gates', '${{ fromJSON(steps.gates-time.outputs.minutes) }}'], [$gates['id'] ?? null, $gates['timeout-minutes'] ?? null]);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function gatesTimes(): iterable
    {
        yield 'main, at most 15' => ['true', 0, 'minutes=15'];
        yield 'main, until 16 minutes into the job' => ['true', 330, 'minutes=10'];
        yield 'main, at least 1' => ['true', 1200, 'minutes=1'];
        yield 'any other run, the job\'s 20' => ['false', 330, 'minutes=20'];
    }

    #[DataProvider('gatesTimes')]
    public function testTheGatesOnMainsNightlyAndManualRunsEndWithTimeLeftToSave(string $main, int $elapsed, string $output): void
    {
        self::assertSame($output, $this->outputOf('Time the gates', ['MAIN' => $main, 'STARTED' => (string) (new NativeClock()->now()->getTimestamp() - $elapsed)]));
    }

    public function testTheGatesContainerGetsTheRestoredDirectoryAsItsCache(): void
    {
        $run = $this->step('Run the gates')['run'] ?? '';

        self::assertStringContainsString('--volume "$gates_cache:/gates-cache" --env INTAKT_GATES_CACHE=/gates-cache', $run);
        self::assertStringContainsString('gates_cache="$RUNNER_TEMP/gates-cache"', $run);
    }

    // Because a step timeout signals only the docker client, the analysers must be stopped before the cache is archived.
    public function testAFailedGatesStepStopsItsNamedContainerBeforeTheCacheIsSaved(): void
    {
        $names = array_map(static fn (array $step): string => is_string($step['name'] ?? null) ? $step['name'] : '', $this->checkJob()['steps']);
        $stop = $this->step('Stop the gates container');
        $container = '"intakt-gates-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT"';

        self::assertStringContainsString('docker run --rm --name '.$container.' ', $this->step('Run the gates')['run'] ?? '');
        self::assertSame("\${{ !cancelled() && steps.gates.outcome == 'failure' }}", $stop['if'] ?? null);
        self::assertStringStartsWith('docker rm --force '.$container, $stop['run'] ?? '');
        self::assertLessThan(array_search('Save the gates cache', $names, true), array_search('Stop the gates container', $names, true));
        self::assertGreaterThan(array_search('Run the gates', $names, true), array_search('Stop the gates container', $names, true));
    }

    public function testNoSecretIsReadInTheGatesCacheSteps(): void
    {
        foreach (['Name the gates cache', 'Restore the gates cache', 'Save the gates cache'] as $name) {
            self::assertStringNotContainsString('secrets.', json_encode($this->step($name), JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param array<string, string> $environment
     */
    private function outputOf(string $step, array $environment): string
    {
        $process = new Process(['bash', '-c', $this->step($step)['run'] ?? ''], null, ['RUNNER_OS' => 'Linux', 'GITHUB_REF_NAME' => 'main', 'CONFIG_HASH' => 'hash', 'GITHUB_SHA' => 'sha', 'GITHUB_OUTPUT' => '/dev/stdout', ...$environment]);

        return trim($process->mustRun()->getOutput());
    }

    /**
     * @return array{timeout-minutes?: int, steps: list<array<string, mixed>>}
     */
    private function checkJob(): array
    {
        /** @var array{jobs: array{check: array{timeout-minutes?: int, steps: list<array<string, mixed>>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        return $workflow['jobs']['check'];
    }

    /**
     * @return array{uses?: string, if?: string, run?: string, with?: array<string, string>, env?: array<string, string>}
     */
    private function step(string $name): array
    {
        /** @var array{jobs: array{check: array{steps: list<array{name?: string, uses?: string, if?: string, run?: string, with?: array<string, string>, env?: array<string, string>}>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);
        $step = array_find($workflow['jobs']['check']['steps'], static fn (array $step): bool => $name === ($step['name'] ?? null));
        self::assertIsArray($step, 'The check job of ci.yml has no step named '.$name.'.');

        return $step;
    }
}
