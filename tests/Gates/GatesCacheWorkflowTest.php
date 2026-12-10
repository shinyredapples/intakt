<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Yaml\Yaml;

// A pull request's analyser caches must never reach main's scope: PHPStan's result cache is PHP that a later run includes.
#[CoversNothing]
final class GatesCacheWorkflowTest extends SandboxTestCase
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
        self::assertSame('${{ hashFiles(\'composer.lock\', \'config/gates/**\') }}', $this->step('Name the gates cache')['env']['CONFIG_HASH'] ?? null);
    }

    // Because a cache entry cannot be overwritten, a second run on the same commit must save under a new key that main's restore prefix still finds.
    public function testTwoRunsOnTheSameMainCommitSaveUnderDistinctKeysThatMainsRestorePrefixFinds(): void
    {
        $first = $this->outputOf('Name the gates cache', ['GITHUB_RUN_ID' => '1', 'GITHUB_RUN_ATTEMPT' => '1']);
        $retry = $this->outputOf('Name the gates cache', ['GITHUB_RUN_ID' => '1', 'GITHUB_RUN_ATTEMPT' => '2']);
        $next = $this->outputOf('Name the gates cache', ['GITHUB_RUN_ID' => '2', 'GITHUB_RUN_ATTEMPT' => '1']);

        self::assertCount(3, array_unique([$first, $retry, $next]));
        foreach ([$first, $retry, $next] as $output) {
            self::assertStringStartsWith('name=gates-Linux-main-fixture-'.str_repeat('a', 40).'-', $output);
        }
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

    public function testTheGatesCacheIsSavedUnderTheNameTheRunGaveIt(): void
    {
        $save = $this->step('Save the gates cache');

        self::assertStringStartsWith('actions/cache/save@', $save['uses'] ?? '');
        self::assertSame('${{ steps.gates-cache-name.outputs.name }}', $save['with']['key'] ?? null);
    }

    // Because each analyser's cache folder is named after its own code, config and lock (#4656), what a failed run finished stays valid.
    public function testOnlyARunOnMainSavesTheGatesCacheAlsoWhenTheGatesFailedOrTimedOutButNotWhenCancelled(): void
    {
        self::assertSame(
            "\${{ !cancelled() && (steps.gates.outcome == 'success' || steps.gates.outcome == 'failure') && ((github.event_name == 'push' && github.ref == 'refs/heads/main') || needs.ref.outputs.main == 'true') }}",
            $this->step('Save the gates cache')['if'] ?? null,
        );
    }

    public function testTheGatesStepTakesItsTimeLimitFromTheTimingStep(): void
    {
        $gates = $this->step('Run the gates');

        self::assertSame('gates', $gates['id'] ?? null);
        self::assertSame('${{ fromJSON(steps.gates-time.outputs.minutes) }}', $gates['timeout-minutes'] ?? null);
        self::assertSame('${{ needs.ref.outputs.main }}', $this->step('Time the gates')['env']['MAIN'] ?? null);
    }

    // Because setup counts against the job's limit, the job's start must be noted before any other step.
    public function testTheCheckJobNotesItsStartBeforeItsFirstOtherStep(): void
    {
        /** @var array{jobs: array{check: array{steps: list<array{name?: string}>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        self::assertSame("Note the job's start", $workflow['jobs']['check']['steps'][0]['name'] ?? null);
        self::assertSame('${{ steps.job-start.outputs.at }}', $this->step('Time the gates')['env']['STARTED'] ?? null);
        self::assertMatchesRegularExpression('/^at=\d+$/', $this->outputOf("Note the job's start", []));
    }

    public function testTheGatesOnMainsNightlyAndManualRunsGetAtMost15Minutes(): void
    {
        self::assertSame('minutes=15', $this->gatesTimeFor('true', time()));
    }

    // Because the gates must end 16 minutes into the job, leaving 4 of the job's 20 for the save, slow setup shortens them.
    public function testTheGatesOnMainsNightlyAndManualRunsEnd16MinutesAfterTheJobStarted(): void
    {
        self::assertSame('minutes=10', $this->gatesTimeFor('true', time() - 330));
    }

    public function testTheGatesOnMainsNightlyAndManualRunsGetAtLeastAMinute(): void
    {
        self::assertSame('minutes=1', $this->gatesTimeFor('true', time() - 1200));
    }

    public function testEveryOtherRunKeepsTheJobsTwentyMinutesForTheGates(): void
    {
        self::assertSame('minutes=20', $this->gatesTimeFor('false', time() - 330));
    }

    public function testTheCheckJobKeepsItsTwentyMinuteLimit(): void
    {
        /** @var array{jobs: array{check: array{timeout-minutes?: int}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        self::assertSame(20, $workflow['jobs']['check']['timeout-minutes'] ?? null);
    }

    public function testTheGatesContainerGetsTheRestoredDirectoryAsItsCache(): void
    {
        $run = $this->step('Run the gates')['run'] ?? '';

        self::assertStringContainsString('--volume "$gates_cache:/gates-cache" --env INTAKT_GATES_CACHE=/gates-cache', $run);
        self::assertStringContainsString('gates_cache="$RUNNER_TEMP/gates-cache"', $run);
    }

    public function testNoSecretIsReadInTheGatesCacheSteps(): void
    {
        foreach (["Note the job's start", 'Name the gates cache', 'Restore the gates cache', 'Time the gates', 'Save the gates cache'] as $name) {
            self::assertStringNotContainsString('secrets.', json_encode($this->step($name), JSON_THROW_ON_ERROR));
        }
    }

    private function gatesTimeFor(string $main, int $started): string
    {
        return $this->outputOf('Time the gates', ['MAIN' => $main, 'STARTED' => (string) $started]);
    }

    /**
     * @param array<string, string> $environment
     */
    private function outputOf(string $step, array $environment): string
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('step.sh', $this->step($step)['run'] ?? '');
        $result = $sandbox->runScript('bash step.sh', [
            'RUNNER_OS' => 'Linux', 'GITHUB_REF_NAME' => 'main', 'CONFIG_HASH' => 'fixture', 'GITHUB_SHA' => str_repeat('a', 40),
            'GITHUB_OUTPUT' => $sandbox->root.'/output', ...$environment,
        ]);
        self::assertTrue($result->succeeded(), $result->errors);

        return trim((string) file_get_contents($sandbox->root.'/output'));
    }

    /**
     * @return array{id?: string, uses?: string, if?: string, run?: string, timeout-minutes?: string, with?: array<string, string>, env?: array<string, string>}
     */
    private function step(string $name): array
    {
        /** @var array{jobs: array{check: array{steps: list<array{name?: string, id?: string, uses?: string, if?: string, run?: string, timeout-minutes?: string, with?: array<string, string>, env?: array<string, string>}>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);
        $step = array_find($workflow['jobs']['check']['steps'], static fn (array $step): bool => $name === ($step['name'] ?? null));
        self::assertIsArray($step, 'The check job of ci.yml has no step named '.$name.'.');

        return $step;
    }
}
