<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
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

        self::assertSame("\${{ !cancelled() && (steps.gates.outcome == 'success' || steps.gates.outcome == 'failure') && steps.gates-stop.outcome != 'failure' && ((github.event_name == 'push' && github.ref == 'refs/heads/main') || needs.ref.outputs.main == 'true') }}", $save['if'] ?? null);
        self::assertStringStartsWith('actions/cache/save@', $save['uses'] ?? '');
        self::assertSame('${{ steps.gates-cache-name.outputs.name }}', $save['with']['key'] ?? null);
    }

    // Because an Actions cache entry cannot be overwritten, a later run on the same commit saves under a key of its own.
    public function testEachRunOnMainSavesUnderItsOwnKeyThatMainsRestorePrefixFinds(): void
    {
        $first = $this->outputOf('Name the gates cache', ['GITHUB_RUN_ID' => '1', 'GITHUB_RUN_ATTEMPT' => '1']);
        $retry = $this->outputOf('Name the gates cache', ['GITHUB_RUN_ID' => '1', 'GITHUB_RUN_ATTEMPT' => '2']);

        self::assertSame(['name=gates-Linux-main-hash-sha-1-1', 'name=gates-Linux-main-hash-sha-1-2'], [$first, $retry]);
    }

    // Because setup counts against the job's 20 minutes, the gates are timed from the job's first step.
    public function testTheGatesStepTakesItsLimitFromTheJobsStart(): void
    {
        $job = $this->checkJob();
        $gates = array_find($job['steps'], static fn (array $step): bool => 'Run the gates' === ($step['name'] ?? null));

        self::assertSame([20, "Note the job's start"], [$job['timeout-minutes'] ?? null, $job['steps'][0]['name'] ?? null]);
        self::assertSame(['MAIN' => '${{ needs.ref.outputs.main }}', 'STARTED' => '${{ steps.job-start.outputs.at }}'], $this->step('Time the gates')['env'] ?? null);
        self::assertSame(['gates', '${{ fromJSON(steps.gates-time.outputs.minutes) }}'], [$gates['id'] ?? null, $gates['timeout-minutes'] ?? null]);
    }

    #[TestWith(['true', 0, 'minutes=15'])]
    #[TestWith(['true', 330, 'minutes=10'])]
    #[TestWith(['true', 1200, 'minutes=1'])]
    #[TestWith(['false', 330, 'minutes=20'])]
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
    public function testAFailedGatesStepStopsItsContainerBeforeTheCacheIsSaved(): void
    {
        $order = ['Run the gates', 'Stop the gates container', 'Save the gates cache'];
        $stop = $this->step('Stop the gates container');

        self::assertStringContainsString('docker run --rm --cidfile "$RUNNER_TEMP/gates.cid" ', $this->step('Run the gates')['run'] ?? '');
        self::assertSame(['gates-stop', "\${{ !cancelled() && steps.gates.outcome == 'failure' }}"], [$stop['id'] ?? null, $stop['if'] ?? null]);
        self::assertSame($order, array_values(array_intersect(array_column($this->checkJob()['steps'], 'name'), $order)));
    }

    // Because analysers still running would write into the folder while it is archived, a container that outlives its removal fails the step.
    #[TestWith([true, 0, 1, 0])]
    #[TestWith([true, 1, 1, 0])]
    #[TestWith([true, 1, 0, 1])]
    #[TestWith([false, 1, 0, 0])]
    public function testStoppingTheGatesContainerFailsOnlyWhenItIsStillThere(bool $started, int $removal, int $inspection, int $exitCode): void
    {
        $filesystem = new Filesystem();
        $directory = $filesystem->tempnam(sys_get_temp_dir(), 'gates-stop-');
        $filesystem->remove($directory);
        $filesystem->mkdir($directory.'/bin');

        try {
            $filesystem->dumpFile($directory.'/bin/docker', "#!/usr/bin/env bash\n[ \"\$1\" = rm ] && exit ".$removal."\nexit ".$inspection."\n");
            $filesystem->chmod($directory.'/bin/docker', 0o755);
            if ($started) {
                $filesystem->dumpFile($directory.'/gates.cid', 'abc123');
            }
            $process = new Process(['bash', '-e', '-c', $this->step('Stop the gates container')['run'] ?? ''], null, ['RUNNER_TEMP' => $directory, 'PATH' => $directory.'/bin:'.getenv('PATH')]);

            self::assertSame($exitCode, $process->run());
        } finally {
            $filesystem->remove($directory);
        }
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
     * @return array{timeout-minutes?: int, steps: list<array{name?: string, id?: string, timeout-minutes?: string}>}
     */
    private function checkJob(): array
    {
        /** @var array{jobs: array{check: array{timeout-minutes?: int, steps: list<array{name?: string, id?: string, timeout-minutes?: string}>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        return $workflow['jobs']['check'];
    }

    /**
     * @return array{id?: string, uses?: string, if?: string, run?: string, with?: array<string, string>, env?: array<string, string>}
     */
    private function step(string $name): array
    {
        /** @var array{jobs: array{check: array{steps: list<array{name?: string, id?: string, uses?: string, if?: string, run?: string, with?: array<string, string>, env?: array<string, string>}>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);
        $step = array_find($workflow['jobs']['check']['steps'], static fn (array $step): bool => $name === ($step['name'] ?? null));
        self::assertIsArray($step, 'The check job of ci.yml has no step named '.$name.'.');

        return $step;
    }
}
