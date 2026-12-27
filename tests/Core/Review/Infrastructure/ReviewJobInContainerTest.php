<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Job\Infrastructure\ContainerJobRunner;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressLog;
use Intakt\Core\Job\Infrastructure\EgressProxy;
use Intakt\Core\Job\Infrastructure\EgressProxyDefinition;
use Intakt\Core\Job\Infrastructure\JobContainerDefinition;
use Intakt\Core\Job\Infrastructure\JobContainerRequest;
use Intakt\Core\Job\Infrastructure\JobContainers;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Core\Job\Infrastructure\JobLedger;
use Intakt\Core\Job\Infrastructure\JobLocks;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use Intakt\Core\Job\Infrastructure\OrphanedJobs;
use Intakt\Core\Job\Infrastructure\StartCheckLog;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeRan;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Review\Infrastructure\ClaudeCodeJobEvents;
use Intakt\Core\Review\Infrastructure\ProbeFolder;
use Intakt\Core\Review\Infrastructure\ProbeRequests;
use Intakt\Core\Review\Infrastructure\ReportedUsage;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobAnswer;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\ReviewJobImages;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Core\Job\FakeDockerEngine;
use Intakt\Tests\Core\Job\ShippedEgressProxyImage;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

// The review job through the container runner, its engine client and its egress proxy, with only the Docker daemon scripted, because the build sandbox has none.
#[CoversClass(ReviewJob::class)]
#[UsesClass(ReviewJobAnswer::class)]
#[UsesClass(ClaudeCodeJobEvents::class)]
#[UsesClass(ReportedUsage::class)]
#[UsesClass(ReviewJobImages::class)]
#[UsesClass(ReviewJobRequest::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(JobSpec::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(EgressLogin::class)]
#[UsesClass(HeldLogin::class)]
#[UsesClass(ContainerJobRunner::class)]
#[UsesClass(DockerEngine::class)]
#[UsesClass(JobInstall::class)]
#[UsesClass(EgressLog::class)]
#[UsesClass(EgressProxy::class)]
#[UsesClass(EgressProxyDefinition::class)]
#[UsesClass(JobContainerDefinition::class)]
#[UsesClass(JobContainerRequest::class)]
#[UsesClass(JobContainers::class)]
#[UsesClass(JobLedger::class)]
#[UsesClass(JobLocks::class)]
#[UsesClass(JobOutputDirectories::class)]
#[UsesClass(OrphanedJobs::class)]
#[UsesClass(StartCheckLog::class)]
#[UsesClass(ProbeRequests::class)]
#[UsesClass(ProbeFolder::class)]
#[UsesClass(ReviewProbes::class)]
#[UsesClass(ReviewJobFailure::class)]
#[UsesClass(JobProbes::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(ProbeRan::class)]
#[UsesClass(ProbeTarget::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeCanary::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
#[UsesClass(RunProbe::class)]
final class ReviewJobInContainerTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../../../docker/job/review.sh';

    private const string START_CHECK = __DIR__.'/../../../../docker/job/start-check.sh';

    private const string HEAD = '0123456789abcdef0123456789abcdef01234567';

    // Written as Squid's native access log writes a refused tunnel, so the run reads the proxy's real format.
    private const string REFUSED_TUNNEL = "1762855200.123      0 192.0.2.3 TCP_DENIED/403 3924 CONNECT outside.example:443 - HIER_NONE/- text/html\n";

    private string $folder = '';

    private FakeDockerEngine $engine;

    private InMemoryLedger $ledger;

    private ?JobSpec $ran = null;

    /** @var array<string, mixed> */
    private array $networkWhileRunning = [];

    private MessageBus $probeBus;

    // Empty for a job that exits, because only a job that runs until its time limit writes these files into its output for the runner's looks.
    /** @var array<string, string> */
    private array $hangWriting = [];

    private ?string $answered = null;

    public function testTheReviewerGetsTheCheckoutOfTheHeadAsAReadOnlyMount(): void
    {
        $answer = $this->reviewInContainer();

        self::assertSame('{"verdict":"approve"}', $answer->text);
        $mounts = $this->hostConfig()['Mounts'];
        self::assertIsArray($mounts);
        self::assertContains(
            ['Type' => 'bind', 'Source' => $this->folder.'/checkout', 'Target' => ReviewJob::CHECKOUT, 'ReadOnly' => true],
            $mounts,
        );
        self::assertTrue($this->hostConfig()['ReadonlyRootfs']);
    }

    public function testTheReviewerIsOnlyOnAnInternalNetworkWhoseProxyAllowsItsVendorAlone(): void
    {
        $this->reviewInContainer();

        $ran = $this->ran;
        self::assertNotNull($ran);
        self::assertTrue($this->networkWhileRunning['Internal']);
        self::assertSame($this->engine->networkIdOf('intakt-job-'.$ran->id->value), $this->hostConfig()['NetworkMode']);
        $proxy = $this->engine->proxyDefinitionOf($ran->id->value);
        self::assertIsArray($proxy['Env']);
        $squid = $proxy['Env'][0];
        self::assertIsString($squid);
        self::assertStringContainsString("\nacl intakt_allowed dstdomain -n api.anthropic.com\n", $squid);
        self::assertStringContainsString("\nhttp_access deny all\n", $squid);
    }

    public function testATunnelToAnotherHostIsRefusedByTheProxyAndRecorded(): void
    {
        $this->reviewInContainer(self::REFUSED_TUNNEL);

        self::assertNotNull($this->ran);
        self::assertSame([LedgerEventKind::JobEgressRefused, LedgerEventKind::JobEnded], $this->ledger->kinds());
        self::assertSame(['job' => $this->ran->id->value, 'method' => 'CONNECT', 'target' => 'outside.example:443'], $this->ledger->payloads()[0]);
    }

    public function testARefusedAddressThatHoldsTheReviewsLoginIsRecordedWithoutIt(): void
    {
        $this->reviewInContainer(str_replace('outside', 'plant-login', self::REFUSED_TUNNEL), login: new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'PLANT-login'));

        self::assertSame('[redacted].example:443', $this->ledger->payloads()[0]['target']);
    }

    public function testTheContainerOfAClaudeCodeReviewHoldsNoLoginAndItsProxyDoes(): void
    {
        $this->reviewInContainer(
            probes: new JobProbes(),
            login: new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'PLANT-login'),
        );

        self::assertNotNull($this->ran);
        $job = $this->ran->id->value;
        $container = json_encode($this->engine->definitionOf($job), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        // Named first, so the search below is known to read a definition with an environment, a command and the inputs.
        foreach (['"HTTPS_PROXY=http://egress-proxy:3128"', '"intakt-review"', '"'.ReviewJob::PROMPT.'"', '"'.ProbeFolder::MOUNTED_AT.'"', '"'.EgressLogin::GATEWAY.'"'] as $part) {
            self::assertStringContainsString($part, $container);
        }
        self::assertStringNotContainsString('PLANT-login', $container);
        $mounts = $this->hostConfig()['Mounts'];
        self::assertIsArray($mounts);
        self::assertNotContains(ReviewJob::LOGIN, array_column($mounts, 'Target'));
        self::assertContains('INTAKT_EGRESS_LOGIN_TOKEN=PLANT-login', (array) $this->engine->proxyDefinitionOf($job)['Env']);
    }

    public function testAReviewWithProbesKeepsItsVendorAsTheOnlyHostAndGetsItsProbeFolderReadOnly(): void
    {
        $answer = $this->reviewInContainer(probes: new JobProbes());

        self::assertSame('{"verdict":"approve"}', $answer->text);
        self::assertNotNull($this->ran);
        self::assertSame(['api.anthropic.com'], [...$this->ran->egress->hosts]);
        self::assertTrue($this->networkWhileRunning['Internal']);
        $proxy = $this->engine->proxyDefinitionOf($this->ran->id->value);
        self::assertIsArray($proxy['Env']);
        $squid = $proxy['Env'][0];
        self::assertIsString($squid);
        self::assertStringContainsString("\nacl intakt_allowed dstdomain -n api.anthropic.com\n", $squid);
        $mounts = $this->hostConfig()['Mounts'];
        self::assertIsArray($mounts);
        self::assertSame([ReviewJob::CHECKOUT, ReviewJob::PROMPT, ProbeFolder::MOUNTED_AT, JobSpec::OUTPUT_DIRECTORY], array_column($mounts, 'Target'));
        self::assertCount(1, array_filter($mounts, static fn (mixed $mount): bool => is_array($mount) && ProbeFolder::MOUNTED_AT === ($mount['Target'] ?? null) && true === ($mount['ReadOnly'] ?? null)));
        self::assertContains(['Type' => 'bind', 'Source' => $this->folder.'/checkout', 'Target' => ReviewJob::CHECKOUT, 'ReadOnly' => true], $mounts);
    }

    // The job runs on until its time limit, as a CLI waiting for its tool does, so the runner's looks read the request it wrote and hand it to the sandbox's query.
    public function testAProbeTheRunningJobAsksForIsHandedToTheSandboxAndAnsweredInItsProbeFolder(): void
    {
        $asked = [];
        $this->probeBus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RunProbe::class => [static function (RunProbe $run) use (&$asked): ProbeOutcome {
            $asked[] = $run->probe->name;

            return ProbeCanary::NAME === $run->probe->name ? ProbeOutcome::ran(0, ProbeCanary::KNOWN_LINE."\n", 1.0) : ProbeOutcome::ran(0, "total: 3\n", 1.0);
        }]]))]);
        $this->hangWriting = ['probe-1.json' => json_encode(['name' => 'CartProbe.php', 'content' => "<?php\necho 3;\n"], JSON_THROW_ON_ERROR)];
        $target = new ProbeTarget(new BootAt('demo', new ChangeSource($this->folder.'/repository', 'main'), new CommitId(self::HEAD), ''), new CommitId(str_repeat('b', 40)));

        try {
            $this->reviewInContainer(probes: new JobProbes($target));
        } catch (ReviewJobFailure) {
            // Ended by its time limit, because the scripted job never exits by itself.
        }

        self::assertSame([ProbeCanary::NAME, 'CartProbe.php'], $asked);
        self::assertIsString($this->answered);
        self::assertStringContainsString('The probe ran and exited with 0.', $this->answered);
        self::assertSame([], (array) glob($this->folder.'/prompts/probes-*'));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-review-container-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder.'/checkout');
        $this->engine = new FakeDockerEngine();
        $this->ledger = new InMemoryLedger();
        $this->probeBus = new MessageBus();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function reviewInContainer(string $proxyLog = '', ?JobProbes $probes = null, ?AccountLogin $login = null): ReviewJobAnswer
    {
        $container = $this->containerRunner();
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec, ?JobWatcher $watcher = null) use ($container, $proxyLog) {
            $this->ran = $spec;
            $this->engine->proxyLogs($spec->id->value, $proxyLog);
            $this->scriptJob($spec);

            try {
                return $container->run($spec, $watcher);
            } finally {
                $this->answered = $this->firstProbeAnswerOf($spec);
            }
        });

        $review = new ReviewJob(new ReviewJobImages(['demo' => 'intakt-job/demo:review']), $runner, new Filesystem(), $this->engine->clock, self::createStub(CodexAccountErrors::class), self::createStub(AccountCooldowns::class), self::SCRIPT, $this->folder.'/prompts', new ReviewProbes($this->probeBus));

        return $review->run(new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'PLANT-prompt', $login, probes: $probes));
    }

    /**
     * @return array<string, mixed>
     */
    private function hostConfig(): array
    {
        self::assertNotNull($this->ran);
        /** @var array<string, mixed> $host */
        $host = $this->engine->definitionOf($this->ran->id->value)['HostConfig'];

        return $host;
    }

    private function containerRunner(): ContainerJobRunner
    {
        $engine = new DockerEngine($this->engine->client(), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));
        $outputs = new JobOutputDirectories($this->folder.'/jobs');
        $locks = new JobLocks(new LockFactory(new InMemoryStore()));
        $ledger = new JobLedger($this->ledger);

        return new ContainerJobRunner(
            $locks,
            new OrphanedJobs($engine, $outputs, $locks, $ledger),
            $outputs,
            new JobContainers(
                $engine,
                new JobContainerDefinition(self::START_CHECK),
                new EgressProxy($engine, new EgressProxyDefinition(), ShippedEgressProxyImage::on($engine), new EgressLog(), $ledger, $this->engine->clock),
                $this->engine->clock,
            ),
            $ledger,
            new StartCheckLog(),
        );
    }

    private function scriptJob(JobSpec $spec): void
    {
        if ([] !== $this->hangWriting) {
            $this->engine->hang($spec->id->value);
        }
        $this->engine->behaveAs($spec->id->value, function (string $output) use ($spec): array {
            $this->networkWhileRunning = $this->engine->networkOf('intakt-job-'.$spec->id->value);
            foreach ($this->hangWriting as $name => $contents) {
                file_put_contents($output.'/'.$name, $contents);
            }
            file_put_contents($output.'/'.ReviewJob::ANSWER, '{"type":"result","subtype":"success","is_error":false,"result":"{\"verdict\":\"approve\"}"}');
            file_put_contents($output.'/'.ReviewJob::LOG, "claude_code exited with 0\n");

            return [0, false];
        });
    }

    // Read before the job's inputs are removed, because the folder goes with them.
    private function firstProbeAnswerOf(JobSpec $spec): ?string
    {
        $folder = array_find($spec->inputs, static fn (JobInput $input): bool => ProbeFolder::MOUNTED_AT === $input->containerPath)?->hostPath;
        if (null === $folder || !is_file($folder.'/answer-1.json')) {
            return null;
        }
        $answer = json_decode(new Filesystem()->readFile($folder.'/answer-1.json'), true, flags: JSON_THROW_ON_ERROR);

        return is_array($answer) && is_string($answer['text'] ?? null) ? $answer['text'] : null;
    }
}
