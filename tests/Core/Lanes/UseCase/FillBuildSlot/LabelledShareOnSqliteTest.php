<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Connection;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ClaimedBuildQueue;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotHandler;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlotsCommand;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlotHandler;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\LocalRemoteCheckout;
use Intakt\Tests\Core\Build\LocalRemotePush;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Platform\DoctrineAsyncQueue;
use Intakt\Tests\Support\CompiledContainers;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Process\Process;

// The scripted run of a labelled share: the queue, a fill and a queue worker on the container and SQLite, with recorded issues, a scripted build job and a local repository, because a test must reach neither GitHub nor a model.
#[Group('persistence')]
#[CoversClass(FillBuildSlotsCommand::class)]
#[CoversClass(FillBuildSlotHandler::class)]
#[CoversClass(ClaimedBuildQueue::class)]
#[CoversClass(BuildClaimedTaskHandler::class)]
#[CoversClass(ReleaseBuildSlotHandler::class)]
#[UsesClass(BuildClaimedTask::class)]
#[UsesClass(FillBuildSlot::class)]
#[UsesClass(ReleaseBuildSlot::class)]
#[UsesClass(LocalRemoteCheckout::class)]
#[UsesClass(LocalRemotePush::class)]
final class LabelledShareOnSqliteTest extends KernelTestCase
{
    use DoctrineAsyncQueue;

    // Names a folder that gets the run's output, so the evidence of a pull request is what this test ran.
    private const string EVIDENCE_VARIABLE = 'LABELLED_SHARE_EVIDENCE';

    private const array IDENTITY = ['-c', 'user.name=Builder', '-c', 'user.email=builder@example.com'];

    private const array STEPS = ['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request'];

    // Above the four messages of one build, so a run that keeps queuing messages fails instead of hanging.
    private const int MESSAGES_AT_MOST = 20;

    /** @var array<string, array{mixed, mixed}> */
    private array $saved = [];

    private CompiledContainers $containers;

    private string $folder;

    private TemporaryRepository $remote;

    /** @var list<string> */
    private array $handled = [];

    /** @var list<string> */
    private array $transcript = [];

    #[TestWith(['queue_two_tasks_intakt.json', '', 'intakt'])]
    #[TestWith(['queue_two_tasks_build.json', ', eligibility_label: build', 'build'])]
    public function testATaskCarryingTheEligibilityLabelIsBuiltThroughEveryStepAndItsSlotIsFreeAgain(string $recording, string $watchExtra, string $label): void
    {
        $this->install($recording, $watchExtra);

        $queue = $this->console('intakt:queue:show', ['project' => 'alpha']);
        $this->console('intakt:lanes:fill', ['project' => 'alpha']);
        $this->workTheQueue();
        $this->keepTheEvidence($label);

        self::assertStringContainsString('1. #2 Carries '.$label, $queue);
        self::assertSame(['FillBuildSlot', 'BuildClaimedTask', 'ReleaseBuildSlot', 'FillBuildSlot'], $this->handled);
        self::assertSame(self::STEPS, $this->recordedSteps('step'));
        self::assertSame(array_fill(0, 8, 'passed'), $this->recordedSteps('outcome'));
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)]);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]);
        self::assertSame(1, $this->numberOfStarts());
        self::assertSame([2 => 'pushed'], $this->places());
        self::assertSame([['number' => 1, 'task' => null]], $this->slots());
        self::assertSame('feat(widgets): add the thing', $this->onTheRemote('log', '-1', '--format=%s', 'intakt/issue-2'));
    }

    public function testATaskWithoutTheEligibilityLabelIsNeverListedAndIsLeftAlone(): void
    {
        $this->install('queue_two_tasks_intakt.json', '');

        $queue = $this->console('intakt:queue:show', ['project' => 'alpha']);
        $this->console('intakt:lanes:fill', ['project' => 'alpha']);
        $this->workTheQueue();

        self::assertStringNotContainsString('#1', $queue);
        self::assertArrayNotHasKey(1, $this->places());
        self::assertNotContains('1', array_map(static fn (RecordedEvent $row): ?string => PayloadFields::of($row)->text('task'), [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]));
        self::assertSame("intakt/issue-2\nmain", $this->onTheRemote('for-each-ref', '--format=%(refname:short)', 'refs/heads'));
    }

    public function testAnotherFillAfterTheBuildStartsNoSecondBuild(): void
    {
        $this->install('queue_two_tasks_intakt.json', '');
        $this->console('intakt:lanes:fill', ['project' => 'alpha']);
        $this->workTheQueue();
        $this->handled = [];

        $this->console('intakt:lanes:fill', ['project' => 'alpha']);
        $this->workTheQueue();

        self::assertSame(['FillBuildSlot'], $this->handled);
        self::assertSame(self::STEPS, $this->recordedSteps('step'));
        self::assertSame(1, $this->numberOfStarts());
        self::assertSame([['number' => 1, 'task' => null]], $this->slots());
    }

    public static function tearDownAfterClass(): void
    {
        self::compiledContainers()->remove();
        parent::tearDownAfterClass();
    }

    protected static function getKernelClass(): string
    {
        return LocalRemoteKernel::class;
    }

    protected function setUp(): void
    {
        // Taken before any boot points the cache elsewhere, so tearing down restores the folder the other kernel tests use.
        $this->containers = self::compiledContainers();
        $this->folder = sys_get_temp_dir().'/intakt-labelled-share-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir([$this->folder.'/output', $this->folder.'/keys']);
        new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'orchestrator', '-f', $this->folder.'/keys/signing_key'])->mustRun();
        $this->remote = new TemporaryRepository();
        $this->remote->commitFile('a.txt', 'one');
        $this->scriptTheBuilder();
        $this->useTheDoctrineQueue();
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$server, $env]) {
            unset($_SERVER[$name], $_ENV[$name]);

            if (null !== $server) {
                $_SERVER[$name] = $server;
            }

            if (null !== $env) {
                $_ENV[$name] = $env;
            }
        }

        $this->restoreTheConfiguredQueue();
        new Filesystem()->remove($this->folder);
        $this->remote->remove();
        parent::tearDown();
        $this->containers->restoreTheSharedCache();
    }

    private static function compiledContainers(): CompiledContainers
    {
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'labelled-share');
    }

    // The build job's output, bundled as docker/job/build.sh does, with a passed check, because the scripted runner serves one folder to both jobs.
    private function scriptTheBuilder(): void
    {
        $job = $this->folder.'/job';
        new Process(['git', 'clone', '--quiet', $this->remote->path, $job])->mustRun();
        new Process(['git', 'checkout', '--quiet', '-b', 'intakt/issue-2'], $job)->mustRun();
        $files = new Filesystem();
        $files->dumpFile($job.'/src.php', "<?php\n");
        new Process(['git', 'add', 'src.php'], $job)->mustRun();
        new Process(['git', ...self::IDENTITY, 'commit', '--quiet', '-m', 'feat(widgets): add the thing'], $job)->mustRun();
        new Process(['git', 'bundle', 'create', '--quiet', $this->folder.'/output/'.RunBuildJob::BUNDLE, 'intakt/issue-2', '^origin/main'], $job)->mustRun();
        $files->dumpFile($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT, "feat(widgets): add the thing\n\nAdds the thing.\n");
        $files->dumpFile($this->folder.'/output/'.RunCheckJob::RESULT, "passed\n");
        $files->dumpFile($this->folder.'/output/'.RunCheckJob::LOG, "ok\n");
        $files->remove($job);
    }

    private function install(string $recording, string $watchExtra): void
    {
        $projects = "projects:\n    alpha:\n        watch: { repository: repos/alpha, base: main, task: Review the pull request., github: acme/alpha".$watchExtra." }\n        review_job: { image: intakt-job/alpha:review }\n        tiers:\n            strong: { provider: claude_code, model: claude-opus-5-5 }\n            standard: { provider: claude_code, model: claude-sonnet-5-5 }\n            light: { provider: claude_code, model: claude-haiku-5-5 }\n        build: { tier: standard }\n";
        new Filesystem()->dumpFile($this->folder.'/intakt.yaml', $projects);
        $fixtures = dirname(__DIR__, 4).'/Plugin/GitHubWorkSource/Fixtures/';
        $this->setVariables([
            'INTAKT_CONFIG' => $this->folder.'/intakt.yaml',
            'BUILD_RECORDING' => $fixtures.$recording,
            'REWORK_RECORDING' => $fixtures.'no_ci_runs.json',
            'BUILD_JOB_OUTPUT' => $this->folder.'/output',
            'CLAUDE_CODE_OAUTH_TOKEN' => 'placeholder',
            LocalRemoteKernel::REPOSITORY_VARIABLE => $this->remote->path,
        ]);
        // Keyed by the project file's text alone, because its path changes per test and the container is built from the text.
        $this->containers->useFor([$projects]);
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        $this->async()->setup();
        self::getContainer()->set(SigningKey::class, new SigningKey($this->folder.'/keys/signing_key', new Filesystem(), new GuardedRun()));
        self::getContainer()->set(Mirrors::class, new Mirrors($this->folder.'/mirrors'));
        self::getContainer()->get('event_dispatcher')->addListener(WorkerMessageHandledEvent::class, function (WorkerMessageHandledEvent $event): void {
            $this->handled[] = array_last(explode('\\', $event->getEnvelope()->getMessage()::class));
        });
    }

    /**
     * @param array<string, string> $variables
     */
    private function setVariables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $this->saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null];
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    /**
     * @param array<string, string> $arguments
     */
    private function console(string $name, array $arguments): string
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find($name));
        $tester->execute($arguments);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->transcript[] = '$ bin/console '.implode(' ', [$name, ...array_values($arguments)])."\n".rtrim($tester->getDisplay());

        return $tester->getDisplay();
    }

    // One message per run of the worker, because a worker waits for ever on an empty queue.
    private function workTheQueue(): void
    {
        for ($messages = 0; $this->async()->getMessageCount() > 0; ++$messages) {
            self::assertLessThan(self::MESSAGES_AT_MOST, $messages, 'The queue never ran empty.');
            $worker = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('messenger:consume'));
            $worker->execute(['receivers' => ['async'], '--limit' => 1, '--time-limit' => 30]);
        }
    }

    private function keepTheEvidence(string $label): void
    {
        $folder = getenv(self::EVIDENCE_VARIABLE);
        if (!is_string($folder) || '' === $folder) {
            return;
        }

        $this->console('intakt:ledger:events', []);
        $report = [
            ...$this->transcript,
            'messages the queue worker handled: '.implode(', ', $this->handled),
            'lane_task (issue => state): '.json_encode($this->places(), JSON_THROW_ON_ERROR),
            'build_slot: '.json_encode($this->slots(), JSON_THROW_ON_ERROR),
            'build_start rows: '.json_encode($this->connection()->fetchAllAssociative('SELECT project, slot FROM build_start'), JSON_THROW_ON_ERROR),
            'branches on the remote: '.str_replace("\n", ', ', $this->onTheRemote('for-each-ref', '--format=%(refname:short)', 'refs/heads')),
        ];
        new Filesystem()->dumpFile($folder.'/labelled-share-'.$label.'.txt', implode("\n\n", $report)."\n");
    }

    /**
     * @return list<string|null>
     */
    private function recordedSteps(string $field): array
    {
        return array_map(static fn (RecordedEvent $row): ?string => PayloadFields::of($row)->text($field), [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]);
    }

    private function ledger(): Ledger
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return $ledger;
    }

    private function numberOfStarts(): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM build_start');
        self::assertIsNumeric($count);

        return (int) $count;
    }

    /**
     * @return array<int, mixed>
     */
    private function places(): array
    {
        $places = [];
        foreach ($this->connection()->fetchAllKeyValue('SELECT task, state FROM lane_task ORDER BY task') as $task => $state) {
            $places[(int) $task] = $state;
        }

        return $places;
    }

    /**
     * @return list<array{number: int, task: mixed}>
     */
    private function slots(): array
    {
        return array_map(static function (array $row): array {
            self::assertIsNumeric($row['number']);

            return ['number' => (int) $row['number'], 'task' => $row['task']];
        }, $this->connection()->fetchAllAssociative('SELECT number, task FROM build_slot ORDER BY number'));
    }

    private function onTheRemote(string ...$arguments): string
    {
        return trim(new Process(['git', ...array_values($arguments)], $this->remote->path)->mustRun()->getOutput());
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
