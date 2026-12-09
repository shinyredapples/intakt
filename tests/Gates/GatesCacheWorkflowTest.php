<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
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

        self::assertStringEndsWith("&& ((github.event_name == 'push' && github.ref == 'refs/heads/main') || needs.ref.outputs.main == 'true') }}", $save['if'] ?? '');
        self::assertStringStartsWith('actions/cache/save@', $save['uses'] ?? '');
        self::assertSame('${{ steps.gates-cache-name.outputs.name }}', $save['with']['key'] ?? null);
    }

    // Because each analyser's cache folder is named after its own code, config and lock (#4656), what a failed run finished stays valid.
    public function testARunOnMainSavesTheGatesCacheAlsoWhenTheGatesFailedOrTimedOutButNotWhenCancelled(): void
    {
        self::assertSame(
            "\${{ !cancelled() && (steps.gates.outcome == 'success' || steps.gates.outcome == 'failure') && ((github.event_name == 'push' && github.ref == 'refs/heads/main') || needs.ref.outputs.main == 'true') }}",
            $this->step('Save the gates cache')['if'] ?? null,
        );
    }

    // Because a step timeout ends the step as failed with time left in the job's 20 minutes, the save step after it still runs.
    public function testTheGatesStepStopsAfter15MinutesOnMainsNightlyAndManualRunsAnd20Otherwise(): void
    {
        $gates = $this->step('Run the gates');

        self::assertSame('gates', $gates['id'] ?? null);
        self::assertSame("\${{ needs.ref.outputs.main == 'true' && 15 || 20 }}", $gates['timeout-minutes'] ?? null);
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
        foreach (['Name the gates cache', 'Restore the gates cache', 'Save the gates cache'] as $name) {
            self::assertStringNotContainsString('secrets.', json_encode($this->step($name), JSON_THROW_ON_ERROR));
        }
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
