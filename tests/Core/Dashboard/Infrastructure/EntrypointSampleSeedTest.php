<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// Runs the image's entrypoint with stand-ins for php and frankenphp, because what is proven here is the order of the start-up steps, not the steps themselves.
#[CoversNothing]
final class EntrypointSampleSeedTest extends TestCase
{
    // Generous because the parallel test workers can hold the stubbed steps back for more than ten seconds; the wait still ends at the first consumer.
    private const int SECONDS_TO_WAIT = 60;

    private const string SECRET = 'entrypoint-sample-seed-test-secret-value';

    // The POSIX number rather than SIGTERM, because that constant exists only with pcntl and the CI image has none.
    private const int TERMINATE = 15;

    // Docker's default stop timeout: a container that still runs after it is killed, so the entrypoint's cleanup is cut off.
    private const int STOP_TIMEOUT_SECONDS = 10;

    // A marked operation is held open until the stop ends it; the fallback outlasts every wait for readiness, so the stop always finds it still running, and still ends a stand-in a failed test leaves behind.
    private const int SECONDS_TO_HOLD = self::SECONDS_TO_WAIT * 2;

    // Past the nine seconds the marked operations were once held for, because the parallel test workers can hold the consumers back that long and readiness then found both ended.
    private const int SECONDS_UNTIL_LATE_READINESS = 10;

    private string $directory;

    private Process $entrypoint;

    public function testTheDemoBuildsTheContainerAgainBeforeAndAfterTheSeed(): void
    {
        self::assertSame([
            'bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration',
            'bin/console cache:warmup --no-interaction',
            'bin/console intakt:sample:seed /data/sample <directory>/intakt.yaml',
            'bin/console cache:warmup --no-interaction',
            'bin/console intakt:ai:check-startup-clis --no-interaction',
            'bin/console intakt:ai:tiers',
            'bin/console intakt:messenger:recover-async-deliveries --no-interaction',
        ], $this->runTheDefaultDemo()['consoleCalls']);
    }

    public function testARestartOnTheSameDataVolumeDoesNotPrintTheProviderNotesAgain(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);
        $this->waitForTheServer();
        $this->entrypoint->stop(15);
        new Filesystem()->remove($this->callsFile());

        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);
        $this->waitForTheServer();

        self::assertNotContains('bin/console intakt:ai:tiers', $this->consoleCallsBeforeTheConsumers());
    }

    public function testAFailedCliCheckStopsTheDemoBeforeItIsMarkedReady(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'INTAKT_COMPOSE_SERVICE' => 'intakt', 'CLI_CHECK_STATUS' => '1']);

        $this->entrypoint->wait();

        self::assertSame(1, $this->entrypoint->getExitCode());
        self::assertStringContainsString('names a CLI that cannot run where its callers run (this container or the review image), or one whose check failed, so nothing is started', $this->entrypoint->getErrorOutput());
        self::assertFileDoesNotExist($this->directory.'/var/sample-ready');
        self::assertStringNotContainsString('intakt:demo:create', $this->calls());
        self::assertStringNotContainsString('messenger:consume', $this->calls());
    }

    public function testFailedProviderNotesDoNotStopTheStart(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'TIERS_STATUS' => '1']);

        $this->waitForTheServer();

        self::assertStringContainsString('could not print the provider notes', $this->entrypoint->getErrorOutput());
    }

    public function testFailedProviderNotesArePrintedAgainAtTheNextStart(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'TIERS_STATUS' => '1']);
        $this->waitForTheServer();
        $this->entrypoint->stop(15);
        new Filesystem()->remove($this->callsFile());

        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);
        $this->waitForTheServer();

        self::assertContains('bin/console intakt:ai:tiers', $this->consoleCallsBeforeTheConsumers());
    }

    public function testEveryOldContainerIsRemovedBeforeItsWarmup(): void
    {
        self::assertFalse($this->runTheDefaultDemo()['cacheDirectoryExists'], 'the image container or the one the seed left survived');
    }

    public function testTheDemoMakesOneOwnerTokenAndKeepsItOnTheDataVolume(): void
    {
        $demo = $this->runTheDefaultDemo();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $demo['keptToken']);
        self::assertSame($demo['keptToken'].' mcp_tool_write', $demo['seen']);
    }

    public function testATokenTheOwnerSetWinsAndIsNotWrittenToTheVolume(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'MCP_OWNER_TOKEN' => 'chosen-by-the-owner', 'MCP_OWNER_ACCESS' => 'mcp_tool_read']);
        $this->waitForTheServer();

        self::assertSame('chosen-by-the-owner mcp_tool_read', trim($this->seen()));
        self::assertFileDoesNotExist($this->directory.'/mcp-owner-token');
    }

    public function testAHuggingFaceTokenReachesTheSeedAsTheRoutersOpenAiCompatibleAccount(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HF_TOKEN' => 'hf-test-value']);
        $this->waitForTheServer();

        self::assertSame('https://router.huggingface.co hf-test-value', trim(new Filesystem()->readFile($this->callsFile().'.compatible')));
    }

    public function testTheRouterUrlComesFromTheSampleProjectDataFile(): void
    {
        $this->givenTheDataFileRouterLine('router_url:   https://router.example.test  ');
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HF_TOKEN' => 'hf-test-value']);
        $this->waitForTheServer();

        self::assertSame('https://router.example.test hf-test-value', trim(new Filesystem()->readFile($this->callsFile().'.compatible')));
    }

    public function testADataFileWithoutARouterUrlStopsAHuggingFaceStartBeforeTheSeed(): void
    {
        $this->givenTheDataFileRouterLine('  router_url: https://router.example.test');
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HF_TOKEN' => 'hf-test-value']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('names no router_url', $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('intakt:sample:seed', $this->calls());
    }

    public function testAQuotedRouterUrlStopsAHuggingFaceStartBeforeTheSeed(): void
    {
        $this->givenTheDataFileRouterLine("router_url: 'https://router.example.test'");
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HF_TOKEN' => 'hf-test-value']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('names no router_url', $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('intakt:sample:seed', $this->calls());
    }

    public function testAMissingDataFileStopsAHuggingFaceStartBeforeTheSeed(): void
    {
        new Filesystem()->remove($this->dataFile());
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HF_TOKEN' => 'hf-test-value']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('names no router_url', $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('intakt:sample:seed', $this->calls());
    }

    public function testAnOpenAiCompatibleEndpointTheOwnerSetWinsOverTheHuggingFaceToken(): void
    {
        $this->startEntrypoint([
            'INTAKT_SAMPLE_REPOSITORY' => '/data/sample',
            'INTAKT_CONFIG' => $this->directory.'/intakt.yaml',
            'HF_TOKEN' => 'hf-test-value',
            'OPENAI_COMPATIBLE_BASE_URL' => 'https://llm.example.test',
            'OPENAI_COMPATIBLE_API_KEY' => 'own-test-value',
        ]);
        $this->waitForTheServer();

        self::assertSame('https://llm.example.test own-test-value', trim(new Filesystem()->readFile($this->callsFile().'.compatible')));
    }

    public function testWithoutAHuggingFaceTokenNoOpenAiCompatibleAccountIsSet(): void
    {
        self::assertSame('', $this->runTheDefaultDemo()['compatible']);
    }

    public function testTwoFirstStartsAtOnceShareOneOwnerToken(): void
    {
        $first = $this->startHeldAtTheToken('1');
        $second = $this->startHeldAtTheToken('2');
        $this->awaitFile($this->directory.'/ready-1');
        $this->awaitFile($this->directory.'/ready-2');

        new Filesystem()->touch($this->directory.'/go-2');
        $second->wait();
        new Filesystem()->touch($this->directory.'/go-1');
        $first->wait();

        $kept = trim(new Filesystem()->readFile($this->directory.'/mcp-owner-token'));
        self::assertSame($kept.' mcp_tool_write', trim(new Filesystem()->readFile($this->callsFile().'-1.seen')), $first->getErrorOutput());
        self::assertSame($kept.' mcp_tool_write', trim(new Filesystem()->readFile($this->callsFile().'-2.seen')), $second->getErrorOutput());
        self::assertSame(0600, fileperms($this->directory.'/mcp-owner-token') & 0777);
    }

    public function testAnOwnerTokenThatCannotBeStoredStopsTheStartBeforeTheSeed(): void
    {
        new Filesystem()->mkdir($this->directory.'/mcp-owner-token');
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('could not make or read the MCP owner token', $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('intakt:sample:seed', $this->calls());
    }

    public function testAMissingDataFolderStopsTheStartBeforeTheSeed(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/missing/intakt.yaml', 'MCP_OWNER_KEPT_FILE' => $this->directory.'/missing/mcp-owner-token']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('could not make or read the MCP owner token', $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('intakt:sample:seed', $this->calls());
    }

    public function testWithoutASampleRepositoryNothingIsSeeded(): void
    {
        $this->startEntrypoint([]);

        $this->waitForTheServer();

        self::assertNotContains('bin/console intakt:sample:seed', $this->consoleCallsBeforeTheConsumers());
    }

    public function testWithoutASampleRepositoryTheAddressProbeNeverRuns(): void
    {
        $this->startEntrypoint(['PATH' => $this->countingSleep().':'.$this->stubPrograms().':'.getenv('PATH')]);
        $this->waitForTheServer();

        $this->waitForMorePolls();

        self::assertStringContainsString('the poll sleeps', $this->calls());
        self::assertStringNotContainsString('intakt:server:health', $this->calls());
    }

    public function testAStartAfterTheProjectFileWasRemovedBuildsTheContainerAgain(): void
    {
        new Filesystem()->dumpFile($this->directory.'/var/cache/test/container-with-the-removed-projects', 'old');
        $this->startEntrypoint([]);

        $this->waitForTheServer();

        self::assertSame([
            'bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration',
            'bin/console cache:warmup --no-interaction',
            'bin/console intakt:ai:check-startup-clis --no-interaction',
            'bin/console intakt:messenger:recover-async-deliveries --no-interaction',
        ], $this->consoleCallsBeforeTheConsumers());
        self::assertDirectoryDoesNotExist($this->directory.'/var/cache/test', 'the container compiled with the removed project file survived');
    }

    public function testAContainerCompiledWhileTheSweepRemovesTheCacheNeitherStopsTheStartNorIsRemoved(): void
    {
        new Filesystem()->dumpFile($this->directory.'/var/cache/test/old-container', 'old');
        $this->startEntrypoint(['PATH' => $this->interleavingRemoval().':'.$this->stubPrograms().':'.getenv('PATH'), 'LIVE_CACHE' => $this->directory.'/var/cache/test']);

        $this->waitForTheServer();

        self::assertFileExists($this->directory.'/var/cache/test/pools/written-during-the-sweep', 'the boot during the sweep lost what it compiled');
        self::assertFileDoesNotExist($this->directory.'/var/cache/test/old-container', 'the old container survived the sweep');
        self::assertSame([], glob($this->directory.'/var/cache/test.*'), 'the folder moved aside was left behind');
        self::assertContains('bin/console cache:warmup --no-interaction', $this->consoleCallsBeforeTheConsumers());
    }

    public function testAMoveThatFallsBackToCopyAndDeleteWhileABootWritesStillLetsTheStartFinish(): void
    {
        new Filesystem()->dumpFile($this->directory.'/var/cache/test/old-container', 'old');
        $this->startEntrypoint(['PATH' => $this->crossLayerMove().':'.$this->stubPrograms().':'.getenv('PATH'), 'LIVE_CACHE' => $this->directory.'/var/cache/test']);

        $this->waitForTheServer();

        self::assertFileDoesNotExist($this->directory.'/var/cache/test/old-container', 'the old container survived the sweep');
        self::assertFileExists($this->directory.'/var/cache/test/pools/written-during-the-sweep', 'the boot during the failed move lost what it compiled');
        self::assertSame([], glob($this->directory.'/var/cache/test.*'), 'the copy of the folder was left behind');
        self::assertContains('bin/console cache:warmup --no-interaction', $this->consoleCallsBeforeTheConsumers());
    }

    public function testALinkToAFolderIsRemovedWithoutTouchingTheFolder(): void
    {
        new Filesystem()->dumpFile($this->directory.'/elsewhere/kept', 'kept');
        new Filesystem()->mkdir($this->directory.'/var/cache');
        symlink($this->directory.'/elsewhere', $this->directory.'/var/cache/test');
        $this->startEntrypoint([]);

        $this->waitForTheServer();

        self::assertFalse(is_link($this->directory.'/var/cache/test'));
        self::assertFileExists($this->directory.'/elsewhere/kept');
    }

    public function testALinkWhoseTargetIsGoneIsRemovedSoTheStartGoesOn(): void
    {
        new Filesystem()->mkdir($this->directory.'/var/cache');
        symlink($this->directory.'/gone', $this->directory.'/var/cache/test');
        $this->startEntrypoint([]);

        $this->waitForTheServer();

        self::assertFalse(is_link($this->directory.'/var/cache/test'));
        self::assertContains('bin/console cache:warmup --no-interaction', $this->consoleCallsBeforeTheConsumers());
    }

    public function testTheStartIsMarkedAsBuildingTheContainerUntilItsWarmupIsDone(): void
    {
        $this->startEntrypoint(['WARMUP_STATUS' => '1']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertFileExists($this->directory.'/var/booting', 'the health check could boot the console during the rebuild');
    }

    public function testTheMarkOfTheRebuildIsGoneOnceTheStartHasBuiltTheContainer(): void
    {
        $this->startEntrypoint([]);

        $this->waitForTheServer();

        self::assertFileDoesNotExist($this->directory.'/var/booting');
    }

    public function testTheMarkOfTheRebuildIsGoneOnceTheDemoHasBuiltTheContainerAfterTheSeed(): void
    {
        $this->runTheDefaultDemo();

        self::assertFileDoesNotExist($this->directory.'/var/booting');
    }

    public function testAStartRemovesTheContainerCompiledIntoTheBuildDirectory(): void
    {
        new Filesystem()->dumpFile($this->directory.'/build/test/old-container', 'old');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'APP_BUILD_DIR' => $this->directory.'/build']);

        $this->waitForTheServer();

        self::assertDirectoryDoesNotExist($this->directory.'/build/test', 'the container in APP_BUILD_DIR survived');
    }

    public function testAStartRemovesTheCacheARelativeCacheDirectoryNames(): void
    {
        new Filesystem()->dumpFile($this->directory.'/moved-cache/test/old-container', 'old');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'APP_CACHE_DIR' => 'moved-cache']);

        $this->waitForTheServer();

        self::assertDirectoryDoesNotExist($this->directory.'/moved-cache/test', 'the container in the relative APP_CACHE_DIR survived');
        self::assertDirectoryExists($this->directory.'/moved-cache', 'more than the environment folder was removed');
    }

    public function testAStartRemovesTheContainerInTheBuildDirectoryADotenvFileNames(): void
    {
        $this->givenTheDotenvFileOfTheEnvironment('APP_BUILD_DIR='.$this->directory.'/dotenv-build');
        new Filesystem()->dumpFile($this->directory.'/dotenv-build/test/old-container', 'old');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);

        $this->waitForTheServer();

        self::assertDirectoryDoesNotExist($this->directory.'/dotenv-build/test', 'the container in the APP_BUILD_DIR of .env.test.local survived');
    }

    public function testAStartRemovesTheCacheADotenvFileNames(): void
    {
        $this->givenTheDotenvFileOfTheEnvironment('APP_CACHE_DIR=dotenv-cache');
        new Filesystem()->dumpFile($this->directory.'/dotenv-cache/test/old-container', 'old');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);

        $this->waitForTheServer();

        self::assertDirectoryDoesNotExist($this->directory.'/dotenv-cache/test', 'the container in the APP_CACHE_DIR of .env.test.local survived');
    }

    public function testABuildDirectoryInTheEnvironmentWinsOverTheOneADotenvFileNames(): void
    {
        $this->givenTheDotenvFileOfTheEnvironment('APP_BUILD_DIR='.$this->directory.'/dotenv-build');
        new Filesystem()->dumpFile($this->directory.'/dotenv-build/test/not-the-kernels', 'kept');
        new Filesystem()->dumpFile($this->directory.'/build/test/old-container', 'old');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'APP_BUILD_DIR' => $this->directory.'/build']);

        $this->waitForTheServer();

        self::assertDirectoryDoesNotExist($this->directory.'/build/test', 'the container in the environment\'s APP_BUILD_DIR survived');
        self::assertFileExists($this->directory.'/dotenv-build/test/not-the-kernels', 'a folder the kernel does not compile into was removed');
    }

    public function testAStartRemovesTheContainerInTheBuildDirectoryOfTheDotenvPathTheRuntimeOptionsName(): void
    {
        new Filesystem()->dumpFile($this->directory.'/config/moved.env', 'APP_BUILD_DIR='.$this->directory."/moved-build\n");
        new Filesystem()->dumpFile($this->directory.'/moved-build/test/old-container', 'old');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'APP_RUNTIME_OPTIONS' => '{"dotenv_path":"config/moved.env"}']);

        $this->waitForTheServer();

        self::assertDirectoryDoesNotExist($this->directory.'/moved-build/test', 'the container in the APP_BUILD_DIR of the runtime\'s dotenv_path survived');
    }

    public function testAStartRemovesTheContainerOfTheEnvironmentADotenvFileNames(): void
    {
        new Filesystem()->dumpFile($this->directory.'/.env.local', "APP_ENV=staging\nAPP_BUILD_DIR=".$this->directory."/build\n");
        new Filesystem()->dumpFile($this->directory.'/build/staging/old-container', 'old');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'APP_ENV' => false]);

        $this->waitForTheServer();

        self::assertDirectoryDoesNotExist($this->directory.'/build/staging', 'the container of the APP_ENV in .env.local survived');
    }

    public function testAStartRemovesTheContainerOfTheEnvironmentTheConsolePassesToTheKernel(): void
    {
        new Filesystem()->dumpFile($this->directory.'/build/test/old-container', 'old');
        new Filesystem()->dumpFile($this->directory.'/build/staging/keep', 'kept');
        $this->startEntrypoint([
            'INTAKT_CONFIG' => $this->directory.'/intakt.yaml',
            'OTHER_ENV' => 'staging',
            'APP_RUNTIME_OPTIONS' => '{"env_var_name":"OTHER_ENV"}',
            'APP_BUILD_DIR' => $this->directory.'/build',
        ]);

        $this->waitForTheServer();

        self::assertDirectoryDoesNotExist($this->directory.'/build/test', 'the container of the APP_ENV bin/console passes to the kernel survived');
        self::assertFileExists($this->directory.'/build/staging/keep', 'the folder of an environment the kernel does not run in was removed');
    }

    public function testACacheDirectoryOfTwoLinesStopsTheStartBeforeAnythingIsRemoved(): void
    {
        $cache = $this->directory."/cache\n".$this->directory.'/unrelated';
        $markers = [$cache.'/test/old', $this->directory.'/build/test/old', $this->directory.'/unrelated/test/keep'];
        array_map(static fn (string $marker) => new Filesystem()->dumpFile($marker, 'kept'), $markers);
        $this->startEntrypoint(['APP_CACHE_DIR' => $cache, 'APP_BUILD_DIR' => $this->directory.'/build']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('APP_CACHE_DIR', $this->entrypoint->getErrorOutput());
        self::assertSame([true, true, true], array_map(is_file(...), $markers), 'a folder was removed although the start was refused');
        self::assertStringNotContainsString('cache:warmup', $this->calls());
        self::assertStringNotContainsString('frankenphp run', $this->calls());
    }

    public function testABuildDirectoryWithACarriageReturnStopsTheStartBeforeAnythingIsRemoved(): void
    {
        $build = $this->directory."/build\r";
        $markers = [$this->directory.'/var/cache/test/old', $build.'/test/old'];
        array_map(static fn (string $marker) => new Filesystem()->dumpFile($marker, 'kept'), $markers);
        $this->startEntrypoint(['APP_BUILD_DIR' => $build]);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('APP_BUILD_DIR', $this->entrypoint->getErrorOutput());
        self::assertSame([true, true], array_map(is_file(...), $markers), 'a folder was removed although the start was refused');
        self::assertStringNotContainsString('cache:warmup', $this->calls());
    }

    public function testACacheDirectoryWithANulByteFromEnvLocalPhpStopsTheStartBeforeAnythingIsRemoved(): void
    {
        new Filesystem()->dumpFile($this->directory.'/.env.local.php', '<?php return '.var_export(['APP_CACHE_DIR' => $this->directory."/cache\0/shifted"], true).";\n");
        $markers = [$this->directory.'/cache/shifted/test/keep', $this->directory.'/var/cache/test/old', $this->directory.'/build/test/old'];
        array_map(static fn (string $marker) => new Filesystem()->dumpFile($marker, 'kept'), $markers);
        $this->startEntrypoint(['APP_BUILD_DIR' => $this->directory.'/build']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('APP_CACHE_DIR holds a control character', $this->entrypoint->getErrorOutput());
        self::assertSame([true, true, true], array_map(is_file(...), $markers), 'a folder was removed although the start was refused');
        self::assertStringNotContainsString('cache:warmup', $this->calls());
        self::assertStringNotContainsString('frankenphp run', $this->calls());
    }

    public function testABuildDirectoryWithATabStopsTheStartBeforeAnythingIsRemoved(): void
    {
        $build = $this->directory."/build\t";
        $markers = [$this->directory.'/var/cache/test/old', $build.'/test/old'];
        array_map(static fn (string $marker) => new Filesystem()->dumpFile($marker, 'kept'), $markers);
        $this->startEntrypoint(['APP_BUILD_DIR' => $build]);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('APP_BUILD_DIR holds a control character', $this->entrypoint->getErrorOutput());
        self::assertSame([true, true], array_map(is_file(...), $markers), 'a folder was removed although the start was refused');
        self::assertStringNotContainsString('cache:warmup', $this->calls());
    }

    public function testAnEnvironmentOfTwoLinesStopsTheStartBeforeAnythingIsRemoved(): void
    {
        new Filesystem()->dumpFile($this->directory.'/var/cache/test/old', 'kept');
        $this->startEntrypoint(['APP_ENV' => "test\nstaging"]);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('APP_ENV', $this->entrypoint->getErrorOutput());
        self::assertFileExists($this->directory.'/var/cache/test/old');
        self::assertStringNotContainsString('cache:warmup', $this->calls());
    }

    public function testAContainerEngineWithALineBreakStopsTheStartBeforeAnythingIsRemoved(): void
    {
        new Filesystem()->dumpFile($this->directory.'/var/cache/test/old', 'kept');
        $this->startEntrypoint(['INTAKT_CONTAINER_ENGINE' => "docker\nshifted"]);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('INTAKT_CONTAINER_ENGINE holds a control character', $this->entrypoint->getErrorOutput());
        self::assertFileExists($this->directory.'/var/cache/test/old');
        self::assertStringNotContainsString('intakt:job:sweep', $this->calls());
    }

    public function testADockerEngineADotenvFileNamesSweepsAfterTheWarmupAndBeforeTheConsumers(): void
    {
        $this->givenTheDotenvFileOfTheEnvironment('INTAKT_CONTAINER_ENGINE=docker');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);

        $this->waitForTheServer();

        self::assertSame([
            'bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration',
            'bin/console cache:warmup --no-interaction',
            'bin/console intakt:ai:check-startup-clis --no-interaction',
            'bin/console intakt:job:sweep --no-interaction',
            'bin/console intakt:messenger:recover-async-deliveries --no-interaction',
        ], $this->consoleCallsBeforeTheConsumers());
    }

    public function testAnEmptyEngineInTheEnvironmentWinsOverTheDockerEngineADotenvFileNames(): void
    {
        $this->givenTheDotenvFileOfTheEnvironment('INTAKT_CONTAINER_ENGINE=docker');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'INTAKT_CONTAINER_ENGINE' => '']);

        $this->waitForTheServer();

        self::assertNotContains('bin/console intakt:job:sweep --no-interaction', $this->consoleCallsBeforeTheConsumers());
    }

    #[DataProvider('readsThatAreNotTheFourValues')]
    public function testAReadThatDoesNotPrintExactlyTheFourValuesStopsTheStartBeforeAnythingIsRemoved(string $printed): void
    {
        $markers = [$this->directory.'/var/cache/test/old', $this->directory.'/shifted/test/keep'];
        array_map(static fn (string $marker) => new Filesystem()->dumpFile($marker, 'kept'), $markers);
        $reading = $this->directory.'/reading';
        new Filesystem()->dumpFile($reading.'/php', "#!/bin/bash\n[[ \$1 == -r ]] && { printf '%s' \"\$PRINTED\"; exit 0; }\nexec ".escapeshellarg($this->stubPrograms().'/php')." \"\$@\"\n");
        new Filesystem()->chmod($reading.'/php', 0755);
        $this->startEntrypoint(['PATH' => $reading.':'.$this->stubPrograms().':'.getenv('PATH'), 'PRINTED' => $printed]);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertSame([true, true], array_map(is_file(...), $markers), 'a folder was removed although the start was refused');
        self::assertStringNotContainsString('cache:warmup', $this->calls());
        self::assertStringNotContainsString('frankenphp run', $this->calls());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readsThatAreNotTheFourValues(): iterable
    {
        yield 'a fifth line' => ["APP_ENV=test\nAPP_CACHE_DIR=cache\nshifted\nAPP_BUILD_DIR=\nINTAKT_CONTAINER_ENGINE=\n"];
        yield 'two lines' => ["APP_ENV=test\nAPP_CACHE_DIR=shifted\n"];
        yield 'the folders without the engine' => ["APP_ENV=test\nAPP_CACHE_DIR=shifted\nAPP_BUILD_DIR=\n"];
        yield 'four lines without their names' => ["test\n\nshifted\ndocker\n"];
        yield 'the values in another order' => ["APP_ENV=test\nAPP_BUILD_DIR=shifted\nAPP_CACHE_DIR=\nINTAKT_CONTAINER_ENGINE=\n"];
        yield 'the engine before the folders' => ["INTAKT_CONTAINER_ENGINE=docker\nAPP_ENV=test\nAPP_CACHE_DIR=shifted\nAPP_BUILD_DIR=\n"];
    }

    public function testADotenvFileThatCannotBeReadStopsTheStartBeforeTheServer(): void
    {
        $this->givenTheDotenvFileOfTheEnvironment('APP_BUILD_DIR="never closed');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringNotContainsString('cache:warmup', $this->calls());
        self::assertStringNotContainsString('frankenphp run', $this->calls());
    }

    public function testAStartWithAProjectFileBuildsTheContainerAgainBeforeTheWorkers(): void
    {
        new Filesystem()->dumpFile($this->directory.'/var/cache/test/image-container', 'old');
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);

        $this->waitForTheServer();

        self::assertSame([
            'bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration',
            'bin/console cache:warmup --no-interaction',
            'bin/console intakt:ai:check-startup-clis --no-interaction',
            'bin/console intakt:messenger:recover-async-deliveries --no-interaction',
        ], $this->consoleCallsBeforeTheConsumers());
        self::assertDirectoryDoesNotExist($this->directory.'/var/cache/test', 'the container the image compiled without the project file survived');
    }

    public function testAProjectFileAtItsDefaultPlaceBuildsTheContainerAgainToo(): void
    {
        new Filesystem()->dumpFile($this->directory.'/config/intakt.yaml', 'projects: {}');
        $this->startEntrypoint([]);

        $this->waitForTheServer();

        self::assertContains('bin/console cache:warmup --no-interaction', $this->consoleCallsBeforeTheConsumers());
    }

    public function testAProjectFileTheContainerCannotBeBuiltFromStopsTheStartBeforeTheServer(): void
    {
        $this->startEntrypoint(['INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'WARMUP_STATUS' => '1']);

        $this->entrypoint->wait();

        self::assertSame(1, $this->entrypoint->getExitCode());
        self::assertStringNotContainsString('frankenphp run', $this->calls());
        self::assertStringNotContainsString('messenger:consume', $this->calls());
    }

    public function testTheComposeDemoCreatesTheDemoProjectAfterTheSeed(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'INTAKT_COMPOSE_SERVICE' => 'intakt']);

        $this->waitForTheServer();

        self::assertSame([
            'bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration',
            'bin/console cache:warmup --no-interaction',
            'bin/console intakt:sample:seed /data/sample '.$this->directory.'/intakt.yaml',
            'bin/console cache:warmup --no-interaction',
            'bin/console intakt:ai:check-startup-clis --no-interaction',
            'bin/console intakt:demo:create',
            'bin/console intakt:ai:tiers',
            'bin/console intakt:messenger:recover-async-deliveries --no-interaction',
        ], $this->consoleCallsBeforeTheConsumers());
    }

    public function testASampleStartedOutsideComposeCreatesNoDemoProject(): void
    {
        self::assertNotContains('bin/console intakt:demo:create', $this->runTheDefaultDemo()['consoleCalls']);
    }

    public function testAComposeServiceWithoutASampleRepositoryCreatesNoDemoProject(): void
    {
        $this->startEntrypoint(['INTAKT_COMPOSE_SERVICE' => 'intakt']);

        $this->waitForTheServer();

        self::assertNotContains('bin/console intakt:demo:create', $this->consoleCallsBeforeTheConsumers());
    }

    public function testAFailedDemoProjectStopsTheEntrypointBeforeTheServerStarts(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'INTAKT_COMPOSE_SERVICE' => 'intakt', 'CREATE_STATUS' => '1']);

        $this->entrypoint->wait();

        self::assertSame(1, $this->entrypoint->getExitCode());
        self::assertStringNotContainsString('frankenphp run', $this->calls());
    }

    #[DataProvider('adminListenersOffLoopback')]
    public function testAnAdminListenerOffLoopbackStopsTheStartBeforeTheServer(string $listener): void
    {
        $this->startEntrypoint(['CADDY_ADMIN' => $listener]);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('CADDY_ADMIN must be a port on localhost, 127.0.0.1 or [::1]', $this->entrypoint->getErrorOutput());
        self::assertSame('', $this->calls());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminListenersOffLoopback(): iterable
    {
        yield 'a bare port, which binds every interface' => [':2999'];
        yield 'every interface' => ['0.0.0.0:2999'];
        yield 'another host' => ['192.0.2.1:2999'];
        yield 'a name that only starts like localhost' => ['localhost.example:2999'];
        yield 'localhost without a port' => ['localhost'];
        yield 'a second listener after the port' => ['localhost:2999 :3000'];
    }

    public function testARefusedAdminListenerStaysOutOfTheLogBecauseItMayHoldACredential(): void
    {
        $this->startEntrypoint(['CADDY_ADMIN' => 'http://user:example-canary@localhost:2999']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('CADDY_ADMIN must be a port on localhost, 127.0.0.1 or [::1] (for example localhost:2019)', $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('example-canary', $this->entrypoint->getErrorOutput().$this->entrypoint->getOutput());
    }

    #[DataProvider('adminListenersOnLoopback')]
    public function testAnAdminListenerOnLoopbackStartsTheServer(string $listener): void
    {
        $this->startEntrypoint(['CADDY_ADMIN' => $listener]);

        $this->waitForTheServer();

        self::assertStringContainsString('frankenphp run', $this->calls());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminListenersOnLoopback(): iterable
    {
        yield 'localhost' => ['localhost:2999'];
        yield 'the IPv4 loopback address' => ['127.0.0.1:2999'];
        yield 'the IPv6 loopback address' => ['[::1]:2999'];
        yield 'an empty setting, which is the default listener' => [''];
    }

    public function testAFailedSeedStopsTheEntrypointBeforeTheServerStarts(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'SEED_STATUS' => '1']);

        $this->entrypoint->wait();

        self::assertSame(1, $this->entrypoint->getExitCode());
        self::assertStringNotContainsString('frankenphp run', $this->calls());
    }

    public function testTheDashboardAddressIsPrintedOnlyOnceTheServerHealthCommandPasses(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_FAILURES' => '2']);

        $this->waitForTheAddress();

        self::assertSame(3, substr_count($this->calls(), "\nphp bin/console intakt:server:health"), $this->calls());
        self::assertStringContainsString('health url http://localhost:2019', $this->calls());
    }

    public function testASlowBoardIsNeverRequestedByTheAddressProbe(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'CURL_SECONDS' => (string) self::SECONDS_TO_HOLD, 'HEALTH_FAILURES' => '1']);

        $this->waitForTheAddress();
        $this->waitForMorePolls();

        self::assertStringNotContainsString("\ncurl ", $this->calls());
    }

    public function testTheStartMessageNamesThePublishedAddress(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'SERVER_PORT' => '7781', 'DASHBOARD_PORT' => '8080']);

        $this->waitForTheAddress('http://localhost:8080');

        self::assertStringEndsWith('http://localhost:8080', trim($this->entrypoint->getOutput()));
    }

    public function testAProbeThatNeverPassesGivesUpAfterItsAttemptsAndPrintsNoAddress(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_FAILURES' => '1000', 'INTAKT_PROBE_ATTEMPTS' => '3', 'INTAKT_PROBE_MAX_GAP' => '1']);
        $this->waitForErrorOutputOf('did not report healthy after 3 checks');

        $this->waitForMorePolls();

        self::assertSame(3, substr_count($this->calls(), "\nphp bin/console intakt:server:health"), $this->calls());
        self::assertStringNotContainsString('http://localhost:7781', $this->entrypoint->getOutput());
    }

    public function testTheGapBetweenProbeAttemptsGrowsUntilItsCap(): void
    {
        $this->startTracedEntrypoint(['HEALTH_FAILURES' => '1000', 'INTAKT_PROBE_ATTEMPTS' => '5', 'INTAKT_PROBE_MAX_GAP' => '4']);
        $this->waitForErrorOutputOf('did not report healthy after 5 checks');

        // The gap doubles from 1 to the cap of 4: a constant gap would stay at 1, an uncapped one would reach 8.
        self::assertSame([1, 2, 4, 4], $this->passesFromEachCollectionToTheNextAttempt(), $this->calls());
    }

    public function testAnAttemptThatEndsLateAfterItsFailureStillWaitsOnlyTheCappedGap(): void
    {
        $this->startTracedEntrypoint(['HEALTH_FAILURES' => '1000', 'HEALTH_LATE_EXIT' => '4', 'INTAKT_PROBE_ATTEMPTS' => '5', 'INTAKT_PROBE_MAX_GAP' => '4']);
        $this->waitForErrorOutputOf('did not report healthy after 5 checks');

        // Keyed by attempt number, since an early attempt can exit before it writes a failure line. Asserted first because the old count from the failure line passes its bound of 6 only when the forced late end happened, so the second assertion is known to see it.
        self::assertGreaterThan(6, $this->pollsFromEachFailureLineToTheNextAttempt()[4] ?? 0, $this->calls());
        self::assertSame([1, 2, 4, 4], $this->passesFromEachCollectionToTheNextAttempt(), $this->calls());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidProbeCounts(): iterable
    {
        yield 'attempts not a number' => ['INTAKT_PROBE_ATTEMPTS', 'eight'];
        yield 'no attempts' => ['INTAKT_PROBE_ATTEMPTS', '0'];
        yield 'no gap' => ['INTAKT_PROBE_MAX_GAP', '00'];
    }

    #[DataProvider('invalidProbeCounts')]
    public function testAnInvalidProbeCountFallsBackAndKeepsTheLoopAlive(string $name, string $given): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_FAILURES' => '1', $name => $given]);

        $this->waitForTheAddress();

        self::assertNull($this->entrypoint->getExitCode(), $this->entrypoint->getErrorOutput());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function probeSecondsOverrides(): iterable
    {
        yield 'zero sets no limit' => ['0', '10'];
        yield 'a leading zero is decimal' => ['08', '08'];
        yield 'not a number' => ['soon', '10'];
    }

    #[DataProvider('probeSecondsOverrides')]
    public function testTheProbeTimeLimitIsPositiveAndReadAsDecimal(string $given, string $used): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_FAILURES' => '1', 'INTAKT_PROBE_SECONDS' => $given]);

        $this->waitForTheAddress();

        self::assertStringContainsString(sprintf("\ntimeout --kill-after=%s %s php bin/console intakt:server:health", $used, $used), $this->calls());
    }

    public function testAnAttemptCountWithALeadingZeroIsReadAsDecimal(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_FAILURES' => '1000', 'INTAKT_PROBE_ATTEMPTS' => '08', 'INTAKT_PROBE_MAX_GAP' => '01']);

        $this->waitForErrorOutputOf('did not report healthy after 8 checks');
    }

    public function testAProbeThatIgnoresTermIsKilledAndTheProbeGivesUp(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_SECONDS' => (string) self::SECONDS_TO_HOLD, 'INTAKT_PROBE_SECONDS' => '1', 'INTAKT_PROBE_ATTEMPTS' => '1', 'HEALTH_IGNORE_TERM' => '1']);

        $this->waitForErrorOutputOf('did not report healthy after 1 checks');

        self::assertStringNotContainsString('http://localhost:7781', $this->entrypoint->getOutput());
    }

    public function testAnEndedConsumerStartsAgainWhileTheProbeIsStillRunning(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_SECONDS' => (string) self::SECONDS_TO_HOLD, 'INTAKT_PROBE_SECONDS' => (string) self::SECONDS_TO_HOLD]);
        $this->waitForTheServer();
        $this->waitForTheCall("\nhealth url");
        $victim = $this->aConsumerPid();

        posix_kill($victim, 9);
        $this->waitForErrorOutputOf('starting it again');

        self::assertStringNotContainsString('the slow health ended', $this->calls());
    }

    public function testTheDemoStartPrintsTheDashboardAddressAndNotTheReviewCommand(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);
        $this->waitForTheAddress();

        $this->waitForMorePolls();

        self::assertStringContainsString('http://localhost:7781', $this->entrypoint->getOutput());
        self::assertStringNotContainsString('intakt:sample:show', $this->calls());
    }

    public function testTheDashboardAddressIsTheLastThingTheStartPrints(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_FAILURES' => '1']);
        $this->waitForTheAddress();

        $this->waitForMorePolls();

        $output = trim($this->entrypoint->getOutput());
        self::assertStringContainsString('the server started', $output);
        self::assertStringEndsWith('http://localhost:7781', $output);
    }

    public function testTheDashboardAddressIsPrintedOnceNotOnEveryPoll(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);
        $this->waitForTheAddress();
        $asked = substr_count($this->calls(), "\nphp bin/console intakt:server:health");

        $this->waitForMorePolls();

        self::assertSame(1, substr_count($this->entrypoint->getOutput(), 'http://localhost:7781'));
        self::assertSame($asked, substr_count($this->calls(), "\nphp bin/console intakt:server:health"));
    }

    public function testAStopDuringASlowHealthCheckEndsInsideDockersStopTimeout(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'HEALTH_SECONDS' => (string) self::SECONDS_TO_HOLD, 'CONSUMERS_IGNORE_SIGTERM' => '1']);
        $this->waitForTheCall("\nhealth url");
        $this->waitForTheConsumersToIgnoreTheStop();

        $seconds = $this->secondsToStop();

        self::assertSame(0, $this->entrypoint->getExitCode(), $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('the slow health ended', $this->calls(), 'the stop waited for the health check');
        self::assertLessThan(self::STOP_TIMEOUT_SECONDS, $seconds);
    }

    public function testAStopOnAMachineWhereEveryPauseOverrunsStillEndsInsideDockersStopTimeout(): void
    {
        $this->startEntrypoint(['PATH' => $this->overrunningSleep().':'.$this->stubPrograms().':'.getenv('PATH'), 'CONSUMERS_IGNORE_SIGTERM' => '1']);
        $this->waitForTheServer();
        $this->waitForTheCall('the poll sleeps');
        $this->waitForTheConsumersToIgnoreTheStop();

        $seconds = $this->secondsToStop();

        self::assertSame(0, $this->entrypoint->getExitCode(), $this->entrypoint->getErrorOutput());
        self::assertLessThan(self::STOP_TIMEOUT_SECONDS, $seconds);
    }

    public function testTheMarkedPollAndTheSlowHealthCheckAreStillOpenWhenTheConsumersAreReadyLate(): void
    {
        $environment = ['CALLS' => $this->callsFile(), 'CURL_SECONDS' => (string) self::SECONDS_TO_HOLD];
        $poll = new Process([$this->overrunningSleep().'/sleep', '1'], $this->directory, $environment);
        $curl = new Process([$this->stubPrograms().'/curl'], $this->directory, $environment);
        $poll->start();
        $curl->start();

        usleep(self::SECONDS_UNTIL_LATE_READINESS * 1_000_000);

        self::assertTrue($poll->isRunning(), 'the marked poll ended before the stop');
        self::assertTrue($curl->isRunning(), 'the slow curl ended before the stop');
        $poll->signal(self::TERMINATE);
        $curl->signal(self::TERMINATE);
        $poll->wait();
        $curl->wait();
        self::assertStringNotContainsString('the slow curl ended', $this->calls());
    }

    public function testWithoutASampleRepositoryTheStartNeverAsksForTheDashboardAddress(): void
    {
        $this->startEntrypoint([]);
        $this->waitForTheServer();

        $this->waitForMorePolls();

        self::assertStringNotContainsString('curl ', $this->calls());
        self::assertStringNotContainsString('http://localhost:7781', $this->entrypoint->getOutput());
    }

    public function testTheSampleIsMarkedReadyOnlyAfterTheSeed(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'SEED_STATUS' => '1']);
        $this->entrypoint->wait();
        self::assertFileDoesNotExist($this->directory.'/var/sample-ready');

        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);
        $this->waitForTheServer();

        self::assertFileExists($this->directory.'/var/sample-ready');
    }

    public function testARestartClearsTheReadyMarkBeforeTheSeedRunsAgain(): void
    {
        new Filesystem()->dumpFile($this->directory.'/var/sample-ready', '');
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'SEED_STATUS' => '1']);

        $this->entrypoint->wait();

        self::assertFileDoesNotExist($this->directory.'/var/sample-ready');
    }

    public function testEmptySecretsAreMadeOnTheFirstStartAndKeptOnTheDataVolume(): void
    {
        $this->startEntrypoint(['APP_SECRET' => '', 'MERCURE_JWT_SECRET' => '', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'SECRETS_SEEN' => $this->directory.'/secrets']);
        $this->waitForTheServer();

        $app = trim(new Filesystem()->readFile($this->directory.'/app-secret'));
        $mercure = trim(new Filesystem()->readFile($this->directory.'/mercure-jwt-secret'));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $app);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $mercure);
        self::assertNotSame($app, $mercure);
        self::assertSame($app.' '.$mercure, trim(new Filesystem()->readFile($this->directory.'/secrets')));
        self::assertSame(0600, fileperms($this->directory.'/app-secret') & 0777);
        self::assertStringNotContainsString($app, $this->entrypoint->getOutput().$this->entrypoint->getErrorOutput());
    }

    public function testARestartOnTheSameDataVolumeReusesTheMadeSecrets(): void
    {
        $environment = ['APP_SECRET' => '', 'MERCURE_JWT_SECRET' => '', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'SECRETS_SEEN' => $this->directory.'/secrets'];
        $this->startEntrypoint($environment);
        $this->waitForTheServer();
        $this->entrypoint->stop(15);
        $first = trim(new Filesystem()->readFile($this->directory.'/secrets'));
        new Filesystem()->remove($this->callsFile());

        $this->startEntrypoint($environment);
        $this->waitForTheServer();

        self::assertSame($first, trim(new Filesystem()->readFile($this->directory.'/secrets')));
    }

    public function testASecretTheOwnerSetWinsAndIsNotWrittenToTheVolume(): void
    {
        $this->startEntrypoint(['APP_SECRET' => 'chosen-by-the-owner', 'MERCURE_JWT_SECRET' => '', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml', 'SECRETS_SEEN' => $this->directory.'/secrets']);
        $this->waitForTheServer();

        self::assertStringStartsWith('chosen-by-the-owner ', trim(new Filesystem()->readFile($this->directory.'/secrets')));
        self::assertFileDoesNotExist($this->directory.'/app-secret');
        self::assertFileExists($this->directory.'/mercure-jwt-secret');
    }

    public function testAnEmptySecretWithoutADataFolderIsNamed(): void
    {
        $this->startEntrypoint(['APP_SECRET' => '']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('set APP_SECRET, or set INTAKT_CONFIG', $this->entrypoint->getErrorOutput());
    }

    public function testAnEmptySecretThatCannotBeStoredStopsTheStart(): void
    {
        $this->startEntrypoint(['APP_SECRET' => '', 'INTAKT_CONFIG' => $this->directory.'/missing/intakt.yaml']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('could not make or read APP_SECRET', $this->entrypoint->getErrorOutput());
    }

    public function testTwoFirstStartsAtOnceShareOneMadeSecret(): void
    {
        $first = $this->startHeldAtTheToken('1', ['APP_SECRET' => '']);
        $second = $this->startHeldAtTheToken('2', ['APP_SECRET' => '']);
        $this->awaitFile($this->directory.'/ready-1');
        $this->awaitFile($this->directory.'/ready-2');

        new Filesystem()->touch($this->directory.'/go-2');
        $second->wait();
        new Filesystem()->touch($this->directory.'/go-1');
        $first->wait();

        $kept = trim(new Filesystem()->readFile($this->directory.'/app-secret'));
        self::assertSame($kept.' '.self::SECRET, trim(new Filesystem()->readFile($this->directory.'/secrets-1')), $first->getErrorOutput());
        self::assertSame($kept.' '.self::SECRET, trim(new Filesystem()->readFile($this->directory.'/secrets-2')), $second->getErrorOutput());
    }

    public function testASampleRepositoryWithoutAProjectFileIsRefusedByName(): void
    {
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample']);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString('INTAKT_CONFIG', $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('intakt:sample:seed', $this->calls());
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-entrypoint-seed-'.bin2hex(random_bytes(6));
        new Filesystem()->copy(dirname(__DIR__, 4).'/config/sample-project.yaml', $this->dataFile());
        // Linked and written here because the start asks Symfony Runtime for the kernel's environment and folders with the real PHP, which reads both from its working directory.
        new Filesystem()->symlink(dirname(__DIR__, 4).'/vendor', $this->directory.'/vendor');
        new Filesystem()->dumpFile($this->directory.'/.env', '');
    }

    protected function tearDown(): void
    {
        if (isset($this->entrypoint)) {
            $this->entrypoint->stop(15);
        }

        new Filesystem()->remove($this->directory);
    }

    /**
     * @param array<string, false|string> $environment
     */
    private function startEntrypoint(array $environment): void
    {
        $this->entrypoint = $this->entrypointWith($environment);
        $this->entrypoint->start();
    }

    // A DEBUG trap in the entrypoint's own shell notes the pass on which the poll collects an attempt (it clears probe_pid after the wait) and the pass on which it starts the next one, because a gap read from the entrypoint's passes moves neither on a slow machine nor with an attempt that ends late; the clearing before the first pass is skipped.
    /**
     * @param array<string, string> $environment
     */
    private function startTracedEntrypoint(array $environment): void
    {
        $traced = <<<'BASH_WRAP'
        set -T
        trap 'if (( BASHPID == $$ && ${pass:-0} > 0 )); then case $BASH_COMMAND in "probe_pid=") echo "the probe was collected on pass $pass" >> "$CALLS";; "probe_pid=\$!") echo "the probe started on pass $pass" >> "$CALLS";; esac; fi' DEBUG
        source "$ENTRYPOINT"
        BASH_WRAP;
        $this->entrypoint = $this->entrypointWith([
            'PATH' => $this->countingSleep().':'.$this->stubPrograms().':'.getenv('PATH'),
            'ENTRYPOINT' => $this->entrypointFile(),
            'INTAKT_SAMPLE_REPOSITORY' => '/data/sample',
            'INTAKT_CONFIG' => $this->directory.'/intakt.yaml',
            ...$environment,
        ], ['bash', '-c', $traced]);
        $this->entrypoint->start();
    }

    // A stand-in od holds each start after the token check until the test lets it go, so the test forces both starts past the check before either writes.
    /**
     * @param array<string, string> $environment
     */
    private function startHeldAtTheToken(string $start, array $environment = []): Process
    {
        $held = $this->directory.'/held';
        new Filesystem()->dumpFile($held.'/od', "#!/bin/bash\ntouch \"\$HELD/ready-\$START\"\nfor _ in {1..600}; do [[ -e \$HELD/go-\$START ]] && break; sleep 0.1; done\nprintf '%064d' \"\$START\"\n");
        new Filesystem()->chmod($held.'/od', 0755);

        $process = $this->entrypointWith([
            'PATH' => $held.':'.$this->stubPrograms().':'.getenv('PATH'),
            'HELD' => $this->directory,
            'START' => $start,
            'CALLS' => $this->callsFile().'-'.$start,
            'INTAKT_SAMPLE_REPOSITORY' => '/data/sample',
            'INTAKT_CONFIG' => $this->directory.'/intakt.yaml',
            'SEED_STATUS' => '1',
            'SECRETS_SEEN' => $this->directory.'/secrets-'.$start,
            ...$environment,
        ]);
        $process->start();

        return $process;
    }

    // A stand-in sleep that makes the stop's pauses of a tenth of a second take three times as long, as on a loaded machine (a test pass measured a stop of 10.7 s), so the test forces a stop whose pauses all overrun; it holds the poll's one-second pause open until the stop ends it as a job, so the pause is still running when the test sends the stop.
    private function overrunningSleep(): string
    {
        $folder = $this->directory.'/overrunning';
        $sleep = new ExecutableFinder()->find('sleep');
        self::assertNotNull($sleep);
        new Filesystem()->dumpFile($folder.'/sleep', "#!/bin/bash\ncase \$1 in 0.1) set -- 0.3;; 1) echo 'the poll sleeps' >> \"\$CALLS\"; set -- ".self::SECONDS_TO_HOLD.";; esac\nexec ".escapeshellarg($sleep)." \"\$@\"\n");
        new Filesystem()->chmod($folder.'/sleep', 0755);

        return $folder;
    }

    // A stand-in rm that takes a folder apart as rm -rf does (the entries first, then the folder), and lets a separate writer compile into the live cache folder LIVE_CACHE between the two, as a console that boots during the sweep does; the real rmdir then fails with "Directory not empty" when the folder emptied is the live one, so the test forces the order that stopped a start (#5285).
    private function interleavingRemoval(): string
    {
        $folder = $this->directory.'/interleaving';
        $finder = new ExecutableFinder();
        $rm = $finder->find('rm');
        $rmdir = $finder->find('rmdir');
        $find = $finder->find('find');
        self::assertNotNull($rm);
        self::assertNotNull($rmdir);
        self::assertNotNull($find);
        new Filesystem()->dumpFile($folder.'/rm', "#!/bin/bash\nif [[ \$1 == -rf && -d \$2 ]]; then\n    ".escapeshellarg($find)." \"\$2\" -mindepth 1 -delete\n    ( mkdir -p \"\$LIVE_CACHE/pools\" && touch \"\$LIVE_CACHE/pools/written-during-the-sweep\" ) &\n    wait \$!\n    exec ".escapeshellarg($rmdir)." \"\$2\"\nfi\nexec ".escapeshellarg($rm)." \"\$@\"\n");
        new Filesystem()->chmod($folder.'/rm', 0755);

        return $folder;
    }

    // A stand-in mv that fails as GNU mv does when a rename crosses the image's layers (EXDEV): it copies the folder, deletes the live one's entries, lets a separate writer compile into the live folder before the folder itself is removed, and then fails because the folder is not empty.
    private function crossLayerMove(): string
    {
        $folder = $this->directory.'/crosslayer';
        $finder = new ExecutableFinder();
        $mv = $finder->find('mv');
        $find = $finder->find('find');
        $rmdir = $finder->find('rmdir');
        self::assertNotNull($mv);
        self::assertNotNull($find);
        self::assertNotNull($rmdir);
        new Filesystem()->dumpFile($folder.'/mv', "#!/bin/bash\nif [[ \$1 == -T && -d \$2 ]]; then\n    cp -a \"\$2/.\" \"\$3/\"\n    ".escapeshellarg($find)." \"\$2\" -mindepth 1 -delete\n    ( mkdir -p \"\$LIVE_CACHE/pools\" && touch \"\$LIVE_CACHE/pools/written-during-the-sweep\" ) &\n    wait \$!\n    ".escapeshellarg($rmdir)." \"\$2\"\n    exit 1\nfi\nexec ".escapeshellarg($mv)." \"\$@\"\n");
        new Filesystem()->chmod($folder.'/mv', 0755);

        return $folder;
    }

    // A stand-in sleep that notes each of the poll's one-second pauses and then pauses as the real one does, so a test can count the poll's passes.
    private function countingSleep(): string
    {
        $folder = $this->directory.'/counting';
        $sleep = new ExecutableFinder()->find('sleep');
        self::assertNotNull($sleep);
        new Filesystem()->dumpFile($folder.'/sleep', "#!/bin/bash\n[[ \$* == 1 ]] && echo 'the poll sleeps' >> \"\$CALLS\"\nexec ".escapeshellarg($sleep)." \"\$@\"\n");
        new Filesystem()->chmod($folder.'/sleep', 0755);

        return $folder;
    }

    /**
     * @return list<int>
     */
    private function passesFromEachCollectionToTheNextAttempt(): array
    {
        $gaps = [];
        $collected = null;
        foreach (explode("\n", $this->calls()) as $line) {
            if (1 === preg_match('/^the probe was collected on pass (\d+)$/', $line, $match)) {
                $collected = (int) $match[1];
            } elseif (null !== $collected && 1 === preg_match('/^the probe started on pass (\d+)$/', $line, $match)) {
                $gaps[] = (int) $match[1] - $collected;
                $collected = null;
            }
        }

        return $gaps;
    }

    // The measurement the gap test made before it read the entrypoint's passes, keyed by the attempt whose failure line started the count: polls counted from the stand-in's failure line, so an attempt that ends after that line widens it.
    /**
     * @return array<int, int>
     */
    private function pollsFromEachFailureLineToTheNextAttempt(): array
    {
        $gaps = [];
        $polls = 0;
        $attempt = 0;
        $failed = null;
        foreach (explode("\n", $this->calls()) as $line) {
            if ('the poll sleeps' === $line) {
                ++$polls;
            } elseif ('the health check failed' === $line) {
                $failed = $attempt;
                $polls = 0;
            } elseif (str_starts_with($line, 'php bin/console intakt:server:health')) {
                ++$attempt;
                if (null !== $failed) {
                    $gaps[$failed] = $polls;
                    $failed = null;
                }
            }
        }

        return $gaps;
    }

    private function awaitFile(string $file): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && !file_exists($file)) {
            usleep(10_000);
        }

        self::assertFileExists($file);
    }

    /**
     * @param array<string, false|string> $environment
     * @param list<string>|null           $command
     */
    private function entrypointWith(array $environment, ?array $command = null): Process
    {
        // In the test's directory, so removing the cache never touches this checkout.
        $process = new Process($command ?? [$this->entrypointFile()], $this->directory, [
            'APP_ENV' => 'test',
            // Cleared, because the start removes the folders they name and a test worker's own cache would be among them.
            'APP_CACHE_DIR' => false,
            'APP_BUILD_DIR' => false,
            'PATH' => $this->stubPrograms().':'.getenv('PATH'),
            'CALLS' => $this->callsFile(),
            'APP_SECRET' => self::SECRET,
            'MERCURE_JWT_SECRET' => self::SECRET,
            'MERCURE_JWT_ISSUER' => 'http://localhost',
            'MCP_OWNER_TOKEN' => false,
            'MCP_OWNER_KEPT_FILE' => $this->directory.'/mcp-owner-token',
            'MCP_OWNER_ACCESS' => false,
            'MESSENGER_CONSUMERS' => '1',
            'WORKER_MEMORY_CEILING_MB' => '256',
            'DASHBOARD_PORT' => '7781',
            'CADDY_ADMIN' => false,
            'INTAKT_SAMPLE_REPOSITORY' => false,
            'INTAKT_CONFIG' => false,
            'INTAKT_COMPOSE_SERVICE' => false,
            'INTAKT_CONTAINER_ENGINE' => false,
            'HF_TOKEN' => false,
            'OPENAI_COMPATIBLE_BASE_URL' => false,
            'OPENAI_COMPATIBLE_API_KEY' => false,
            ...$environment,
        ]);
        $process->setTimeout(self::SECONDS_TO_WAIT * 2);

        return $process;
    }

    private function entrypointFile(): string
    {
        return dirname(__DIR__, 4).'/docker/entrypoint.sh';
    }

    /**
     * @return array{consoleCalls: list<string>, cacheDirectoryExists: bool, keptToken: string, seen: string, compatible: string}
     */
    private function runTheDefaultDemo(): array
    {
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->directory.'/var/cache/test/image-container', 'old');
        $this->startEntrypoint(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample', 'INTAKT_CONFIG' => $this->directory.'/intakt.yaml']);
        $this->waitForTheServer();

        return [
            'consoleCalls' => array_map(fn (string $call): string => str_replace($this->directory, '<directory>', $call), $this->consoleCallsBeforeTheConsumers()),
            'cacheDirectoryExists' => is_dir($this->directory.'/var/cache/test'),
            'keptToken' => trim($filesystem->readFile($this->directory.'/mcp-owner-token')),
            'seen' => trim($this->seen()),
            'compatible' => trim($filesystem->readFile($this->callsFile().'.compatible')),
        ];
    }

    // This file because Symfony's Dotenv reads it last for the test environment these starts run in, so nothing overrides its line.
    private function givenTheDotenvFileOfTheEnvironment(string $line): void
    {
        new Filesystem()->dumpFile($this->directory.'/.env.test.local', $line."\n");
    }

    // Stand-ins that note each call (the inline script that asks Symfony Runtime for the kernel's environment and folders goes to the real PHP unnoted, because its answer is what the start acts on); the console steps end at once (the seed with SEED_STATUS), the server and the consumers wait to be stopped, without the test's pipes; the health command fails its first HEALTH_FAILURES calls, holds each call for HEALTH_SECONDS and ignores TERM when HEALTH_IGNORE_TERM is set, so a sleep the entrypoint leaves behind cannot hold the test.
    private function stubPrograms(): string
    {
        $programs = $this->directory.'/stubs';
        $filesystem = new Filesystem();
        // A consumer started without --quiet prints Symfony's banner (the success line to standard output, the comments to standard error) only once the review block is out (bounded), so the test forces the order a slow consumer start takes; with CONSUMERS_IGNORE_SIGTERM a consumer ignores the stop like one whose worker does not exist yet (upstream/messenger-consume-ignores-early-sigterm), so the stop runs its whole grace period; with SHOW_SECONDS the review block takes that long and notes its end, so the test forces a stop that arrives while it runs; the health command notes the time of each call so a test reads the spacing of the attempts, answers late or never so a test forces a server that is not ready yet, waits for the server to have started on the call numbered HEALTH_LATE_EXIT, so that call always fails after its failure line, and keeps it alive until three more polls began so a test forces an attempt the poll collects late, and can ignore the stop signal so a test forces a probe that has to be killed.
        $filesystem->dumpFile($programs.'/php', "#!/bin/bash\n[[ \$1 == -r ]] && exec ".escapeshellarg(PHP_BINARY)." \"\$@\"\necho \"php \$*\" >> \"\$CALLS\"\ncase \"\$*\" in *messenger:consume*) [[ \" \$* \" == *' --quiet '* ]] || { for _ in {1..600}; do grep -q intakt:sample:show \"\$CALLS\" && break; sleep 0.1; done; sleep 0.3; echo ' [OK] Consuming messages from transport.'; echo ' // Quit the worker with CONTROL-C.' >&2; }; [[ -n \${CONSUMERS_IGNORE_SIGTERM:-} ]] && { trap '' TERM; echo 'a consumer ignores the stop' >> \"\$CALLS\"; }; exec sleep 60 </dev/null >/dev/null 2>&1;; *intakt:server:health*) if [[ -n \${HEALTH_IGNORE_TERM:-} ]]; then trap '' TERM; else trap 'exit 143' TERM; fi; echo \"health url \$FRANKENPHP_ADMIN_URL\" >> \"\$CALLS\"; [[ -n \${HEALTH_SECONDS:-} ]] && { sleep \"\$HEALTH_SECONDS\" </dev/null >/dev/null 2>&1 & wait \$!; echo 'the slow health ended' >> \"\$CALLS\"; }; [[ \${HEALTH_LATE_EXIT:-} == \$(grep -c '^php bin/console intakt:server:health' \"\$CALLS\") ]] && { for _ in {1..600}; do grep -q '^frankenphp run' \"\$CALLS\" && break; sleep 0.1; done; }; grep -q '^frankenphp run' \"\$CALLS\" || exit 1; (( \$(grep -c '^php bin/console intakt:server:health' \"\$CALLS\") > \${HEALTH_FAILURES:-0} )) || { echo 'the health check failed' >> \"\$CALLS\"; [[ \${HEALTH_LATE_EXIT:-} == \$(grep -c '^php bin/console intakt:server:health' \"\$CALLS\") ]] && { polls=\$(grep -c '^the poll sleeps\$' \"\$CALLS\"); for _ in {1..600}; do (( \$(grep -c '^the poll sleeps\$' \"\$CALLS\") >= polls + 3 )) && break; sleep 0.1; done; }; exit 1; }; exit 0;; *intakt:sample:seed*) [[ -e var/cache/test/image-container ]] && { echo 'the image container survived until the seed' >&2; exit 3; }; echo \"\$MCP_OWNER_TOKEN \$MCP_OWNER_ACCESS\" > \"\$CALLS.seen\"; echo \"\${OPENAI_COMPATIBLE_BASE_URL:-} \${OPENAI_COMPATIBLE_API_KEY:-}\" > \"\$CALLS.compatible\"; [[ -n \${SECRETS_SEEN:-} ]] && echo \"\$APP_SECRET \$MERCURE_JWT_SECRET\" > \"\$SECRETS_SEEN\"; mkdir -p var/cache/test; touch var/cache/test/seeded-container; exit \"\${SEED_STATUS:-0}\";; *cache:warmup*) exit \"\${WARMUP_STATUS:-0}\";; *intakt:demo:create*) exit \"\${CREATE_STATUS:-0}\";; *intakt:ai:tiers*) exit \"\${TIERS_STATUS:-0}\";; *intakt:ai:check-startup-clis*) exit \"\${CLI_CHECK_STATUS:-0}\";; *intakt:sample:show*) [[ -n \${SHOW_SECONDS:-} ]] && { sleep \"\$SHOW_SECONDS\" </dev/null >/dev/null 2>&1; echo 'the slow show ended' >> \"\$CALLS\"; }; echo 'the review block'; exit \"\${SHOW_STATUS:-0}\";; esac\nexit 0\n");
        // The server notes its run only after the scheduler watcher (bounded): the entrypoint starts them in parallel, so the test forces the order it must survive.
        $filesystem->dumpFile($programs.'/frankenphp', "#!/bin/bash\ncase \"\$*\" in *validate*) ;; *) for _ in {1..600}; do grep -q scheduler_watcher \"\$CALLS\" && break; sleep 0.1; done;; esac\necho \"frankenphp \$*\" >> \"\$CALLS\"\ncase \"\$*\" in *validate*) [[ -n \${SECRETS_SEEN:-} ]] && echo \"\$APP_SECRET \$MERCURE_JWT_SECRET\" > \"\$SECRETS_SEEN\"; exit 0;; esac\necho 'the server started'\nexec sleep 60 </dev/null >/dev/null 2>&1\n");
        // The health check answers only once the server runs and after CURL_FAILURES refused calls, so the test forces a start where the server is not up yet; with CURL_SECONDS every call takes that long and notes its end, so the test forces a stop that arrives while one runs; the TERM trap is its first statement and kills the pause only once one started ($! stays empty until then), so a stop in any order ends the call and no pause outlives the test.
        $filesystem->dumpFile($programs.'/curl', "#!/bin/bash\ntrap '[[ -n \$! ]] && kill \$! 2>/dev/null; exit 143' TERM\necho \"curl \$*\" >> \"\$CALLS\"\n[[ -n \${CURL_SECONDS:-} ]] && { sleep \"\$CURL_SECONDS\" </dev/null >/dev/null 2>&1 & wait \$!; echo 'the slow curl ended' >> \"\$CALLS\"; }\ngrep -q '^frankenphp run' \"\$CALLS\" || exit 7\n(( \$(grep -c '^curl ' \"\$CALLS\") > \${CURL_FAILURES:-0} )) || exit 7\nexit 0\n");
        // The real timeout, found on the test's own path (the stand-ins are not on it), with its arguments noted, so a test reads the limit the probe was given.
        $timeout = new ExecutableFinder()->find('timeout');
        self::assertNotNull($timeout);
        $filesystem->dumpFile($programs.'/timeout', "#!/bin/bash\necho \"timeout \$*\" >> \"\$CALLS\"\nexec ".escapeshellarg($timeout)." \"\$@\"\n");
        $filesystem->chmod([$programs.'/php', $programs.'/frankenphp', $programs.'/curl', $programs.'/timeout'], 0755);

        return $programs;
    }

    private function waitForTheAddress(string $address = 'http://localhost:7781'): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && !str_contains($this->entrypoint->getOutput(), $address)) {
            usleep(50_000);
        }

        self::assertStringContainsString($address, $this->entrypoint->getOutput(), $this->entrypoint->getErrorOutput());
    }

    private function waitForTheCall(string $call): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && !str_contains($this->calls(), $call)) {
            usleep(50_000);
        }

        self::assertStringContainsString($call, $this->calls(), $this->entrypoint->getErrorOutput());
    }

    // Two and a half polls of the entrypoint's one-second loop, so a step it repeats or prints later would have run.
    private function waitForMorePolls(): void
    {
        usleep(2_500_000);
    }

    private function waitForTheConsumersToIgnoreTheStop(): void
    {
        // The async consumer (MESSENGER_CONSUMERS is 1), the scheduler watcher and the resume worker: a count of the consumers seen so far would pass with only the first one up.
        $consumers = 3;
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && substr_count($this->calls(), 'a consumer ignores the stop') < $consumers) {
            usleep(50_000);
        }

        self::assertSame($consumers, substr_count($this->calls(), 'a consumer ignores the stop'), $this->entrypoint->getErrorOutput());
    }

    // The signal reaches only the entrypoint, as a container stop does, so its children end only when its trap runs.
    private function secondsToStop(): float
    {
        $sent = hrtime(true);
        $this->entrypoint->signal(self::TERMINATE);
        $this->entrypoint->wait();

        return (hrtime(true) - $sent) / 1_000_000_000;
    }

    private function waitForErrorOutputOf(string $text): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && !str_contains($this->entrypoint->getErrorOutput(), $text)) {
            usleep(50_000);
        }

        self::assertStringContainsString($text, $this->entrypoint->getErrorOutput());
    }

    // The web server and every consumer stand-in end in a sleep of 60 seconds, and the web server is started first, so the last of them is a consumer; the poll's pause and the probe are other children. A consumer stand-in replaces itself with that sleep only after its call is noted, so the test waits for it, and it reads the children from the kernel's proc children file rather than from pgrep, which a test machine may lack.
    private function aConsumerPid(): int
    {
        $pid = (int) $this->entrypoint->getPid();
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        do {
            $children = array_values(array_filter(explode(' ', trim((string) @file_get_contents(sprintf('/proc/%d/task/%d/children', $pid, $pid)))), static fn (string $child): bool => '' !== $child));
            $consumers = array_values(array_filter($children, static fn (string $child): bool => "sleep\x0060\x00" === @file_get_contents('/proc/'.$child.'/cmdline')));

            if (count($consumers) > 1) {
                return (int) array_last($consumers);
            }

            usleep(50_000);
        } while (hrtime(true) < $deadline);

        self::fail('no consumer among '.implode(',', $children));
    }

    private function waitForTheServer(): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && (!str_contains($this->calls(), 'frankenphp run') || !str_contains($this->calls(), 'messenger:consume scheduler_watcher'))) {
            usleep(50_000);
        }

        self::assertStringContainsString('frankenphp run', $this->calls(), $this->entrypoint->getErrorOutput());
    }

    private function seen(): string
    {
        return new Filesystem()->readFile($this->callsFile().'.seen');
    }

    private function calls(): string
    {
        $calls = @file_get_contents($this->callsFile());

        return is_string($calls) ? $calls : '';
    }

    private function givenTheDataFileRouterLine(string $line): void
    {
        $filesystem = new Filesystem();
        $contents = preg_replace('/^router_url:.*$/m', $line, $filesystem->readFile($this->dataFile()), 1, $replaced);
        self::assertSame(1, $replaced);
        $filesystem->dumpFile($this->dataFile(), (string) $contents);
    }

    // Where the image's working directory holds it, because the entrypoint reads it by that relative path.
    private function dataFile(): string
    {
        return $this->directory.'/config/sample-project.yaml';
    }

    private function callsFile(): string
    {
        return $this->directory.'/calls';
    }

    /**
     * @return list<string>
     */
    private function consoleCallsBeforeTheConsumers(): array
    {
        $calls = [];
        foreach (explode("\n", $this->calls()) as $call) {
            if (str_contains($call, 'messenger:consume')) {
                break;
            }

            if (str_starts_with($call, 'php ')) {
                $calls[] = substr($call, 4);
            }
        }

        return $calls;
    }
}
