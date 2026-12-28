<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Build\Contract\BuildBrief;
use Intakt\Core\Build\Contract\Decisions;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildStopRule;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Build\Domain\GatesAtOnce;
use Intakt\Core\Build\Domain\SessionConversation;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Build\UseCase\RunBuildJob\AccountLimit;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobObserver;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildVerdict;
use Intakt\Core\Build\UseCase\RunBuildJob\BundleTrees;
use Intakt\Core\Build\UseCase\RunBuildJob\ChangedFiles;
use Intakt\Core\Build\UseCase\RunBuildJob\IsolatedSessionLog;
use Intakt\Core\Build\UseCase\RunBuildJob\RecordedBuildStops;
use Intakt\Core\Build\UseCase\RunBuildJob\RejectedBuildLogin;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\StrippedBlobs;
use Intakt\Core\Git\Contract\GitStream;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Infrastructure\ContainerJobRunner;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressLog;
use Intakt\Core\Job\Infrastructure\EgressProxy;
use Intakt\Core\Job\Infrastructure\EgressProxyDefinition;
use Intakt\Core\Job\Infrastructure\JobContainerDefinition;
use Intakt\Core\Job\Infrastructure\JobContainers;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Core\Job\Infrastructure\JobLedger;
use Intakt\Core\Job\Infrastructure\JobLocks;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use Intakt\Core\Job\Infrastructure\OrphanedJobs;
use Intakt\Core\Job\Infrastructure\StartCheckLog;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use Intakt\Tests\Core\Ai\Infrastructure\NoCooldowns;
use Intakt\Tests\Core\Build\CliHosts;
use Intakt\Tests\Core\Job\FakeDockerEngine;
use Intakt\Tests\Core\Job\ShippedEgressProxyImage;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// The build runs through the real job runner on real output folders, so the limit that refuses or keeps its files is the runner's own; the vendor's limit in the proxy's log is what makes the outcome show the conversation.
#[CoversClass(RunBuildJob::class)]
#[CoversClass(ContainerJobRunner::class)]
#[CoversClass(JobOutputDirectories::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(JobSpec::class)]
#[UsesClass(BuildJobOutcome::class)]
#[UsesClass(AccountLimit::class)]
#[UsesClass(SessionConversation::class)]
final class BuildConversationAtTheOutputLimitTest extends TestCase
{
    private const string TEXT = "feat: add the parser\n";

    private const string LOG = "claude exited with 0\n";

    private const string USAGE = '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":5,"output_tokens":6,"cache_read_input_tokens":7,"cache_creation_input_tokens":8}}}'."\n";

    private const string CONVERSATION = "\"The parser is done.\"\n";

    private const string LEFT_OUT = "no conversation is handed back: it did not fit the limits on the job's output\n";

    private string $folder = '';

    private string $log = self::LOG;

    // Both sizes in one test, because the one that fits passes without the rule too and so proves nothing alone.
    public function testAFinishedBuildKeepsItsResultAtBothSizesAndItsConversationOnlyWhereItFits(): void
    {
        $exact = strlen(self::CONVERSATION);

        $withRoomForBoth = $this->whenABuildLeavesRoomFor($exact);
        $oneByteShort = $this->whenABuildLeavesRoomFor($exact - 1);

        $this->assertHandsBackItsResult($exact, $withRoomForBoth);
        self::assertSame([self::LOG, 'The parser is done.'], [$withRoomForBoth->log, $withRoomForBoth->limit?->conversation]);
        $this->assertHandsBackItsResult($exact - 1, $oneByteShort);
        self::assertSame([self::LOG.self::LEFT_OUT, SessionConversation::UNREADABLE], [$oneByteShort->log, $oneByteShort->limit?->conversation]);
    }

    public function testABuildLogWithoutALastLineEndStillGetsTheReasonOnALineOfItsOwn(): void
    {
        $this->log = 'claude exited with 0';

        $outcome = $this->whenABuildLeavesRoomFor(0);

        self::assertSame("claude exited with 0\n".self::LEFT_OUT, $outcome->log);
    }

    public function testABuildWhoseResultAloneIsOverTheLimitIsStillRefused(): void
    {
        $outcome = $this->whenABuildLeavesRoomFor(-1);

        self::assertSame([BuildVerdict::NoResult, null], [$outcome->verdict, $outcome->bundle]);
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-conversation-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder.'/clone');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function whenABuildLeavesRoomFor(int $bytes): BuildJobOutcome
    {
        $job = new BuildJob('demo', $this->folder.'/clone', 'task', new BuildBrief('task', new Decisions(), null), Tier::Standard, 'intakt-job-demo:1', new TaskSoFar(0, 0));
        $engine = new FakeDockerEngine();
        $engine->proxyLogs($job->jobId()->value, "login gateway: the vendor limits the account until 1762855200\n");
        $engine->behaveAs($job->jobId()->value, function (string $output) use ($bytes): array {
            file_put_contents($output.'/'.RunBuildJob::CONVERSATION, self::CONVERSATION);
            file_put_contents($output.'/'.RunBuildJob::LOG, $this->log);
            file_put_contents($output.'/'.RunBuildJob::USAGE, self::USAGE);
            file_put_contents($output.'/'.RunBuildJob::PULL_REQUEST_TEXT, self::TEXT);
            $bundle = fopen($output.'/'.RunBuildJob::BUNDLE, 'w');
            self::assertNotFalse($bundle);
            ftruncate($bundle, max(0, $this->bundleBytesLeaving($bytes)));
            fclose($bundle);

            return [0, false];
        });

        return $this->buildsOn($engine)->run($job);
    }

    private function bundleBytesLeaving(int $bytes): int
    {
        return JobOutputDirectories::MAX_BYTES - strlen($this->log.self::USAGE.self::TEXT) - $bytes;
    }

    private function assertHandsBackItsResult(int $room, BuildJobOutcome $outcome): void
    {
        self::assertSame([BuildVerdict::Built, $this->bundleBytesLeaving($room), self::TEXT], [$outcome->verdict, strlen((string) $outcome->bundle), $outcome->pullRequestText]);
        self::assertEquals(SessionUsage::read(new BuildUsage(5, 6, 7, 8)), $outcome->usage);
    }

    private function buildsOn(FakeDockerEngine $fake): RunBuildJob
    {
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('resolve')->willReturn(new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'));
        $root = dirname(__DIR__, 5);

        return new RunBuildJob(
            $tiers,
            new DeveloperPrompt(new Fence(), new PromptCut(new Fence())),
            $this->runnerOn($fake),
            new PhpGate(),
            new GatesAtOnce(12, 1),
            1500,
            new Filesystem(),
            $root.'/docker/job/build.sh',
            $root.'/docker/job/precheck.sh',
            $this->folder.'/prompts',
            new RecordedBuildStops(),
            new BuildLimits(1, 1, 1, 1, 3000),
            new IsolatedSessionLog($root.'/vendor/autoload.php'),
            new BuildJobObserver($fake->clock, new BundleTrees(new HardenedGit(), new Filesystem(), new ChangedFiles(), new StrippedBlobs(), new GitStream())),
            new BuildStopRule($fake->clock),
            new RejectedBuildLogin(new NoCooldowns(), new NullLogger()),
            CliHosts::ALL,
        );
    }

    private function runnerOn(FakeDockerEngine $fake): ContainerJobRunner
    {
        $engine = new DockerEngine($fake->client(), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));
        $outputs = new JobOutputDirectories($this->folder.'/jobs');
        $locks = new JobLocks(new LockFactory(new InMemoryStore()));
        $ledger = new JobLedger(new InMemoryLedger());

        return new ContainerJobRunner(
            $locks,
            new OrphanedJobs($engine, $outputs, $locks, $ledger),
            $outputs,
            new JobContainers(
                $engine,
                new JobContainerDefinition(dirname(__DIR__, 5).'/docker/job/start-check.sh'),
                new EgressProxy($engine, new EgressProxyDefinition(), ShippedEgressProxyImage::on($engine), new EgressLog(), $ledger, $fake->clock),
                $fake->clock,
            ),
            $ledger,
            new StartCheckLog(),
        );
    }
}
