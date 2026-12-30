<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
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
        // Only main's runs save; only a pull request falls back to another hash, so main never saves stale analyser caches.
        self::assertSame("gates-\${{ runner.os }}-\${{ matrix.part }}-main-\${{ hashFiles('composer.lock', 'config/gates/**') }}-\n\${{ github.event_name == 'pull_request' && format('gates-{0}-{1}-main-', runner.os, matrix.part) || '' }}\n", $restore['with']['restore-keys'] ?? null);
    }

    public function testTheGatesCacheKeyHashesTheLockAndEverythingUnderTheGatesConfiguration(): void
    {
        $name = $this->step('Name the gates cache');

        self::assertSame('${{ hashFiles(\'composer.lock\', \'config/gates/**\') }}', $name['env']['CONFIG_HASH'] ?? null);
        self::assertStringContainsString('gates-$RUNNER_OS-$PART-$GITHUB_REF_NAME-$CONFIG_HASH-$GITHUB_SHA', $name['run'] ?? '');
        self::assertSame('${{ matrix.part }}', $name['env']['PART'] ?? null);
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
        self::assertSame('${{ steps.gates-cache-name.outputs.name }}-${{ github.run_id }}-${{ github.run_attempt }}', $save['with']['key'] ?? null);
    }

    public function testTheGatesStepTakesItsLimitFromTheJobsStart(): void
    {
        $job = $this->checkJob();
        $gates = array_column($job['steps'], null, 'name')['Run the gates'] ?? [];

        self::assertSame([30, "Note the job's start"], [$job['timeout-minutes'] ?? null, $job['steps'][0]['name'] ?? null]);
        self::assertSame(['MAIN' => '${{ needs.ref.outputs.main }}', 'STARTED' => '${{ steps.job-start.outputs.at }}'], $this->step('Time the gates')['env'] ?? null);
        self::assertSame(['gates', '${{ fromJSON(steps.gates-time.outputs.minutes) }}'], [$gates['id'] ?? null, $gates['timeout-minutes'] ?? null]);
    }

    #[TestWith(['true', 0, 'minutes=25'])]
    #[TestWith(['true', 930, 'minutes=10'])]
    #[TestWith(['true', 1500, 'minutes=1'])]
    #[TestWith(['true', 1501, ''])]
    #[TestWith(['true', 1750, ''])]
    #[TestWith(['false', 1750, 'minutes=30'])]
    public function testMainsGatesEndWithTimeLeftToSave(string $main, int $elapsed, string $output): void
    {
        $process = new Process(['bash', '-e', '-c', 'date() { echo '.(1000 + $elapsed).'; }; '.($this->step('Time the gates')['run'] ?? '')], null, ['GITHUB_OUTPUT' => '/dev/stdout', 'MAIN' => $main, 'STARTED' => '1000']);
        $exitCode = $process->run();

        self::assertSame([$output, '' === $output ? 1 : 0], [trim($process->getOutput()), $exitCode]);
    }

    public function testTheGatesContainerGetsTheRestoredDirectoryAsItsCache(): void
    {
        $run = $this->step('Run the gates')['run'] ?? '';

        self::assertStringContainsString('--volume "$gates_cache:/gates-cache" --env INTAKT_GATES_CACHE=/gates-cache', $run);
        self::assertStringContainsString('gates_cache="$RUNNER_TEMP/gates-cache"', $run);
    }

    public function testTheGatesContainerStopsBeforeTheSave(): void
    {
        $order = ['Run the gates', 'Stop the gates container', 'Save the gates cache'];
        $steps = $this->checkJob()['steps'];

        self::assertStringContainsString('docker run --rm --cidfile "$RUNNER_TEMP/gates.cid" ', $this->step('Run the gates')['run'] ?? '');
        self::assertSame(['gates-stop', "\${{ !cancelled() && steps.gates.outcome == 'failure' }}"], [array_column($steps, 'id', 'name')[$order[1]] ?? null, $this->step($order[1])['if'] ?? null]);
        self::assertSame($order, array_values(array_intersect(array_column($steps, 'name'), $order)));
    }

    // Because the analysers inside the container (uid 1000) write owner-only files, which the runner's user cannot archive (#4785).
    public function testTheGatesCacheIsMadeReadableAfterTheContainerStopsAndBeforeTheSave(): void
    {
        $order = ['Stop the gates container', 'Make the gates cache readable', 'Save the gates cache'];
        $readable = $this->step($order[1]);
        $run = $readable['run'] ?? '';

        self::assertSame($order, array_values(array_intersect(array_column($this->checkJob()['steps'], 'name'), $order)));
        self::assertSame($this->step($order[2])['if'] ?? null, $readable['if'] ?? null);
        self::assertStringContainsString('gates_cache="$RUNNER_TEMP/gates-cache"', $run);
        self::assertStringContainsString('docker run --rm --user 1000:1000 --volume "$gates_cache:/gates-cache" "$CI_IMAGE" find /gates-cache -user 1000 ! -type l -exec chmod a+rX {} +', $run);
    }

    // Because the runner's user owns the folder and every restored file: a recursive chmod by uid 1000 exits 1 on them (#4786).
    public function testTheReadableStepPinsTheFindCommandThatChangesOnlyUid1000sOwnEntries(): void
    {
        self::assertStringEndsWith('"$CI_IMAGE" find /gates-cache -user 1000 ! -type l -exec chmod a+rX {} +', trim($this->step('Make the gates cache readable')['run'] ?? ''));
    }

    // The test runs as one user, so the fake maps uid 1000 to it; the run with a runner-owned folder is in #4786's evidence.
    #[TestWith(['present'])]
    #[TestWith(['absent'])]
    public function testMakingTheGatesCacheReadableOpensOwnerOnlyFilesAndSkipsAMissingDirectory(string $directory): void
    {
        $temp = sys_get_temp_dir().'/gates-readable-'.bin2hex(random_bytes(4));
        $cache = $temp.'/gates-cache';
        new Filesystem()->mkdir($temp);
        new Filesystem()->dumpFile($temp.'/outside', 'x');
        chmod($temp.'/outside', 0o600);
        if ('present' === $directory) {
            new Filesystem()->dumpFile($cache.'/phpstan/result', 'y');
            chmod($cache.'/phpstan/result', 0o600);
            chmod($cache.'/phpstan', 0o700);
            symlink($temp.'/outside', $cache.'/link');
        }
        // Because the test has no docker: the fake rejects any other call and runs the container's command here, paths and uid mapped.
        $fake = <<<'BASH'
            docker() {
              if [ "$*" != "run --rm --user 1000:1000 --volume $RUNNER_TEMP/gates-cache:/gates-cache $CI_IMAGE ${*:8}" ]; then echo "unexpected: $*"; return 97; fi
              shift 7
              echo called
              local arg args=()
              for arg in "$@"; do case $arg in /gates-cache) arg=$RUNNER_TEMP/gates-cache ;; 1000) arg=$(id -u) ;; esac; args+=("$arg"); done
              "${args[@]}"
            }
            BASH;

        try {
            $process = new Process(['bash', '-e', '-c', $fake."\n".($this->step('Make the gates cache readable')['run'] ?? '')], null, ['RUNNER_TEMP' => $temp, 'CI_IMAGE' => 'img']);

            self::assertSame([0, 'present' === $directory ? 'called' : ''], [$process->run(), trim($process->getOutput().$process->getErrorOutput())]);
            self::assertSame(0o600, fileperms($temp.'/outside') & 0o777);
            if ('present' === $directory) {
                self::assertSame([0o755, 0o644], [fileperms($cache.'/phpstan') & 0o777, fileperms($cache.'/phpstan/result') & 0o777]);
            }
        } finally {
            new Filesystem()->remove($temp);
        }
    }

    #[TestWith(['removed', 0])]
    #[TestWith(['gone', 0])]
    #[TestWith(['unstarted', 0])]
    #[TestWith(['stuck', 1])]
    #[TestWith(['unreachable', 1])]
    public function testStoppingTheGatesContainerFailsUnlessItIsGone(string $state, int $exitCode): void
    {
        $fakes = 'cat() { [ "$S" != unstarted ] && echo c1; }; docker() { [ "$1:$S" = rm:removed ] || [ "$1:$S" = container:stuck ] || ! echo "${S/gone/No such container}" >&2; }; ';

        self::assertSame($exitCode, new Process(['bash', '-e', '-c', $fakes.($this->step('Stop the gates container')['run'] ?? '')], null, ['S' => $state])->run());
    }

    public function testNoSecretIsReadInTheGatesCacheSteps(): void
    {
        foreach (['Name the gates cache', 'Restore the gates cache', 'Save the gates cache'] as $name) {
            self::assertStringNotContainsString('secrets.', json_encode($this->step($name), JSON_THROW_ON_ERROR));
        }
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
