<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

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

// The whole command on the container, its SQLite ledger, the scripted job runner and a local git remote the local git forge lists, so the wiring an install runs takes a sent-back head to a new head on the same pull request; the signing key and the mirrors are this test's own, so it writes nothing under the project's var folder.
#[Group('persistence')]
#[CoversClass(ReworkPullRequestCommand::class)]
#[CoversClass(BuildTask::class)]
#[UsesClass(LocalOpenChanges::class)]
#[UsesClass(ScriptedJobRunner::class)]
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

        $rows = array_values(array_filter(array_map(static fn (RecordedEvent $recorded): PayloadFields => PayloadFields::of($recorded), [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]), static fn (PayloadFields $fields): bool => 'run-1' !== $fields->text('run')));
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push'], array_map(static fn (PayloadFields $fields): ?string => $fields->text('step'), $rows));
        self::assertSame(['feat/10', $this->onTheRemote('rev-parse', 'feat/10'), null], [$rows[6]->text('branch'), $rows[6]->text('head'), $rows[6]->text('next')]);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)]);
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

    public static function tearDownAfterClass(): void
    {
        self::compiledContainers()->remove();
        parent::tearDownAfterClass();
    }

    private static function compiledContainers(): CompiledContainers
    {
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'rework-push');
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

    // A commit on top of the sent-back head, bundled against main as docker/job/build.sh bundles it, and a passed check, because the scripted runner serves one folder to the build job and the check job alike.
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

    // Shaped as PushRecords records the first build's opening and BuildRun its pull request step, with a hosted address, because the local opener writes `project:branch` ids, which have no number.
    private function opened(): void
    {
        $opening = ['project' => 'acme', 'branch' => 'feat/10', 'head' => $this->sentBack, 'change' => self::CHANGE, 'opening' => 'created'];
        $step = ['project' => 'acme', 'task' => '42', 'run' => 'run-1', 'step' => 'pull_request', 'outcome' => 'passed', 'change' => self::CHANGE];
        self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode($opening, JSON_THROW_ON_ERROR)))->succeeded());
        self::assertTrue($this->ledger()->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($step, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function rework(): CommandTester
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find('intakt:build:rework'));
        $tester->execute(['project' => 'acme', 'number' => '10', '--remote' => $this->remote->path, '--directory' => $this->folder.'/clone', '--image' => 'intakt-job-acme:1']);

        return $tester;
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
