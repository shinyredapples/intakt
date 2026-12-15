<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Runs the image's entrypoint outside a container against stand-ins for php and frankenphp, because what is proven here is which processes it starts, supervises and stops, not the image build.
#[CoversNothing]
final class EntrypointProcessesTest extends TestCase
{
    private const string SECRET = 'a-test-key-that-is-at-least-thirty-two-bytes-long';

    private const int SECONDS_TO_WAIT = 20;

    private const string CODEX_REVIEWERS = "standard: { provider: codex, model: gpt-6.3-astra }\n        review:\n            quorum: majority\n            reviewers:\n                - { role: docs, tier: standard, provider: codex, prompt: Look., budget: 5 }";

    // Every tier has a caller in Intakt's own process as the container wires it, so only the test environment's call sites, which drop that caller for the tier this names, make a tier that only review jobs call.
    private const array ONLY_REVIEW_JOBS_CALL_STANDARD = ['INTAKT_CONTAINER_ENGINE' => 'docker', 'INTAKT_TEST_REVIEW_JOB_ONLY_TIER' => 'standard'];

    // POSIX numbers rather than SIGKILL, SIGSTOP and SIGTERM, because those constants exist only with pcntl and the CI image has none.
    private const int KILL = 9;
    private const int STOP = 19;
    private const int CONTINUE = 18;
    private const int TERMINATE = 15;

    // The same 8 seconds as the entrypoint's grace period between SIGTERM and SIGKILL, because a stop that takes longer is cut off by Docker's 10 second stop timeout.
    private const int GRACE_SECONDS = 8;

    private const string ZOMBIE = 'Z';

    private const string SLEEPING = 'S';

    // Every stand-in inherits it from the entrypoint, so the cleanup kills a saved PID only while its environment holds exactly this name with the test's folder.
    private const string STAND_IN_FOLDER = 'INTAKT_ENTRYPOINT_TEST_FOLDER';

    private const string CADDYFILE_REJECTED = 'parsing caddyfile tokens: wrong argument count, at Caddyfile:19';

    private Process $entrypoint;

    private string $directory;

    /** @var array<string, false|string> */
    private array $environment;

    public function testTheConsumersAndTheSchedulerRunBesideTheWebServerAlsoWithPlainPhp(): void
    {
        $this->startEntrypoint();
        $processes = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);

        $programs = array_map(
            static fn (array $arguments): string => basename($arguments[0]),
            array_filter($this->childArguments(), static fn (array $arguments): bool => in_array('messenger:consume', $arguments, true)),
        );

        self::assertSame(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1], array_count_values($processes));
        self::assertSame(['php'], array_values(array_unique($programs)));
    }

    #[DataProvider('longRunningConsumers')]
    public function testAKilledConsumerIsStartedAgain(string $transport): void
    {
        $this->startEntrypoint();
        $before = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);
        $killed = (int) array_search($transport, $before, true);

        posix_kill($killed, self::KILL);
        $after = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1], [$killed]);

        self::assertArrayNotHasKey($killed, $after);
        self::assertStringContainsString($transport.' ended with status 137, starting it again', $this->entrypoint->getErrorOutput());
    }

    public function testTwoConsumersEndingTogetherAreBothStartedAgain(): void
    {
        $this->startEntrypoint();
        $before = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);
        $killed = array_keys($before, 'async', true);
        // Held stopped while both die, because only then are both exits in before it waits again, the order that lost one.
        $this->entrypoint->signal(self::STOP);
        foreach ($killed as $pid) {
            posix_kill($pid, self::KILL);
        }
        $this->waitUntilEnded($killed);
        $this->entrypoint->signal(self::CONTINUE);

        $after = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1], $killed);

        self::assertSame([], array_intersect($killed, array_keys($after)));
    }

    public function testAConsumerKilledWhileOthersAreStartedAgainIsStartedAgainToo(): void
    {
        $this->startEntrypoint();
        $before = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);
        $workers = $this->inEntrypointOrder(array_keys($before), (int) array_search('web', $before, true));
        // The entrypoint checks its children in this order, so the first one is already found alive when the last two are started again.
        $victim = (int) array_first($workers);
        $killedFirst = array_slice($workers, -2);
        $this->entrypoint->signal(self::STOP);
        foreach ($killedFirst as $pid) {
            posix_kill($pid, self::KILL);
        }
        $this->waitUntilEnded($killedFirst);
        $this->entrypoint->signal(self::CONTINUE);
        $this->waitForErrorOutput('starting it again', 2);

        posix_kill($victim, self::KILL);
        $after = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1], [$victim, ...$killedFirst]);

        self::assertSame([], array_intersect([$victim, ...$killedFirst], array_keys($after)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function longRunningConsumers(): iterable
    {
        yield 'a queue consumer' => ['async'];
        yield 'the scheduler' => ['scheduler_watcher'];
        yield 'the resume worker' => ['scheduler_resume'];
    }

    public function testStoppingTheEntrypointStopsEveryProcess(): void
    {
        $this->startEntrypoint();
        $processes = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);

        $this->entrypoint->signal(self::TERMINATE);
        $this->entrypoint->wait();

        self::assertSame(0, $this->entrypoint->getExitCode());
        self::assertSame([], array_filter(array_keys($processes), static fn (int $pid): bool => file_exists('/proc/'.$pid)));
    }

    public function testStoppingTheEntrypointBetweenStartingAChildAndRecordingItStopsThatChildToo(): void
    {
        // Bash runs a pending trap between two commands, so a SIGTERM sent by this DEBUG trap lands after "$1" & and before running[$!]=$1 of the first child, whose pid the trap notes: the order in which a stop that only knew recorded children left it running.
        $forcedOrder = <<<'BASH_WRAP'
        set -T
        trap 'if [[ "$BASH_COMMAND" == "running[\$!]=\$1" ]]; then trap - DEBUG; echo "$!" >> "$CHILD_STARTED_BEFORE_THE_STOP"; kill -TERM "$$"; fi' DEBUG
        source docker/entrypoint.sh
        BASH_WRAP;
        $this->startEntrypoint(['bash', '-c', $forcedOrder], ['CHILD_STARTED_BEFORE_THE_STOP' => $this->childrenStartedBeforeTheStopFile()]);

        $this->waitForTheEntrypointToEnd(self::GRACE_SECONDS);

        self::assertSame(0, $this->entrypoint->getExitCode(), $this->entrypoint->getErrorOutput());
        self::assertCount(1, $this->childrenStartedBeforeTheStop());
        self::assertSame([], array_filter($this->childrenStartedBeforeTheStop(), static fn (int $pid): bool => file_exists('/proc/'.$pid)));
    }

    public function testAConsumerThatDoesNotStopOnSigtermIsKilledSoTheEntrypointEnds(): void
    {
        $this->startEntrypoint();
        $processes = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);
        // A stopped process cannot act on SIGTERM, like a consumer whose SIGTERM arrived before its worker existed (upstream/messenger-consume-ignores-early-sigterm).
        posix_kill((int) array_search('async', $processes, true), self::STOP);
        // A timeout, so an entrypoint without the grace period fails here instead of waiting for that consumer forever.
        $this->entrypoint->setTimeout(self::SECONDS_TO_WAIT * 2);

        $this->entrypoint->signal(self::TERMINATE);
        $this->entrypoint->wait();

        self::assertSame(0, $this->entrypoint->getExitCode());
        self::assertSame([], array_filter(array_keys($processes), static fn (int $pid): bool => file_exists('/proc/'.$pid)));
    }

    public function testTheWebServerEndingStopsTheOthersSoTheContainerIsRestarted(): void
    {
        $this->startEntrypoint();
        $processes = $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);

        posix_kill((int) array_search('web', $processes, true), self::KILL);
        $this->entrypoint->wait();

        self::assertSame(137, $this->entrypoint->getExitCode());
        self::assertSame([], array_filter(array_keys($processes), static fn (int $pid): bool => file_exists('/proc/'.$pid)));
    }

    public function testACaddyfileFrankenPhpRejectsStopsTheEntrypointWithTheReasonBeforeAnythingStarts(): void
    {
        $this->startEntrypoint(environment: ['PATH' => $this->stubProgramsWithARejectedCaddyfile().':'.getenv('PATH')]);
        $this->entrypoint->setTimeout(self::SECONDS_TO_WAIT);

        $this->entrypoint->wait();

        self::assertNotSame(0, $this->entrypoint->getExitCode());
        self::assertStringContainsString(self::CADDYFILE_REJECTED, $this->entrypoint->getErrorOutput());
        self::assertStringNotContainsString('started:', $this->entrypoint->getErrorOutput());
    }

    public function testTheDockerSweepEndsBeforeAnyConsumerStarts(): void
    {
        // Held until the test releases it, so a consumer started beside the sweep would note that it started before the sweep ended.
        $this->startEntrypoint(environment: ['INTAKT_CONTAINER_ENGINE' => 'docker', 'HOLD_SWEEP' => '1']);

        $waitsForTheSweep = $this->waitsWithItsOnlyChildRunning('intakt:job:sweep', 'sweep');

        self::assertTrue($waitsForTheSweep, 'The entrypoint never waited for the held sweep.');
        self::assertSame([], $this->linesOf('validate-starts'));
        self::assertFileDoesNotExist($this->directory.'/consumer-starts');
        self::assertSame(['started'], $this->linesOf('sweep'));

        new Filesystem()->touch($this->directory.'/release-sweep');
        $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);
        $this->waitForTheConsumerStarts('consumer-starts');

        self::assertSame(['started', 'ended'], $this->linesOf('sweep'));
        self::assertSame(['after'], $this->linesOf('validate-starts'));
        self::assertSame(['after', 'after', 'after', 'after'], $this->linesOf('consumer-starts'));
    }

    #[DataProvider('installsWithoutTheDockerEngine')]
    public function testAnInstallWithoutTheDockerEngineStartsItsConsumersWithoutASweep(false|string $engine): void
    {
        $this->startEntrypoint(environment: ['INTAKT_CONTAINER_ENGINE' => $engine]);

        $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);

        self::assertFileDoesNotExist($this->directory.'/sweep');
    }

    /**
     * @return iterable<string, array{false|string}>
     */
    public static function installsWithoutTheDockerEngine(): iterable
    {
        yield 'the engine unset' => [false];
        yield 'the engine left empty' => [''];
        // Refused by the review that would use it, so the start does not ask an engine it cannot name.
        yield 'another engine' => ['podman'];
    }

    public function testAFailedSweepStopsTheStartWithItsReasonBeforeAnyConsumerStarts(): void
    {
        $this->startEntrypoint(environment: ['INTAKT_CONTAINER_ENGINE' => 'docker', 'SWEEP_FAILURE' => 'The Docker Engine is not reachable']);
        $this->entrypoint->setTimeout(self::SECONDS_TO_WAIT);

        $this->entrypoint->wait();

        self::assertSame(1, $this->entrypoint->getExitCode());
        self::assertStringContainsString('The Docker Engine is not reachable', $this->entrypoint->getErrorOutput());
        self::assertStringContainsString('could not sweep the resources of ended jobs', $this->entrypoint->getErrorOutput());
        self::assertFileDoesNotExist($this->directory.'/consumer-starts');
    }

    /**
     * @param list<string> $sweep
     */
    #[DataProvider('startsWithAndWithoutTheSweep')]
    public function testTheDeliveryRecoveryEndsAfterAnySweepAndBeforeAnyConsumerStarts(false|string $engine, array $sweep): void
    {
        // Held until the test releases it, so a consumer started beside the recovery would note that it started before the recovery ended.
        $this->startEntrypoint(environment: ['INTAKT_CONTAINER_ENGINE' => $engine, 'HOLD_RECOVERY' => '1']);

        $waitsForTheRecovery = $this->waitsWithItsOnlyChildRunning('intakt:messenger:recover-async-deliveries', 'recovery');

        self::assertTrue($waitsForTheRecovery, 'The entrypoint never waited for the held recovery.');
        self::assertSame($sweep, $this->linesOf('sweep'));
        self::assertSame(['started'], $this->linesOf('recovery'));
        self::assertFileDoesNotExist($this->directory.'/consumer-starts-by-recovery');

        new Filesystem()->touch($this->directory.'/release-recovery');
        $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);
        $this->waitForTheConsumerStarts('consumer-starts-by-recovery');

        self::assertSame(['started', 'ended'], $this->linesOf('recovery'));
        self::assertSame(['after', 'after', 'after', 'after'], $this->linesOf('consumer-starts-by-recovery'));
    }

    /**
     * @return iterable<string, array{false|string, list<string>}>
     */
    public static function startsWithAndWithoutTheSweep(): iterable
    {
        yield 'after the Docker sweep' => ['docker', ['started', 'ended']];
        yield 'the engine unset' => [false, []];
        yield 'the engine left empty' => ['', []];
        yield 'another engine' => ['podman', []];
    }

    public function testAFailedDeliveryRecoveryStopsTheStartWithItsReasonBeforeAnyConsumerStarts(): void
    {
        $this->startEntrypoint(environment: ['RECOVERY_FAILURE' => 'The async queue is not on a Doctrine transport']);
        $this->entrypoint->setTimeout(self::SECONDS_TO_WAIT);

        $this->entrypoint->wait();

        self::assertSame(1, $this->entrypoint->getExitCode());
        self::assertStringContainsString('The async queue is not on a Doctrine transport', $this->entrypoint->getErrorOutput());
        self::assertStringContainsString('could not give back the deliveries of consumers an earlier start left', $this->entrypoint->getErrorOutput());
        self::assertFileDoesNotExist($this->directory.'/consumer-starts');
    }

    public function testAnInProcessTierWithAMissingCliStopsBootAndNamesTheProjectTierAndCli(): void
    {
        $this->startTheRealCliCheck('light: { provider: claude_code, model: haiku }');

        $this->entrypoint->wait();

        $errors = (string) preg_replace('/\s*\n\s*/', ' ', $this->entrypoint->getErrorOutput());
        self::assertSame(1, $this->entrypoint->getExitCode(), $errors);
        self::assertStringContainsString('Project "alpha", tier "light": the claude CLI cannot run in Intakt\'s container (not found on PATH, or not executable); its callers in Intakt\'s own process: judge.', $errors);
        self::assertStringContainsString('so nothing is started; the project, tier and CLI are named above', $errors);
        self::assertFileDoesNotExist($this->directory.'/recovery');
        self::assertFileDoesNotExist($this->directory.'/consumer-starts');
    }

    public function testAnInProcessClaudeCodeTierWithARunnableCliBoots(): void
    {
        $this->cliFixture('claude');
        $this->startTheRealCliCheck('light: { provider: claude_code, model: haiku }');

        $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);

        self::assertSame(['--version'], $this->linesOf('claude-calls'));
        self::assertSame(['started', 'ended'], $this->linesOf('recovery'));
    }

    public function testACodexTierWhoseReviewersRunInReviewJobsStillStopsBootForItsInProcessCaller(): void
    {
        $this->startTheRealCliCheck("standard: { provider: codex, model: gpt-6.3-astra }\n        review:\n            quorum: majority\n            reviewers:\n                - { role: docs, tier: standard, provider: codex, prompt: Look., budget: 5 }", ['INTAKT_CONTAINER_ENGINE' => 'docker']);

        $this->entrypoint->wait();

        $errors = (string) preg_replace('/\s*\n\s*/', ' ', $this->entrypoint->getErrorOutput());
        self::assertSame(1, $this->entrypoint->getExitCode(), $errors);
        self::assertStringContainsString('Project "alpha", tier "standard": the codex CLI cannot run in Intakt\'s container (not found on PATH, or not executable); its callers in Intakt\'s own process: sizing.', $errors);
        self::assertStringNotContainsString('reviewer docs', $errors);
    }

    public function testACodexTierOnlyReviewJobsCallBootsWithoutLocalCodexWhenTheReviewImageHasIt(): void
    {
        $this->reviewImageFixture(['@openai/codex' => 'codex']);
        $this->startTheRealCliCheck(self::CODEX_REVIEWERS, self::ONLY_REVIEW_JOBS_CALL_STANDARD);

        $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]);

        self::assertFileDoesNotExist($this->directory.'/clis/codex');
        self::assertSame(['started', 'ended'], $this->linesOf('recovery'));
        $this->printForTheEvidence();
    }

    public function testACliTheReviewImageLacksStopsBootAndNamesTheProjectTierAndCli(): void
    {
        $this->reviewImageFixture(['@anthropic-ai/claude-code' => 'claude']);
        $this->cliFixture('codex');
        $this->startTheRealCliCheck(self::CODEX_REVIEWERS, self::ONLY_REVIEW_JOBS_CALL_STANDARD);

        $this->entrypoint->wait();

        $errors = (string) preg_replace('/\s*\n\s*/', ' ', $this->entrypoint->getErrorOutput());
        self::assertSame(1, $this->entrypoint->getExitCode(), $errors);
        self::assertStringContainsString('Project "alpha", tier "standard": the codex CLI is not in the review image (no package the review image installs provides it); its callers in review jobs: reviewer docs.', $errors);
        self::assertStringContainsString('names a CLI that cannot run where its callers run (this container or the review image), so nothing is started; the project, tier and CLI are named above', $errors);
        self::assertFileDoesNotExist($this->directory.'/recovery');
        self::assertFileDoesNotExist($this->directory.'/consumer-starts');
        $this->printForTheEvidence();
    }

    public function testAnEntrypointATestLeftStoppedStillStopsEveryProcessWhenTheTestEnds(): void
    {
        $this->startEntrypoint();
        $children = array_keys($this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]));
        // Left stopped, because that is how a test that fails between its SIGSTOP and its SIGCONT leaves it.
        $this->entrypoint->signal(self::STOP);

        try {
            $this->stopTheEntrypoint();

            self::assertSame([], array_values(array_filter($children, $this->hasNotEnded(...))));
        } finally {
            $this->killStandInsStillRunning($children);
        }
    }

    public function testTheCleanupKillsALeftOverStandInButNoProcessThatReusedASavedPid(): void
    {
        $this->startEntrypoint();
        $standIn = (int) array_search('scheduler_watcher', $this->waitForProcesses(['web' => 1, 'async' => 2, 'scheduler_watcher' => 1, 'scheduler_resume' => 1]), true);
        $unrelated = new Process(['sleep', '30']);
        $unrelated->start();
        $namingASimilarFolder = new Process(['sleep', '30'], env: [self::STAND_IN_FOLDER => $this->directory.'-other']);
        $namingASimilarFolder->start();

        try {
            $this->waitUntilItsEnvironmentHolds((int) $namingASimilarFolder->getPid(), self::STAND_IN_FOLDER.'='.$this->directory.'-other');

            $this->killStandInsStillRunning([$standIn, (int) $unrelated->getPid(), (int) $namingASimilarFolder->getPid()]);

            $this->waitUntilEnded([$standIn]);
            self::assertTrue($unrelated->isRunning());
            self::assertTrue($namingASimilarFolder->isRunning());
        } finally {
            $unrelated->stop(0);
            $namingASimilarFolder->stop(0);
        }
    }

    protected function setUp(): void
    {
        // The entrypoint is started per test, not per class, because each test kills, stops or restarts its processes and so cannot share them.
        $this->directory = sys_get_temp_dir().'/intakt-entrypoint-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $this->environment = [
            'PATH' => $this->standInPrograms().':'.getenv('PATH'),
            self::STAND_IN_FOLDER => $this->directory,
            // In the test's folder, because every start removes the cache it builds again, and this one runs in the checkout.
            'APP_CACHE_DIR' => $this->directory.'/cache',
            'APP_BUILD_DIR' => false,
            // Cleared, so a value in the test runner's own environment cannot start a sweep.
            'INTAKT_CONTAINER_ENGINE' => false,
            'MESSENGER_CONSUMERS' => '2',
            'WORKER_MEMORY_CEILING_MB' => '256',
            'APP_SECRET' => self::SECRET,
            'MERCURE_JWT_SECRET' => self::SECRET,
            'MERCURE_JWT_ISSUER' => 'http://localhost',
        ];
    }

    protected function tearDown(): void
    {
        $this->stopTheEntrypoint();
        // Killed here because an entrypoint with the defect the forced-order test proves absent ends without stopping this child, which would otherwise outlive the test.
        $this->killStandInsStillRunning($this->childrenStartedBeforeTheStop());
        new Filesystem()->remove($this->directory);
    }

    private function stopTheEntrypoint(): void
    {
        $pid = $this->entrypoint->getPid();

        // Resumed first, because a test that failed while holding it stopped would leave it unable to act on SIGTERM, so the kill below would end it before it stops its children.
        if (null !== $pid) {
            posix_kill($pid, self::CONTINUE);
        }

        // Longer than the entrypoint's grace period, so it ends its children itself and none outlives the test.
        $this->entrypoint->stop(15);
    }

    /**
     * @param list<string>                $command
     * @param array<string, false|string> $environment
     */
    private function startEntrypoint(array $command = ['docker/entrypoint.sh'], array $environment = []): void
    {
        $this->entrypoint = new Process($command, dirname(__DIR__, 4), [...$this->environment, ...$environment]);
        $this->entrypoint->setTimeout(null);
        $this->entrypoint->start();
    }

    /**
     * @param array<string, false|string> $environment
     */
    // A real project file and SQLite database in the test's folder, because the real check compiles its container from them as the start after a warmup does.
    private function startTheRealCliCheck(string $tiers, array $environment = []): void
    {
        new Filesystem()->dumpFile($this->directory.'/intakt.yaml', "codex: { model: gpt-6.3-astra, effort: high }\nprojects:\n    alpha:\n        tiers:\n            strong: { provider: anthropic, model: big }\n            ".$tiers."\n");
        new Filesystem()->mkdir($this->directory.'/clis');
        $this->startEntrypoint(environment: [
            'REAL_CLI_CHECK' => '1',
            'APP_ENV' => 'test',
            'INTAKT_CONFIG' => $this->directory.'/intakt.yaml',
            'DATABASE_URL' => 'sqlite:///'.$this->directory.'/intakt.sqlite',
            ...$environment,
        ]);
        $this->entrypoint->setTimeout(self::SECONDS_TO_WAIT * 6);
    }

    /**
     * @param array<string, string> $executables
     */
    // A manifest and lock of the review image's CLIs in the test's folder, because the shipped one lists both CLIs and so cannot show a missing one.
    private function reviewImageFixture(array $executables): void
    {
        $packages = [];

        foreach ($executables as $package => $executable) {
            $packages['node_modules/'.$package] = ['version' => '1.0.0', 'bin' => [$executable => 'bin/'.$executable]];
        }

        new Filesystem()->dumpFile($this->directory.'/image/package.json', json_encode(['dependencies' => array_fill_keys(array_keys($executables), '1.0.0')], JSON_THROW_ON_ERROR));
        new Filesystem()->dumpFile($this->directory.'/image/package-lock.json', json_encode(['lockfileVersion' => 3, 'packages' => $packages], JSON_THROW_ON_ERROR));
        $this->environment['INTAKT_TEST_REVIEW_IMAGE_MANIFEST'] = $this->directory.'/image/package.json';
    }

    // The start's output for a pull request's evidence, only when asked for, because a passing test prints nothing otherwise.
    private function printForTheEvidence(): void
    {
        if (false !== getenv('INTAKT_STARTUP_EVIDENCE')) {
            fwrite(STDERR, $this->entrypoint->getOutput().$this->entrypoint->getErrorOutput());
        }
    }

    // Notes each call, so a test sees that the check started this CLI and not one elsewhere on the machine. The folder is written into the script, because the check hands the CLI none of the test's variables.
    private function cliFixture(string $name): void
    {
        new Filesystem()->dumpFile($this->directory.'/clis/'.$name, "#!/bin/sh\necho \"\$*\" >> ".escapeshellarg($this->directory.'/'.$name.'-calls')."\necho '2.1.330 (Claude Code)'\n");
        new Filesystem()->chmod($this->directory.'/clis/'.$name, 0o755);
    }

    // Stand-ins that loop over sleep without exec, so /proc keeps their arguments; a bash script dies on SIGTERM and stops on SIGSTOP like the real programs, and the real start is proved by the image smoke test and CaddyfileWorkersTest.
    private function standInPrograms(): string
    {
        $programs = $this->directory.'/stubs';
        $filesystem = new Filesystem();
        $loop = "while :; do sleep 1; done\n";

        // The sweep and the delivery recovery each note their start and end, wait while HOLD_SWEEP or HOLD_RECOVERY is set until the test releases them, and fail with SWEEP_FAILURE or RECOVERY_FAILURE; each consumer notes whether each had ended when it started, so a consumer started beside a held one shows.
        $script = implode("\n", [
            '#!/bin/bash',
            'folder=$'.self::STAND_IN_FOLDER,
            'case "$*" in',
            "'-r '*)",
            "    printf 'APP_ENV=test\\nAPP_CACHE_DIR=%s\\nAPP_BUILD_DIR=\\nINTAKT_CONTAINER_ENGINE=%s\\n' \"\$APP_CACHE_DIR\" \"\${INTAKT_CONTAINER_ENGINE:-}\"",
            '    exit 0;;',
            '*migrate*|*cache:warmup*)',
            '    exit 0;;',
            '*intakt:job:sweep*)',
            '    echo started >> "$folder/sweep"',
            '    [[ -z ${HOLD_SWEEP:-} ]] || for _ in {1..600}; do [[ -e $folder/release-sweep ]] && break; sleep 0.1; done',
            '    [[ -z ${SWEEP_FAILURE:-} ]] || { echo "$SWEEP_FAILURE" >&2; exit 1; }',
            '    echo ended >> "$folder/sweep"',
            '    exit 0;;',
            // The real check with only the fixture CLIs on PATH, so a CLI installed on the test machine cannot stand in for a missing one.
            '*intakt:ai:check-startup-clis*)',
            '    echo started >> "$folder/cli-check"',
            '    [[ -z ${REAL_CLI_CHECK:-} ]] || PATH="$folder/clis" exec '.escapeshellarg(PHP_BINARY).' "$@"',
            '    exit 0;;',
            '*intakt:messenger:recover-async-deliveries*)',
            '    echo started >> "$folder/recovery"',
            '    [[ -z ${HOLD_RECOVERY:-} ]] || for _ in {1..600}; do [[ -e $folder/release-recovery ]] && break; sleep 0.1; done',
            '    [[ -z ${RECOVERY_FAILURE:-} ]] || { echo "$RECOVERY_FAILURE" >&2; exit 1; }',
            '    echo ended >> "$folder/recovery"',
            '    exit 0;;',
            '*messenger:consume*)',
            '    if [[ -e $folder/sweep ]] && grep -q ended "$folder/sweep"; then',
            '        echo after >> "$folder/consumer-starts"',
            '    else',
            '        echo before >> "$folder/consumer-starts"',
            '    fi',
            '    if [[ -e $folder/recovery ]] && grep -q ended "$folder/recovery"; then',
            '        echo after >> "$folder/consumer-starts-by-recovery"',
            '    else',
            '        echo before >> "$folder/consumer-starts-by-recovery"',
            '    fi;;',
            'esac',
            '',
        ]);
        $filesystem->dumpFile($programs.'/php', $script.$loop);
        // The validation notes the same way whether the sweep had ended, only when a sweep ran, so the starts without one stay as they were.
        $frankenphp = implode("\n", [
            '#!/bin/bash',
            'folder=$'.self::STAND_IN_FOLDER,
            'case "$*" in',
            '*validate*)',
            '    if [[ -e $folder/sweep ]]; then',
            '        if grep -q ended "$folder/sweep"; then',
            '            echo after >> "$folder/validate-starts"',
            '        else',
            '            echo before >> "$folder/validate-starts"',
            '        fi',
            '    fi',
            '    exit 0;;',
            'esac',
            '',
        ]);
        $filesystem->dumpFile($programs.'/frankenphp', $frankenphp.$loop);
        // The entrypoint's one second poll runs a tenth as long, so a restart takes tenths of a second; the 0.1 second steps of its stop and every other sleep keep their length, so the grace period stays 8 seconds.
        $filesystem->dumpFile($programs.'/sleep', "#!/bin/bash\n[[ \"\$*\" == 1 ]] && set -- 0.1\nexec \"\$(PATH=\${PATH#*:} command -v sleep)\" \"\$@\"\n");
        $filesystem->chmod([$programs.'/php', $programs.'/frankenphp', $programs.'/sleep'], 0755);

        return $programs;
    }

    // Stand-ins that note every start, so a web server or consumer started after the rejection shows in the output.
    private function stubProgramsWithARejectedCaddyfile(): string
    {
        $programs = $this->directory.'/rejecting-stubs';
        $filesystem = new Filesystem();
        $filesystem->dumpFile($programs.'/php', "#!/bin/bash\ncase \"\$*\" in '-r '*) printf 'APP_ENV=test\\nAPP_CACHE_DIR=%s\\nAPP_BUILD_DIR=\\nINTAKT_CONTAINER_ENGINE=\\n' \"\$APP_CACHE_DIR\"; exit 0;; *migrate*|*cache:warmup*|*intakt:ai:check-startup-clis*|*intakt:messenger:recover-async-deliveries*) exit 0;; esac\necho \"started: php \$*\" >&2\nexec sleep 300\n");
        $filesystem->dumpFile($programs.'/frankenphp', "#!/bin/bash\ncase \"\$*\" in *validate*) echo '".self::CADDYFILE_REJECTED."' >&2; exit 1;; esac\necho \"started: frankenphp \$*\" >&2\nexec sleep 300\n");
        $filesystem->chmod([$programs.'/php', $programs.'/frankenphp'], 0755);

        return $programs;
    }

    // A held command is released only once the entrypoint sleeps with it as its only child, because a quiet period would let a slow scheduler pass an entrypoint that sends it to the background and runs its next command before waiting for it.
    private function waitsWithItsOnlyChildRunning(string $command, string $startedFile): bool
    {
        $this->waitForFile($this->directory.'/'.$startedFile);
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;
        $waits = false;

        while (hrtime(true) < $deadline && !$waits) {
            $waits = $this->sleepsWithItsOnlyChildRunning($command);
            usleep(10_000);
        }

        return $waits;
    }

    private function waitForFile(string $file): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && !file_exists($file)) {
            usleep(10_000);
        }

        self::assertFileExists($file, $this->entrypoint->getErrorOutput());
    }

    // Compared as one list, because the stat line and the children list are read once each and a separate check per part would only add branches.
    private function sleepsWithItsOnlyChildRunning(string $command): bool
    {
        $pid = (int) $this->entrypoint->getPid();
        $status = (string) @file_get_contents('/proc/'.$pid.'/stat');
        $children = array_values(array_filter(explode(' ', trim((string) @file_get_contents(sprintf('/proc/%d/task/%d/children', $pid, $pid)))), static fn (string $part): bool => '' !== $part));
        $arguments = (string) @file_get_contents('/proc/'.($children[0] ?? '0').'/cmdline');

        return [self::SLEEPING, 1, true] === [substr($status, (int) strrpos($status, ')') + 2, 1), count($children), str_contains($arguments, $command)];
    }

    /**
     * @return list<string>
     */
    private function linesOf(string $file): array
    {
        $lines = @file($this->directory.'/'.$file, FILE_IGNORE_NEW_LINES);

        return is_array($lines) ? $lines : [];
    }

    private function waitForTheConsumerStarts(string $file): void
    {
        // Waited for because a stand-in shows in the process list a moment before it notes its start.
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && 4 > count($this->linesOf($file))) {
            usleep(10_000);
        }
    }

    private function childrenStartedBeforeTheStopFile(): string
    {
        return $this->directory.'/children-started-before-the-stop';
    }

    private function waitForTheEntrypointToEnd(int $seconds): void
    {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;

        while (hrtime(true) < $deadline && $this->entrypoint->isRunning()) {
            usleep(10_000);
        }

        self::assertFalse($this->entrypoint->isRunning(), sprintf('The entrypoint still runs %d seconds after SIGTERM, with %d children left.', $seconds, count(array_filter($this->childrenStartedBeforeTheStop(), static fn (int $pid): bool => file_exists('/proc/'.$pid)))));
    }

    /**
     * @return list<int>
     */
    private function childrenStartedBeforeTheStop(): array
    {
        $noted = @file_get_contents($this->childrenStartedBeforeTheStopFile());

        return is_string($noted) ? array_values(array_map(intval(...), array_filter(explode("\n", $noted), static fn (string $line): bool => '' !== $line))) : [];
    }

    /**
     * @param array<string, int> $expected
     * @param list<int>          $gone
     *
     * @return array<int, string>
     */
    private function waitForProcesses(array $expected, array $gone = []): array
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && $this->entrypoint->isRunning()) {
            $processes = array_map($this->roleOf(...), $this->childArguments());
            $counted = array_count_values($processes);
            ksort($counted);
            ksort($expected);

            if ($counted === $expected && [] === array_intersect($gone, array_keys($processes))) {
                return $processes;
            }

            usleep(10_000);
        }

        self::fail('The entrypoint did not start every process: '.$this->entrypoint->getOutput().$this->entrypoint->getErrorOutput());
    }

    /**
     * @param list<int> $pids
     */
    private function waitUntilEnded(array $pids): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && [] !== array_filter($pids, $this->hasNotEnded(...))) {
            usleep(10_000);
        }

        self::assertSame([], array_values(array_filter($pids, $this->hasNotEnded(...))), 'A killed consumer still runs.');
    }

    // A child of the stopped entrypoint stays a zombie until the entrypoint waits for it, so a zombie has ended and its exit is waiting there.
    private function hasNotEnded(int $pid): bool
    {
        $status = @file_get_contents('/proc/'.$pid.'/stat');

        if (!is_string($status)) {
            return false;
        }

        $end = strrpos($status, ')');

        return false !== $end && self::ZOMBIE !== substr($status, $end + 2, 1);
    }

    // Only a running process whose environment holds this test's mark exactly, because a saved PID of a child that ended may already name an unrelated process.
    /**
     * @param list<int> $pids
     */
    private function killStandInsStillRunning(array $pids): void
    {
        foreach ($pids as $pid) {
            // The PID may still be reused between this read and the signal: accepted, because the window is microseconds in a test and PHP has no pidfd to close it.
            if ($this->hasNotEnded($pid) && in_array($this->standInMark(), $this->environmentOf($pid), true)) {
                posix_kill($pid, self::KILL);
            }
        }
    }

    private function standInMark(): string
    {
        return self::STAND_IN_FOLDER.'='.$this->directory;
    }

    /**
     * @return list<string>
     */
    private function environmentOf(int $pid): array
    {
        return explode("\0", (string) @file_get_contents('/proc/'.$pid.'/environ'));
    }

    // A process reads its parent's environment until it runs its own program, so the test waits for that before it checks the cleanup spares it.
    private function waitUntilItsEnvironmentHolds(int $pid, string $entry): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && !in_array($entry, $this->environmentOf($pid), true)) {
            usleep(1_000);
        }

        self::assertContains($entry, $this->environmentOf($pid));
    }

    /**
     * @param list<int> $pids
     *
     * @return list<int>
     */
    private function inEntrypointOrder(array $pids, int $web): array
    {
        sort($pids);
        // Bash orders the keys of an associative array the same way for the same keys inserted in the same order, so this is the order the entrypoint checks its children in.
        $order = new Process(['bash', '-c', 'declare -A running=(); for pid in "$@"; do running[$pid]=x; done; printf "%s\n" "${!running[@]}"', 'bash', ...array_map(strval(...), $pids)]);
        $order->mustRun();

        return array_values(array_diff(array_map(intval(...), explode("\n", trim($order->getOutput()))), [$web]));
    }

    private function waitForErrorOutput(string $line, int $times): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && substr_count($this->entrypoint->getErrorOutput(), $line) < $times) {
            usleep(10_000);
        }

        self::assertGreaterThanOrEqual($times, substr_count($this->entrypoint->getErrorOutput(), $line), $this->entrypoint->getErrorOutput());
    }

    /**
     * @param list<string> $arguments
     */
    private function roleOf(array $arguments): string
    {
        if ('frankenphp' === basename($arguments[0])) {
            return 'web';
        }

        $consume = array_search('messenger:consume', $arguments, true);

        return false === $consume ? 'other' : ($arguments[$consume + 1] ?? 'other');
    }

    /**
     * @return array<int, list<string>>
     */
    private function childArguments(): array
    {
        $pid = $this->entrypoint->getPid();
        $children = null === $pid ? false : @file_get_contents(sprintf('/proc/%d/task/%d/children', $pid, $pid));
        $arguments = [];

        foreach (array_map(intval(...), array_filter(explode(' ', trim((string) $children)), static fn (string $part): bool => '' !== $part)) as $child) {
            $commandLine = @file_get_contents('/proc/'.$child.'/cmdline');

            if (!is_string($commandLine) || '' === $commandLine) {
                continue;
            }

            $parts = $this->withoutTheInterpreter(explode("\0", rtrim($commandLine, "\0")));

            // Left out because the entrypoint's poll sleeps in a child of its own, which it does not supervise.
            if ('sleep' !== basename($parts[0])) {
                $arguments[$child] = $parts;
            }
        }

        return $arguments;
    }

    /**
     * @param list<string> $parts
     *
     * @return list<string>
     */
    private function withoutTheInterpreter(array $parts): array
    {
        // A stand-in is a script, so the kernel starts it as its interpreter followed by its path.
        return str_starts_with($parts[1] ?? '', $this->directory) ? array_slice($parts, 1) : $parts;
    }
}
