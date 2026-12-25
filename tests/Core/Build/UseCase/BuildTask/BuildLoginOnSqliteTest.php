<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\UseCase\BuildTask\AskedQuestion;
use Intakt\Core\Build\UseCase\BuildTask\BuildTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskCommand;
use Intakt\Core\Build\UseCase\BuildTask\HandBackCheck;
use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildLoginFile;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\LocalChangeOpening;
use Intakt\Tests\Core\Build\RecordedIssues;
use Intakt\Tests\Core\Build\ScriptedCliJobRunner;
use Intakt\Tests\Core\Build\ScriptedJobRunner;
use Intakt\Tests\Core\Build\UseCase\SizeTask\FiledParts;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\CompiledContainers;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

// The whole command with SQLite and the real build script, so the login is followed to the CLI and back through the checks.
#[Group('persistence')]
#[CoversClass(BuildTaskCommand::class)]
#[CoversClass(BuildTask::class)]
#[CoversClass(AskedQuestion::class)]
#[CoversClass(RunBuildJob::class)]
#[CoversClass(BuildLoginFile::class)]
#[CoversClass(HandBackCheck::class)]
#[CoversClass(HandBackFile::class)]
#[UsesClass(LocalChangeOpening::class)]
#[UsesClass(RecordedIssues::class)]
#[UsesClass(ScriptedJobRunner::class)]
#[UsesClass(ScriptedCliJobRunner::class)]
final class BuildLoginOnSqliteTest extends KernelTestCase
{
    private const string BRANCH = 'feat/42';

    // No known shape, so only the comparison can find it, never the secret scan.
    private const string LOGIN = 'dummy build login for a scripted cli';

    // Beside the login, so a job that got more would show one.
    private const array OTHER_CREDENTIALS = ['ANTHROPIC_API_KEY' => 'PLANT-api-key', 'GITHUB_APP_PRIVATE_KEY' => 'PLANT-forge-key'];

    private const string PROJECTS = "projects:\n    acme:\n        tiers:\n            strong: { provider: claude_code, model: claude-opus-5-5 }\n            standard: { provider: claude_code, model: claude-sonnet-5-5 }\n            light: { provider: claude_code, model: claude-haiku-5-5 }\n        build: { tier: standard }\n";

    /** @var array<string, array{mixed, mixed}> */
    private array $saved = [];

    private CompiledContainers $containers;

    private string $folder;

    private TemporaryRepository $remote;

    public function testTheBuildJobGetsTheSubscriptionLoginAsItsOnlyCredentialAndTheCliSignsInWithIt(): void
    {
        $this->scriptTheCli('commit "feat: build task 42"', 'text "Adds the thing."');

        $tester = $this->build();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $job = $this->given('job.json');
        self::assertStringContainsString('"/input/clone",', $job);
        self::assertSame(['login', 'precheck.sh', 'prompt.md'], $this->receivedFiles());
        self::assertSame(self::LOGIN, $this->given('received/login'));
        self::assertStringContainsString("\nCLAUDE_CODE_OAUTH_TOKEN=".self::LOGIN."\n", "\n".$this->given('session-environment'));
        self::assertStringNotContainsString(self::LOGIN, $job.$this->given('received/prompt.md').$this->given('session-arguments'));
        foreach ([...array_values(self::OTHER_CREDENTIALS), 'PRIVATE KEY'] as $other) {
            self::assertStringNotContainsString($other, $job.$this->given('received/prompt.md').$this->given('session-environment').$this->given('session-arguments'));
        }
    }

    public function testALoginInACommitMessageIsRedactedInTheHeadThatIsPushed(): void
    {
        $this->scriptTheCli('commit "feat: build with $CLAUDE_CODE_OAUTH_TOKEN"', 'text "Adds the thing."');

        $tester = $this->build();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('feat: build with '.Redaction::MARKER, $this->onTheRemote('log', '-1', '--format=%s', self::BRANCH));
    }

    #[TestWith(['printf "%s\n" "$CLAUDE_CODE_OAUTH_TOKEN" > notes.txt; commit "feat: build task 42"; text "Adds the thing."', 'a file or file name the bundle adds holds the value of a credential mounted into the build job'], 'in a file')]
    #[TestWith(['commit "feat: build task 42"; text "Signed in with $CLAUDE_CODE_OAUTH_TOKEN."', 'the pull request text holds the value of a credential mounted into the build job'], 'in the pull request text')]
    #[TestWith(['commit "feat: build task 42"; text "Adds the thing."; printf "{\"title\":\"Add the export\",\"body\":\"Use %s\"}" "$CLAUDE_CODE_OAUTH_TOKEN" > REMAINDER.json', 'the title or body of the remainder holds the value of a credential mounted into the build job'], 'in the remainder')]
    public function testALoginInReturnedMaterialFailsTheHandBackCheckAndNothingIsPublished(string $session, string $reason): void
    {
        $this->scriptTheCli($session);

        $tester = $this->build();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('hand_back_check failed: '.$reason, $this->oneLine($tester->getDisplay()));
        self::assertSame('', $this->onTheRemote('branch', '--list', self::BRANCH));
        self::assertSame([[], [], []], [[...$this->ledger()->readOfKind(LedgerEventKind::BranchPushed)], [...$this->ledger()->readOfKind(LedgerEventKind::ChangeOpened)], $this->filedParts()->filed]);
        self::assertSame(['hand_back_check', 'failed_checks'], [array_last($this->recordedSteps('step')), array_last($this->recordedSteps('cause'))]);
        self::assertStringNotContainsString(self::LOGIN, $tester->getDisplay().implode("\n", $this->recordedPayloads()));
    }

    #[TestWith(['{"question":"Is %s the login?","choices":["yes","no"],"recommendation":"no"}'], 'in the question')]
    #[TestWith(['{"question":"Which login?","choices":["none","use %1$s"],"recommendation":"none"}'], 'in a choice')]
    #[TestWith(['{"question":"Which login?","choices":["none","use %1$s"],"recommendation":"use %1$s"}'], 'in the recommendation')]
    #[TestWith(['{"question":"Is \\u0064ummy build login for a scripted cli the login?","choices":["yes","no"],"recommendation":"no"}'], 'escaped in the JSON')]
    public function testALoginInAHandedBackQuestionFailsTheBuildJobStepAndParksNothing(string $question): void
    {
        $this->scriptTheCli("cat > QUESTION.json <<'JSON'\n".sprintf($question, self::LOGIN)."\nJSON");

        $tester = $this->build();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('build_job failed: the question holds the value of a credential mounted into the build job', $this->oneLine($tester->getDisplay()));
        self::assertSame(['build_job', 'failed'], [array_last($this->recordedSteps('step')), array_last($this->recordedSteps('outcome'))]);
        self::assertSame([[], 0], [[...$this->ledger()->readOfKind(LedgerEventKind::TaskParked)], $this->parkedTasks()]);
        self::assertStringNotContainsString(self::LOGIN, $tester->getDisplay().implode("\n", $this->recordedPayloads()));
    }

    public function testAQuestionWithoutTheLoginParksTheTaskOfAJobThatHeldOne(): void
    {
        $this->scriptTheCli("cat > QUESTION.json <<'JSON'\n".'{"question":"Keep the build login page?","choices":["yes","no"],"recommendation":"no"}'."\nJSON");

        $tester = $this->build();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame(self::LOGIN, $this->given('received/login'));
        self::assertSame(['asked', 1], [array_last($this->recordedSteps('outcome')), $this->parkedTasks()]);
    }

    #[TestWith(['%s/none'], 'without a CLI')]
    #[TestWith(['%s/cli:1'], 'with a colon')]
    #[TestWith(['%s/crlf'], 'unusable interpreter')]
    #[TestWith(['../../../../../../../../..%s/cli'], 'relative')]
    public function testAFolderThatCouldStartAnInstalledCliIsRefused(string $cli): void
    {
        $this->scriptTheCli();
        new Filesystem()->mirror($this->folder.'/cli', $this->folder.'/cli:1');
        new Filesystem()->dumpFile($this->folder.'/crlf/claude', "#!/bin/sh\r\n");
        new Filesystem()->chmod($this->folder.'/crlf/claude', 0o755);
        $this->setVariables(['BUILD_JOB_CLI' => sprintf($cli, $this->folder)]);
        $this->expectExceptionObject(new LogicException('BUILD_JOB_CLI names no usable claude.'));

        $this->build();
    }

    public static function tearDownAfterClass(): void
    {
        self::compiledContainers()->remove();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-build-login-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir([$this->folder.'/output', $this->folder.'/keys', $this->folder.'/cli']);
        new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'orchestrator', '-f', $this->folder.'/keys/signing_key'])->mustRun();
        $this->remote = new TemporaryRepository();
        $this->remote->commitFile('a.txt', 'one');
        $files->dumpFile($this->folder.'/intakt.yaml', self::PROJECTS);
        // The check job's output only, because the build job's comes from its script.
        $files->dumpFile($this->folder.'/output/'.RunCheckJob::RESULT, "passed\n");
        $files->dumpFile($this->folder.'/output/'.RunCheckJob::LOG, "ok\n");

        $this->setVariables(['BUILD_RECORDING' => dirname(__DIR__, 2).'/Fixtures/rework-issues.json', 'BUILD_JOB_OUTPUT' => $this->folder.'/output', 'BUILD_JOB_CLI' => $this->folder.'/cli', 'CLAUDE_CODE_OAUTH_TOKEN' => self::LOGIN, 'INTAKT_CONFIG' => $this->folder.'/intakt.yaml', ...self::OTHER_CREDENTIALS]);
        self::ensureKernelShutdown();
        $this->containers = self::compiledContainers();
        // Keyed by the project file's text, because its path changes per test.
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
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'build-login');
    }

    // Keeps what the CLI was started with, because the job's work folder is gone after the build.
    private function scriptTheCli(string ...$session): void
    {
        $cli = $this->folder.'/cli';
        $script = <<<SH
            #!/bin/sh
            env > '{$cli}/session-environment'
            printf '%s\n' "\$*" > '{$cli}/session-arguments'
            commit() { printf 'two' > b.txt; git add -A && git commit --quiet -m "\$1"; }
            text() { printf 'feat(widgets): add the thing\n\n%s\n' "\$1" > PR.md; }

            SH;
        new Filesystem()->dumpFile($cli.'/claude', $script.implode("\n", $session)."\n");
        new Filesystem()->chmod($cli.'/claude', 0o755);
    }

    /**
     * @param array<string, string> $variables
     */
    private function setVariables(array $variables): void
    {
        foreach ($variables as $name => $value) {
            $this->saved[$name] ??= [$_SERVER[$name] ?? null, $_ENV[$name] ?? null];
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    private function build(): CommandTester
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find('intakt:build:task'));
        $tester->execute(['project' => 'acme', 'issue' => '42', '--remote' => $this->remote->path, '--branch' => self::BRANCH, '--directory' => $this->folder.'/clone', '--image' => 'intakt-job-acme:1']);

        return $tester;
    }

    private function given(string $file): string
    {
        return new Filesystem()->readFile($this->folder.'/cli/'.$file);
    }

    /**
     * @return list<string>
     */
    private function receivedFiles(): array
    {
        return array_map(basename(...), array_keys(iterator_to_array(new Finder()->files()->in($this->folder.'/cli/received')->sortByName())));
    }

    private function onTheRemote(string ...$arguments): string
    {
        return trim(new Process(['git', ...array_values($arguments)], $this->remote->path)->mustRun()->getOutput());
    }

    // The console wraps an error block, so spaces, line ends and margins are read as one space.
    private function oneLine(string $display): string
    {
        return (string) preg_replace('/[\s\[\]!]+(?:ERROR)?\s*/', ' ', $display);
    }

    private function ledger(): Ledger
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return $ledger;
    }

    private function parkedTasks(): int
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $connection = $registry->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $count = $connection->fetchOne('SELECT COUNT(*) FROM build_parked_task');

        return is_numeric($count) ? (int) $count : self::fail('The parked tasks cannot be counted.');
    }

    private function filedParts(): FiledParts
    {
        $parts = self::getContainer()->get(FiledParts::class);
        self::assertInstanceOf(FiledParts::class, $parts);

        return $parts;
    }

    /**
     * @return list<string|null>
     */
    private function recordedSteps(string $field): array
    {
        return array_map(static fn (RecordedEvent $row): ?string => PayloadFields::of($row)->text($field), [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]);
    }

    /**
     * @return list<string>
     */
    private function recordedPayloads(): array
    {
        return array_map(static fn (RecordedEvent $row): string => $row->event->payload, [...$this->ledger()->readOfKind(LedgerEventKind::BuildStepEnded)]);
    }
}
