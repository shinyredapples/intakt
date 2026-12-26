<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\PhpGate;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Gates\CodingStandardsGate;
use Intakt\Gates\GatesCache;
use Intakt\Gates\RectorPathBatches;
use Intakt\Plugin\Gate\Contract\CachedGate;
use Intakt\Plugin\Gate\Contract\CheckSteps;
use Intakt\Plugin\Gate\Contract\DependencyStep;
use Intakt\Plugin\Gate\Contract\GatesCacheStep;
use Intakt\Plugin\Gate\Contract\LockFiles;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PhpGate::class)]
#[UsesClass(DependencyStep::class)]
#[UsesClass(GatesCacheStep::class)]
#[UsesClass(CachedGate::class)]
#[UsesClass(CodingStandardsGate::class)]
#[UsesClass(GatesCache::class)]
#[UsesClass(RectorPathBatches::class)]
#[UsesClass(CheckSteps::class)]
#[UsesClass(Paths::class)]
#[UsesClass(LockFiles::class)]
#[UsesClass(EgressHosts::class)]
final class PhpGateTest extends TestCase
{
    public function testWithoutAConfiguredCommandTheDependenciesAreInstalledAndTheFastCheckRunsWithoutTheTests(): void
    {
        self::assertSame(['composer install --no-interaction --no-progress', 'bin/check --fast --skip=tests'], [...new PhpGate()->checkSteps(null)]);
    }

    public function testAnEmptyConfiguredCommandCountsAsNone(): void
    {
        self::assertSame(['composer install --no-interaction --no-progress', 'bin/check --fast --skip=tests'], [...new PhpGate()->checkSteps(' ')]);
    }

    public function testAConfiguredCommandIsTheOnlyStep(): void
    {
        self::assertSame(['make check'], [...new PhpGate()->checkSteps('make check')]);
    }

    public function testThePhpGateRunsExactlyTheGivenTestPathsOneStepEach(): void
    {
        $steps = [...new PhpGate()->testSteps(new Paths('tests/FooTest.php', "tests/it's/BarTest.php"))];

        self::assertCount(2, $steps);
        self::assertStringContainsString("vendor/bin/phpunit --fail-on-risky --log-junit \"\${TMPDIR:-/work}/intakt-regression-junit.xml\" 'tests/FooTest.php';", $steps[0]);
        self::assertStringContainsString("vendor/bin/phpunit --fail-on-risky --log-junit \"\${TMPDIR:-/work}/intakt-regression-junit.xml\" 'tests/it'\\''s/BarTest.php';", $steps[1]);
    }

    public function testATestFileIsAPhpTestUnderTests(): void
    {
        $gate = new PhpGate();

        self::assertTrue($gate->isTestFile('tests/Core/FooTest.php'));
        self::assertTrue($gate->isTestFile('tests/Test.php'));
        self::assertFalse($gate->isTestFile('src/Core/FooTest.php'));
        self::assertFalse($gate->isTestFile('tests/Core/Support.php'));
        self::assertFalse($gate->isTestFile("tests/Foo\nTest.php"));
        self::assertFalse($gate->isTestFile('tests/FooTest.php.txt'));
    }

    public function testTheDependenciesComeFromPackagistAndGitHubArchives(): void
    {
        self::assertSame(['repo.packagist.org', 'packagist.org', 'api.github.com', 'codeload.github.com'], [...new PhpGate()->registryHosts()]);
    }

    public function testTheComposerLockInputsAreTheManifestTheLockFileAndThePhpVersionOfTheJobImage(): void
    {
        $step = $this->composerStep(null);

        self::assertSame(['composer.json', 'composer.lock'], [...$step->lockFiles]);
        self::assertSame("php -r 'echo PHP_VERSION;'", $step->platformProbe);
    }

    public function testTheCleanInstallTakesOnlyTheLockedPackagesWithScriptsPluginsAndTheAutoloaderOff(): void
    {
        self::assertStringContainsString(
            ' && { intakt_composer=0; composer install --no-interaction --no-progress --no-scripts --no-plugins --no-autoloader || intakt_composer=$?; ',
            $this->composerStep(null)->install,
        );
    }

    public function testTheAutoloadAndRuntimeFilesAreGeneratedApartFromTheInstallFromTheChecksOwnTree(): void
    {
        self::assertSame('composer install --no-interaction --no-progress', $this->composerStep(null)->generate);
    }

    public function testTheInstallACopiedSnapshotReplacesIsTheFirstOfTheGatesOwnCheckSteps(): void
    {
        self::assertSame([...new PhpGate()->checkSteps(null)][0], $this->composerStep(null)->checkInstall);
    }

    public function testAnEmptyConfiguredCommandStillNamesTheComposerLockInputs(): void
    {
        self::assertSame(['composer.json', 'composer.lock'], [...$this->composerStep(' ')->lockFiles]);
    }

    public function testAProjectWithItsOwnCheckCommandReportsNoLockInputsSoItInstallsEveryTime(): void
    {
        self::assertNull(new PhpGate()->dependencyStep('make check'));
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith([' '])]
    public function testAProjectWithoutItsOwnCheckCommandNamesItsGatesCacheTheWayCiDoes(?string $configuredCommand): void
    {
        $step = $this->cacheStep($configuredCommand);

        self::assertSame(['INTAKT_GATES_CACHE', 'composer.lock', 'config/gates'], [$step->variable, $step->lockFile, $step->gatesFolder]);
    }

    public function testTheStepThatFillsTheCacheRunsTheGatesThatKeepResultsOverEveryFileInPlaceOfTheFastCheck(): void
    {
        $step = $this->cacheStep(null);

        self::assertSame('bin/check --only=cs,phpstan,rector', $step->fillStep);
        self::assertSame(['cs', 'phpstan', 'rector'], array_map(static fn (CachedGate $gate): string => $gate->name, $step->gates));
        self::assertContains($step->gateStep, [...new PhpGate()->checkSteps(null)]);
    }

    // The names come from the gates' own configuration, so a cache file that is renamed there fails here and not on an install.
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function resultsTheGatesKeep(): iterable
    {
        $gates = __DIR__.'/../../../config/gates';

        yield 'cs' => ['cs', (string) new CodingStandardsGate()->cacheFile($gates.'/src/PhpCsFixer', GatesCache::directory())];
        yield 'phpstan' => ['phpstan', GatesCache::folderNamedAfterCode('phpstan', $gates.'/src/PhpStan').'/resultCache.php'];
        yield 'rector' => ['rector', RectorPathBatches::cacheDirectory().'/0123abcd/0a/1b/0a1b2c.php'];
        yield 'a later batch of rector' => ['rector', GatesCache::directory().'/rector-2/0123abcd/0a/1b/0a1b2c.php'];
    }

    #[DataProvider('resultsTheGatesKeep')]
    public function testTheResultsOfEachGateAreKnownByTheirPathInTheCache(string $gate, string $path): void
    {
        self::assertSame([$gate], $this->gatesWithAResultAt(substr($path, strlen(GatesCache::directory()) + 1)));
    }

    #[TestWith(['tests/durations.json'])]
    #[TestWith(['rector-paths/0123abcd.json'])]
    #[TestWith(['phpstan-0123abcd/resultCache-analysisTimes.dat'])]
    #[TestWith(['phpstan-0123abcd/cache/PHPStan/6a/0b/6a0b1c.php'])]
    #[TestWith(['tests/php-cs-fixer-0123abcd.cache'])]
    public function testAFileThatHoldsNoResultOfAnAnalyserIsNotTakenForOne(string $path): void
    {
        self::assertSame([], $this->gatesWithAResultAt($path));
    }

    public function testAProjectWithItsOwnCheckCommandNamesNoGatesCache(): void
    {
        self::assertNull(new PhpGate()->gatesCacheStep('make check'));
    }

    private function cacheStep(?string $configuredCommand): GatesCacheStep
    {
        $step = new PhpGate()->gatesCacheStep($configuredCommand);
        self::assertNotNull($step);

        return $step;
    }

    /**
     * @return list<string>
     */
    private function gatesWithAResultAt(string $path): array
    {
        $gates = array_filter($this->cacheStep(null)->gates, static fn (CachedGate $gate): bool => 1 === preg_match($gate->resultPattern, $path));

        return array_values(array_map(static fn (CachedGate $gate): string => $gate->name, $gates));
    }

    private function composerStep(?string $configuredCommand): DependencyStep
    {
        $step = new PhpGate()->dependencyStep($configuredCommand);
        self::assertNotNull($step);

        return $step;
    }
}
