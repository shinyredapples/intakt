<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\UseCase\BuildTask\BuildChangeSize;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskCommand;
use Intakt\Core\Build\UseCase\BuildTask\FileBuildRemainder;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\LocalChangeOpening;
use Intakt\Tests\Core\Build\RecordedIssues;
use Intakt\Tests\Core\Build\ScriptedJobRunner;
use Intakt\Tests\Core\Build\UseCase\SizeTask\FiledParts;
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

// The whole command on the container with SQLite, a scripted builder, a local git remote and the local forge double, so the real wiring measures the head the build hands back; key and mirrors are the test's own, so nothing goes under var.
#[Group('persistence')]
#[CoversClass(BuildTaskCommand::class)]
#[CoversClass(HandBackCheck::class)]
#[CoversClass(BuildChangeSize::class)]
#[CoversClass(FileBuildRemainder::class)]
#[UsesClass(LocalChangeOpening::class)]
#[UsesClass(RecordedIssues::class)]
#[UsesClass(ScriptedJobRunner::class)]
final class BuildSizeOnSqliteTest extends KernelTestCase
{
    private const string BRANCH = 'feat/42';
    private const array IDENTITY = ['-c', 'user.name=Builder', '-c', 'user.email=builder@example.com'];

    // The build's tier on Claude Code, because a build job runs only there; no `github` entry, so the local remote is the project's remote.
    private const string PROJECTS = "projects:\n    acme:\n        tiers:\n            strong: { provider: claude_code, model: claude-opus-5-5 }\n            standard: { provider: claude_code, model: claude-sonnet-5-5 }\n            light: { provider: claude_code, model: claude-haiku-5-5 }\n        build: { tier: standard }\n";

    /** @var array<string, array{mixed, mixed}> */
    private array $saved = [];

    private CompiledContainers $containers;

    private string $folder;

    private TemporaryRepository $remote;

    public function testABuildOneCharacterAboveTheTargetFailsTheHandBackCheckWithoutAPushOrAPullRequest(): void
    {
        $this->scriptTheBuilder(119882);

        $tester = $this->build();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("build_job passed\n", $tester->getDisplay());
        self::assertStringContainsString('hand_back_check failed: the change is 120001 characters of diff against main, above the build size target of 120000, so nothing is pushed', $this->oneLine($tester->getDisplay()));
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check'], $this->recordedSteps('step'));
        self::assertSame(['failed', 'failed_checks'], [array_last($this->recordedSteps('outcome')), array_last($this->recordedSteps('cause'))]);
        self::assertSame('', $this->onTheRemote('branch', '--list', self::BRANCH));
        self::assertSame([[], []], [[...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)], [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]]);
    }

    public function testABuildOfExactlyTheTargetPassesEveryStepAndOpensOnePullRequest(): void
    {
        $this->scriptTheBuilder(119881);

        $tester = $this->build();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request'], $this->recordedSteps('step'));
        self::assertSame(array_fill(0, 8, 'passed'), $this->recordedSteps('outcome'));
        self::assertSame(str_repeat('a', 119881)."\n", $this->onTheRemote('show', self::BRANCH.':src.php')."\n");
        self::assertSame($this->onTheRemote('rev-parse', 'main'), $this->onTheRemote('rev-parse', self::BRANCH.'^'));
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]);
    }

    public function testAChangeThatWouldCrossTheTargetIsFinishedSmallerAndItsRemainderIsFiledAsOneReadyIssue(): void
    {
        $this->assertTheForcedCheckoutIsAboveTheTarget(119882);
        $this->scriptTheBuilder(1000, '{"title":"Add the export screen","body":"Build the export screen. Done when it lists every row."}');

        $tester = $this->build();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check', 'push', 'pull_request'], $this->recordedSteps('step'));
        self::assertSame(str_repeat('a', 1000)."\n", $this->onTheRemote('show', self::BRANCH.':src.php')."\n");
        self::assertSame([], array_filter(explode("\n", $this->onTheRemote('ls-tree', '-r', '--name-only', self::BRANCH)), static fn (string $path): bool => !in_array($path, ['a.txt', 'src.php'], true)));
        $filed = $this->filedParts()->filed;
        self::assertCount(1, $filed);
        self::assertSame(['Add the export screen', ['ready']], [$filed[0]['title'], $filed[0]['labels']]);
        self::assertStringContainsString('Done when it lists every row.', $filed[0]['body']);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)]);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]);
    }

    public function testAnOversizedHeadWithARemainderIsStillStoppedAndFilesNothing(): void
    {
        $this->scriptTheBuilder(119882, '{"title":"Add the export screen","body":"Build it."}');

        $tester = $this->build();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(['task', 'mirror', 'clone', 'build_job', 'hand_back_check'], $this->recordedSteps('step'));
        self::assertSame([], $this->filedParts()->filed);
        self::assertSame('', $this->onTheRemote('branch', '--list', self::BRANCH));
        self::assertSame([[], []], [[...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)], [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]]);
    }

    public function testASecretInTheRemainderAloneFilesNoIssueAndPushesNothing(): void
    {
        // Built at run time and random, so the repository holds no key the secrets gates would find.
        $this->scriptTheBuilder(1000, '{"title":"Add the export screen","body":"Use the key sk_live_'.bin2hex(random_bytes(12)).'"}');

        $tester = $this->build();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('hand_back_check failed: the secret scan finds a secret in the title or body of the remainder', $this->oneLine($tester->getDisplay()));
        self::assertSame([], $this->filedParts()->filed);
        self::assertSame('', $this->onTheRemote('branch', '--list', self::BRANCH));
        self::assertSame([[], []], [[...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)], [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]]);
    }

    public function testALostCreateAnswerStopsBeforeThePushAndTheRetryFilesTheRemainderOnceAndOpensOnePullRequest(): void
    {
        $this->scriptTheBuilder(1000, '{"title":"Add the export screen","body":"Build it."}');
        $this->filedParts()->answerLostFor = 1;

        $first = $this->build();
        $second = $this->build('retry');

        self::assertSame(Command::FAILURE, $first->getStatusCode());
        self::assertStringContainsString('the remainder was not filed as a follow-up issue, so nothing is pushed', $this->oneLine($first->getDisplay()));
        self::assertSame(Command::SUCCESS, $second->getStatusCode(), $second->getDisplay());
        self::assertCount(1, $this->filedParts()->filed);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)]);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)]);
    }

    public static function tearDownAfterClass(): void
    {
        self::compiledContainers()->remove();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-build-size-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir([$this->folder.'/output', $this->folder.'/keys']);
        new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'orchestrator', '-f', $this->folder.'/keys/signing_key'])->mustRun();
        $this->remote = new TemporaryRepository();
        $this->remote->commitFile('a.txt', 'one');
        $files->dumpFile($this->folder.'/intakt.yaml', self::PROJECTS);

        $this->setVariables(['BUILD_RECORDING' => dirname(__DIR__, 2).'/Fixtures/rework-issues.json', 'BUILD_JOB_OUTPUT' => $this->folder.'/output', 'CLAUDE_CODE_OAUTH_TOKEN' => 'placeholder', 'INTAKT_CONFIG' => $this->folder.'/intakt.yaml']);
        self::ensureKernelShutdown();
        $this->containers = self::compiledContainers();
        // Keyed by the project file's text alone, because its path changes per test and the container is built from the text.
        $this->containers->useFor([self::PROJECTS]);
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
        self::getContainer()->set(SigningKey::class, new SigningKey($this->folder.'/keys/signing_key', new Filesystem(), new GuardedRun()));
        self::getContainer()->set(Mirrors::class, new Mirrors($this->folder.'/mirrors'));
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
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'build-size');
    }

    // One commit of a file of that many characters plus its line end on the task's branch, bundled as docker/job/build.sh does, and a passed check, because the scripted runner serves one folder to both jobs.
    private function scriptTheBuilder(int $characters, ?string $remainder = null): void
    {
        $job = $this->folder.'/job';
        new Process(['git', 'clone', '--quiet', $this->remote->path, $job])->mustRun();
        new Process(['git', 'checkout', '--quiet', '-b', self::BRANCH], $job)->mustRun();
        $files = new Filesystem();
        $files->dumpFile($job.'/src.php', str_repeat('a', $characters)."\n");
        new Process(['git', 'add', 'src.php'], $job)->mustRun();
        new Process(['git', ...self::IDENTITY, 'commit', '--quiet', '-m', 'feat: build task 42'], $job)->mustRun();
        new Process(['git', 'bundle', 'create', '--quiet', $this->folder.'/output/'.RunBuildJob::BUNDLE, self::BRANCH, '^origin/main'], $job)->mustRun();
        $files->dumpFile($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT, "feat(widgets): add the thing\n\nAdds the thing.\n");
        if (null !== $remainder) {
            $files->dumpFile($this->folder.'/output/'.RunBuildJob::REMAINDER, $remainder);
        }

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

    private function build(string $clone = 'clone'): CommandTester
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find('intakt:build:task'));
        $tester->execute(['project' => 'acme', 'issue' => '42', '--remote' => $this->remote->path, '--branch' => self::BRANCH, '--directory' => $this->folder.'/'.$clone, '--image' => 'intakt-job-acme:1']);

        return $tester;
    }

    // The console wraps an error block, so its words are read with every run of spaces, line ends and block margins made one space.
    private function oneLine(string $display): string
    {
        return (string) preg_replace('/[\s\[\]!]+(?:ERROR)?\s*/', ' ', $display);
    }

    /**
     * @return list<string|null>
     */
    private function recordedSteps(string $field): array
    {
        return array_map(static fn (RecordedEvent $row): ?string => PayloadFields::of($row)->text($field), [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]);
    }

    // The oversized change the builder met before it cut the work, written as an uncommitted file and measured by the script the builder runs, so the fixture is above the target by the loop's own measure.
    private function assertTheForcedCheckoutIsAboveTheTarget(int $characters): void
    {
        $job = $this->folder.'/forced';
        new Process(['git', 'clone', '--quiet', $this->remote->path, $job])->mustRun();
        new Filesystem()->dumpFile($job.'/src.php', str_repeat('a', $characters)."\n");
        $measure = new Process(['sh', dirname(__DIR__, 5).'/docker/job/precheck.sh', 'size', '120000'], $job, ['INTAKT_BUILD_MAIN' => 'origin/main']);
        $measure->run();

        self::assertSame(1, $measure->getExitCode(), $measure->getOutput().$measure->getErrorOutput());
        self::assertSame("review size: 120001 characters against main (code 120001, prose 0), above the target of 120000\n", $measure->getOutput());
        new Filesystem()->remove($job);
    }

    private function filedParts(): FiledParts
    {
        $parts = self::getContainer()->get(FiledParts::class);
        self::assertInstanceOf(FiledParts::class, $parts);

        return $parts;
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
