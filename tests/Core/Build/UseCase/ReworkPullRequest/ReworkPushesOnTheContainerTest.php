<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkPullRequestCommand;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\LocalOpenChanges;
use Intakt\Tests\Core\Build\ScriptedJobRunner;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\CompiledContainers;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// The whole command on the container with SQLite, the scripted runner and a local git remote, so the real wiring takes a sent-back head to a new head; key and mirrors are the test's own, so nothing goes under var.
#[Group('persistence')]
#[CoversClass(ReworkPullRequestCommand::class)]
#[CoversClass(BuildTask::class)]
#[UsesClass(LocalOpenChanges::class)]
#[UsesClass(ScriptedJobRunner::class)]
#[UsesClass(PullRequestHead::class)]
final class ReworkPushesOnTheContainerTest extends KernelTestCase
{
    private const string CHANGE = 'https://github.com/acme/widgets/pull/10';
    private const array IDENTITY = ['-c', 'user.name=Builder', '-c', 'user.email=builder@example.com'];

    // The build's tier on Claude Code, because a build job runs only there; no `github` entry, so the local remote is the project's remote.
    private const string PROJECTS = "projects:\n    acme:\n        tiers:\n            strong: { provider: claude_code, model: claude-opus-5-5 }\n            standard: { provider: claude_code, model: claude-sonnet-5-5 }\n            light: { provider: claude_code, model: claude-haiku-5-5 }\n        build: { tier: standard }\n";

    /** @var array<string, array{mixed, mixed}> */
    private array $saved = [];

    private CompiledContainers $containers;

    private string $folder;

    private TemporaryRepository $remote;

    private string $sentBack;

    public function testASentBackHeadGetsANewSignedHeadOnTheSameBranchAndNoSecondPullRequest(): void
    {
        $tester = $this->rework();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringStartsWith("rework accepted: run 1 of 3\n", $tester->getDisplay());
        self::assertStringEndsWith("pre_push_check passed\npush passed\nrework pushed: the new head is on feat/10, the branch of pull request 10\n", $tester->getDisplay());
        self::assertSame($this->sentBack, $this->onTheRemote('rev-parse', 'feat/10^'));
        self::assertStringContainsString("\ngpgsig ", $this->onTheRemote('cat-file', 'commit', 'feat/10'));
        self::assertSame([self::CHANGE], array_map(static fn (RecordedEvent $recorded): ?string => PayloadFields::of($recorded)->text('change'), [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]));
    }

    public function testTheReworkRecordsItsStepsEndingAtThePushOfTheNewHead(): void
    {
        $this->rework();

        $rows = array_values(array_filter(array_map(PayloadFields::of(...), [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]), static fn (PayloadFields $fields): bool => 'run-1' !== $fields->text('run')));
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push'], array_map(static fn (PayloadFields $fields): ?string => $fields->text('step'), $rows));
        self::assertSame(['feat/10', $this->onTheRemote('rev-parse', 'feat/10'), null], [$rows[6]->text('branch'), $rows[6]->text('head'), $rows[6]->text('next')]);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)]);
    }

    public function testAReworkQuestionNamesThePullRequestAndHeadUntilALaterReworkBuilds(): void
    {
        $files = new Filesystem();
        $files->rename($this->folder.'/output/'.RunBuildJob::BUNDLE, $this->folder.'/'.RunBuildJob::BUNDLE);
        $files->dumpFile($this->folder.'/output/'.RunBuildJob::QUESTION, '{"question":"Keep the old flag?","choices":["keep it","drop it"],"recommendation":"drop it"}');

        $asked = $this->rework('first-clone');
        $parked = $this->parkedQuestions()->of('acme', 42)?->pullRequestHead;
        $files->remove($this->folder.'/output/'.RunBuildJob::QUESTION);
        $files->rename($this->folder.'/'.RunBuildJob::BUNDLE, $this->folder.'/output/'.RunBuildJob::BUNDLE);
        $built = $this->rework('second-clone');

        self::assertStringEndsWith("build_job asked: the task is parked until its question is answered\n", $asked->getDisplay());
        self::assertEquals(new PullRequestHead(new ChangeId(self::CHANGE), new CommitId($this->sentBack)), $parked);
        self::assertSame(Command::SUCCESS, $built->getStatusCode(), $built->getDisplay());
        self::assertNull($this->parkedQuestions()->of('acme', 42));
    }

    public static function tearDownAfterClass(): void
    {
        self::compiledContainers()->remove();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-rework-push-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir([$this->folder.'/output', $this->folder.'/keys']);
        new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'orchestrator', '-f', $this->folder.'/keys/signing_key'])->mustRun();
        $this->remote = new TemporaryRepository();
        $this->remote->commitFile('a.txt', 'one');
        $this->remote->checkoutNewBranch('feat/10');
        $this->sentBack = $this->remote->commitSignedWith($this->folder.'/keys/signing_key', 'Build task 42');
        $this->remote->checkout('main');
        $this->scriptTheJobs();
        $files->dumpFile($this->folder.'/ci-runs.json', json_encode([$this->sentBack => [['name' => 'ci', 'change' => self::CHANGE, 'state' => 'failed', 'created_at' => '2026-12-01T10:00:00+00:00']]], JSON_THROW_ON_ERROR));

        $files->dumpFile($this->folder.'/intakt.yaml', self::PROJECTS);

        $this->setVariables(['REWORK_RECORDING' => $this->folder.'/ci-runs.json', 'REWORK_THREAD' => dirname(__DIR__, 2).'/Fixtures/rework-thread.json', 'BUILD_RECORDING' => dirname(__DIR__, 2).'/Fixtures/rework-issues.json', 'BUILD_JOB_OUTPUT' => $this->folder.'/output', 'CLAUDE_CODE_OAUTH_TOKEN' => 'placeholder', 'INTAKT_CONFIG' => $this->folder.'/intakt.yaml']);
        self::ensureKernelShutdown();
        $this->containers = self::compiledContainers();
        // Keyed by the project file's text alone, because its path changes per test and the container is built from the text.
        $this->containers->useFor([self::PROJECTS]);
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        self::getContainer()->set(SigningKey::class, new SigningKey($this->folder.'/keys/signing_key', new Filesystem(), new GuardedRun()));
        self::getContainer()->set(Mirrors::class, new Mirrors($this->folder.'/mirrors'));
        $this->opened();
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

        new Filesystem()->remove($this->folder);
        $this->remote->remove();
        parent::tearDown();
        $this->containers->restoreTheSharedCache();
    }

    private static function compiledContainers(): CompiledContainers
    {
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'rework-push');
    }

    // A commit on the sent-back head, bundled as docker/job/build.sh does, and a passed check, because the scripted runner serves one folder to both jobs.
    private function scriptTheJobs(): void
    {
        $job = $this->folder.'/job';
        new Process(['git', 'clone', '--quiet', '--branch', 'feat/10', $this->remote->path, $job])->mustRun();
        $files = new Filesystem();
        $files->dumpFile($job.'/b.txt', 'two');
        new Process(['git', 'add', 'b.txt'], $job)->mustRun();
        new Process(['git', ...self::IDENTITY, 'commit', '--quiet', '-m', 'Rework task 42'], $job)->mustRun();
        new Process(['git', 'bundle', 'create', '--quiet', $this->folder.'/output/'.RunBuildJob::BUNDLE, 'feat/10', '^origin/main'], $job)->mustRun();
        $files->dumpFile($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT, "feat(widgets): add the thing\n\nAdds the thing.\n");
        $files->dumpFile($this->folder.'/output/'.RunCheckJob::RESULT, "passed\n");
        $files->dumpFile($this->folder.'/output/'.RunCheckJob::LOG, "ok\n");
        $files->remove($job);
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

    // Shaped as PushRecords and BuildRun record a first build's opening, with a hosted address, because local ids (`project:branch`) have no number.
    private function opened(): void
    {
        $opening = ['project' => 'acme', 'branch' => 'feat/10', 'head' => $this->sentBack, 'change' => self::CHANGE, 'opening' => 'created'];
        $step = ['project' => 'acme', 'task' => '42', 'run' => 'run-1', 'step' => 'pull_request', 'outcome' => 'passed', 'change' => self::CHANGE];
        self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode($opening, JSON_THROW_ON_ERROR)))->succeeded());
        self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($step, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function rework(string $clone = 'clone'): CommandTester
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find('intakt:build:rework'));
        $tester->execute(['project' => 'acme', 'number' => '10', '--remote' => $this->remote->path, '--directory' => $this->folder.'/'.$clone, '--image' => 'intakt-job-acme:1']);

        return $tester;
    }

    private function parkedQuestions(): ParkedQuestions
    {
        $questions = self::getContainer()->get(ParkedQuestions::class);
        self::assertInstanceOf(ParkedQuestions::class, $questions);

        return $questions;
    }

    private function onTheRemote(string ...$arguments): string
    {
        return trim(new Process(['git', ...array_values($arguments)], $this->remote->path)->mustRun()->getOutput());
    }

    private function ledger(): Ledger
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return $ledger;
    }
}
