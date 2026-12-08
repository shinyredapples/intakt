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

    public function testTheCheckJobRestoresTheGatesCacheFromMainsLatestEntryWithTheSameConfigurationHashFirst(): void
    {
        $restore = $this->step('Restore the gates cache');

        self::assertStringStartsWith('actions/cache/restore@', $restore['uses'] ?? '');
        self::assertSame('${{ runner.temp }}/gates-cache', $restore['with']['path'] ?? null);
        self::assertSame('${{ steps.gates-cache-name.outputs.name }}', $restore['with']['key'] ?? null);
        // Because a pull request's own ref names no saved entry: only main's runs save.
        self::assertSame('gates-${{ runner.os }}-main-${{ hashFiles(\'composer.lock\', \'config/gates/**\') }}-', $this->restoreKeys()[0] ?? null);
    }

    // Because a pull request that changes config/gates/ has a hash no main entry carries, and starting every analyser cold ran into the job's limit.
    public function testAChangedGatesConfigurationFallsBackToMainsLatestEntryOfAnyHash(): void
    {
        self::assertSame(['gates-${{ runner.os }}-main-'], array_slice($this->restoreKeys(), 1));
    }

    // Because the job may only restore what a push to main saved, never another branch's entry.
    public function testEveryRestorePrefixNamesMain(): void
    {
        foreach ($this->restoreKeys() as $prefix) {
            self::assertStringStartsWith('gates-${{ runner.os }}-main-', $prefix);
        }
    }

    public function testTheGatesCacheKeyHashesTheLockAndEverythingUnderTheGatesConfiguration(): void
    {
        $name = $this->step('Name the gates cache');

        self::assertSame('${{ hashFiles(\'composer.lock\', \'config/gates/**\') }}', $name['env']['CONFIG_HASH'] ?? null);
        self::assertStringContainsString('$GITHUB_REF_NAME-$CONFIG_HASH-$GITHUB_SHA', $name['run'] ?? '');
    }

    // Because PHP CS Fixer's own cache signature ignores the code of Intakt's fixers: the first restore prefix must never match an entry built by other fixers, and the fallback relies on the cs gate's cache file named after them.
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

    public function testOnlyAPushToMainSavesTheGatesCache(): void
    {
        $save = $this->step('Save the gates cache');

        self::assertSame("github.event_name == 'push' && github.ref == 'refs/heads/main'", $save['if'] ?? null);
        self::assertStringStartsWith('actions/cache/save@', $save['uses'] ?? '');
        self::assertSame('${{ steps.gates-cache-name.outputs.name }}', $save['with']['key'] ?? null);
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
     * @return list<string>
     */
    private function restoreKeys(): array
    {
        $keys = $this->step('Restore the gates cache')['with']['restore-keys'] ?? '';

        return array_values(array_filter(array_map(trim(...), explode("\n", $keys)), static fn (string $key): bool => '' !== $key));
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
