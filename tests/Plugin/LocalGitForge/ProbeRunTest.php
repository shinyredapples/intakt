<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Closure;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeRan;
use Intakt\Core\Review\Contract\ProbeState;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FileContent;
use Intakt\Plugin\Forge\Contract\FileNotFoundAtHead;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\ChunkedRun;
use Intakt\Plugin\LocalGitForge\Infrastructure\CommitSnapshots;
use Intakt\Plugin\LocalGitForge\Infrastructure\ComposerInstall;
use Intakt\Plugin\LocalGitForge\Infrastructure\ExportRemoval;
use Intakt\Plugin\LocalGitForge\Infrastructure\InstallEnd;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\ProbeSandbox;
use Intakt\Plugin\LocalGitForge\Infrastructure\SandboxErrors;
use Intakt\Plugin\LocalGitForge\Infrastructure\SandboxStep;
use Intakt\Plugin\LocalGitForge\Infrastructure\WorkerDescriptors;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\ProbeRun;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\RunProbeHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\Infrastructure\ReviewProbesTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;

#[CoversClass(ProbeRun::class)]
#[CoversClass(RunProbeHandler::class)]
#[CoversClass(CommitSnapshots::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(Redaction::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(ChunkedRun::class)]
#[UsesClass(ExportRemoval::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ComposerInstall::class)]
#[UsesClass(FileContent::class)]
#[UsesClass(FileNotFoundAtHead::class)]
#[UsesClass(ForgeReadFailed::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(LocalGitForge::class)]
#[UsesClass(LocalRepository::class)]
#[UsesClass(NameStatusParser::class)]
#[UsesClass(JobProbes::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeCanary::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
#[UsesClass(ProbeRan::class)]
#[UsesClass(RunProbe::class)]
#[UsesClass(ProbeSandbox::class)]
#[UsesClass(SandboxErrors::class)]
#[UsesClass(SandboxStep::class)]
#[UsesClass(WorkerDescriptors::class)]
final class ProbeRunTest extends TestCase
{
    use BuildsLockedDeepTrees;
    use SkipsWithoutProbeSandbox;

    // A stand-in that keeps the contract of bin/probe (output, then the exit code line), so a test needs no namespaces and can tell main's bin/probe from the head's.
    private const string PROBE_HARNESS = <<<'PHP_WRAP'
    <?php
    passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg($argv[1]), $code);
    echo "exit code: {$code}\n";
    exit($code);
    PHP_WRAP;

    // Runs the command as bin/instance does, because the test is of bin/probe; a data address answers the canary.
    private const string READY_INSTANCE = <<<'PHP_WRAP'
    <?php
    file_put_contents('php://fd/3', "{\"status\":\"ready\"}\n");
    putenv('INTAKT_INSTANCE_URL=data:,');
    passthru(implode(' ', array_map(escapeshellarg(...), array_slice($argv, 2))), $code);
    exit($code);
    PHP_WRAP;

    // The real bin/probe with stand-in namespace tools, because CI's profile refuses a nested namespace.
    private const string REAL_PROBE = <<<'PHP_WRAP'
    <?php
    @mkdir(__DIR__.'/tools');
    file_put_contents(__DIR__.'/tools/unshare', "#!/bin/sh\nwhile [ \"\$1\" != sh ]; do shift; done\nexec \"\$@\"\n");
    file_put_contents(__DIR__.'/tools/ip', "#!/bin/sh\n");
    chmod(__DIR__.'/tools/unshare', 0o755);
    chmod(__DIR__.'/tools/ip', 0o755);
    putenv('PATH='.__DIR__.'/tools:'.getenv('PATH'));
    passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/real-probe').' '.escapeshellarg($argv[1]), $code);
    exit($code);
    PHP_WRAP;

    // It loads the bootstrap first and writes its JUnit log only after the tests ran, because PHPUnit does so.
    private const string TEST_RUNNER = <<<'PHP_WRAP'
    <?php
    echo in_array('--version', $argv, true) ? 'checked by running' : '';
    require $argv[array_search('--bootstrap', $argv, true) + 1];
    file_put_contents($argv[array_search('--log-junit', $argv, true) + 1], '<testsuites><testsuite name="" tests="1" skipped="'.(int) defined('SKIPPED').'">');
    echo "F\n";
    exit(1);
    PHP_WRAP;

    private const string PACKAGE = 'vendor/phpunit/phpunit/phpunit';

    private TemporaryRepository $repository;
    private CommitId $main;

    public function testAProbeRunsThroughBinProbeAndAnswersItsOutputAndExitCode(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\necho \"the cart keeps its discount\\n\";\nexit(3);\n");

        self::assertSame(ProbeState::Ran, $outcome->state);
        self::assertSame(3, $outcome->exitCode);
        self::assertSame("the cart keeps its discount\nexit code: 3\n", $outcome->output);
    }

    // Harness lines count only right before bin/probe's last line and with the kill's exit, because a probe can print them anywhere; charged either way.
    #[TestWith(["the command ran longer than 60 seconds and was killed\n", 124, ProbeState::TimedOut])]
    #[TestWith(["the instance did not become ready: no status reported\n", 1, ProbeState::PathBroken])]
    #[TestWith(["the command ran longer than 60 seconds and was killed\n", 1, ProbeState::Ran])]
    #[TestWith(["the instance did not become ready: no status reported\nFailed asserting that 3 is identical to 2.\n", 1, ProbeState::Ran])]
    #[TestWith(["Failed asserting that 3 is identical to 2.\n", 1, ProbeState::Ran])]
    #[TestWith(["...the command ran longer than 60 seconds and was killed\n", 124, ProbeState::TimedOut])]
    #[TestWith(["loading...the instance did not become ready: no status reported\n", 1, ProbeState::PathBroken])]
    #[TestWith(["cannot start the offline instance\n", 1, ProbeState::PathBroken])]
    #[TestWith(["PHPUnit ran no test (its bootstrap failed, or the file holds no test)\n", 1, ProbeState::PathBroken])]
    #[TestWith(['..F', 1, ProbeState::Ran])]
    #[TestWith(["the command ran longer than 60 seconds and was killed\na child's line in the cleanup\n", 124, ProbeState::TimedOut])]
    #[TestWith(["it exits with the kill's code itself\n", 124, ProbeState::TimedOut])]
    public function testOnlyAProbeTheHarnessRanToItsEndIsARun(string $printed, int $exit, ProbeState $state): void
    {
        self::assertStringContainsString("'the command ran longer than '", (string) file_get_contents(__DIR__.'/../../../bin/instance'));
        self::assertStringContainsString("'the instance did not become ready: '", (string) file_get_contents(__DIR__.'/../../../bin/probe'));
        self::assertStringContainsString('"cannot start the offline instance\n"', (string) file_get_contents(__DIR__.'/../../../bin/probe'));
        self::assertStringContainsString("'PHPUnit ran no test'", (string) file_get_contents(__DIR__.'/../../../bin/probe'));
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, sprintf("<?php\nusleep(100000);\nfwrite(STDERR, %s);\nexit(%d);\n", var_export($printed, true), $exit));

        self::assertSame($state, $outcome->state);
        self::assertGreaterThanOrEqual(0.1, $outcome->seconds);
    }

    // The cut falls in the secret's first byte, whose bytes before it go along unshown, so the redaction finds it whole.
    #[TestWith(['opaqueheldvalue0123456789'])]
    #[TestWith([ReviewProbesTest::PEM])]
    public function testASecretTheTailIsCutInIsRedactedWhole(string $secret): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, '<?php echo base64_decode('.var_export(base64_encode(str_pad($secret."\n", 8180, 'a')), true).');')->redactedBy(static fn (string $text): string => new Redaction()->redact($text, $secret));

        self::assertStringStartsWith('...'.Redaction::MARKER."\naaa", $outcome->output);
        self::assertStringNotContainsString(substr($secret, intdiv(strlen($secret), 2), 8), $outcome->output);
    }

    // The cut's marker only before printed text, because "..." would make a blank run evidence.
    #[TestWith([8180, ' ', false])]
    #[TestWith([8180, '.', true])]
    #[TestWith([3, '.', true])]
    public function testOnlyPrintedTextMakesALongRunEvidence(int $length, string $printed, bool $evidence): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, sprintf('<?php echo str_repeat(%s, %d);', var_export($printed, true), $length));

        self::assertSame([ProbeState::Ran, $evidence], [$outcome->state, new ProbeRan(new ProbeFile('CartProbe.php', '<?php'), $outcome)->showsTheHead()]);
    }

    // A stand-in instance, because only bin/probe tells a runner that never started from a failing test.
    /**
     * @param array<string, string> $files
     */
    #[TestWith([['tests/bootstrap.php' => '<?php', self::PACKAGE => '<?php'], false])]
    #[TestWith([['tests/bootstrap.php' => '<?php', self::PACKAGE => self::TEST_RUNNER], false, true])]
    #[TestWith([['tests/bootstrap.php' => '<?php', 'vendor/bin/phpunit' => self::TEST_RUNNER], false])]
    #[TestWith([['vendor/bin/phpunit' => self::TEST_RUNNER, self::PACKAGE => '<?php'], false])]
    #[TestWith([['tests/bootstrap.php' => '<?php throw new RuntimeException("no database");', 'vendor/bin/phpunit' => self::TEST_RUNNER, self::PACKAGE => '<?php'], false])]
    #[TestWith([['tests/bootstrap.php' => '<?php', 'vendor/bin/phpunit' => self::TEST_RUNNER, self::PACKAGE => '<?php'], true])]
    #[TestWith([['tests/bootstrap.php' => '<?php const SKIPPED = 1;', 'vendor/bin/phpunit' => self::TEST_RUNNER, self::PACKAGE => '<?php'], false])]
    public function testATestWhoseRunnerCannotStartAfterAPassingCanaryIsChargedButShowsNothing(array $files, bool $ran, bool $linkedProxy = false): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('bin/instance', self::READY_INSTANCE);
        $this->main = new CommitId($this->repository->commitFile('bin/probe', self::REAL_PROBE));
        $this->repository->checkoutNewBranch('runner');
        $head = $this->repository->commitFile('bin/real-probe', (string) file_get_contents(__DIR__.'/../../../bin/probe'));
        foreach ($files as $path => $content) {
            $head = $this->repository->commitFile($path, $content);
        }
        if ($linkedProxy) {
            mkdir($this->repository->path.'/vendor/bin');
            symlink('../phpunit/phpunit/phpunit', $this->repository->path.'/vendor/bin/phpunit');
            $head = $this->repository->commitFile('src/Feature.php', '<?php');
        }
        $probes = new JobProbes();
        $probe = new ProbeFile('CartTest.php', '<?php');

        $canary = new ProbeRun()->of(new RunProbe($this->at($head), $this->main, ProbeCanary::file(), ProbeBudget::forOneReview()));
        $outcome = new ProbeRun()->of(new RunProbe($this->at($head), $this->main, $probe, ProbeBudget::forOneReview()));
        $run = $probes->keepRun(new ProbeRan($probe, $outcome));

        self::assertNull(ProbeCanary::failureOf($canary));
        self::assertSame([$ran ? ProbeState::Ran : ProbeState::PathBroken, $ran], [$outcome->state, $probes->shownBy($run) instanceof ProbeRan], $outcome->output);
        self::assertGreaterThan(0.0, $outcome->seconds);
        self::assertStringNotContainsString('checked by running', $outcome->output);
        self::assertSame(9, $probes->budget()->runs);
    }

    // Whole for a canary, because it has no job to end before; a caller's limit loses what the export took.
    #[TestWith([null, 600])]
    #[TestWith([900, 600])]
    #[TestWith([100, 95])]
    public function testTheInstallLosesOnlyWhatACallersLimitLostBeforeIt(?int $within, int $install): void
    {
        self::assertSame($install, ProbeRun::installSecondsOf($within, 5));
    }

    public function testTheProbeRunsWithMainsBinProbeRatherThanTheHeadsOwn(): void
    {
        $head = $this->repository->commitFile('bin/probe', "<?php\necho \"the head's own probe path\\n\";\n");

        $outcome = $this->probeAt($head, "<?php\necho \"probed\\n\";\n");

        self::assertSame("probed\nexit code: 0\n", $outcome->output);
    }

    public function testNothingAProbeWritesReachesTheBranchOrTheRepository(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $this->probeAt($head, "<?php\nfile_put_contents('written-by-probe', 'x');\nfile_put_contents(__DIR__.'/Another.php', 'x');\n");

        self::assertSame($head, trim($this->repository->log('-1', '--format=%H')));
        self::assertFileDoesNotExist($this->repository->path.'/written-by-probe');
        self::assertFileDoesNotExist($this->repository->path.'/tests/Probe/Another.php');
        self::assertCount(1, $this->repository->worktrees());
    }

    public function testAProbeCannotWriteIntoTheLiveRepositoryOrItsGitMetadata(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $repository = var_export($this->repository->path, true);

        $outcome = $this->probeAt($head, "<?php\n@file_put_contents({$repository}.'/written-by-probe', 'x');\n@file_put_contents({$repository}.'/.git/hooks/post-checkout', 'x');\necho is_dir({$repository}.'/.git') ? 'repository visible' : 'repository hidden', \"\\n\";\n");

        self::assertSame("repository hidden\nexit code: 0\n", $outcome->output);
        self::assertFileDoesNotExist($this->repository->path.'/written-by-probe');
        self::assertFileDoesNotExist($this->repository->path.'/.git/hooks/post-checkout');
    }

    // The stand-in harness cuts no network itself, so only the sandbox's own network namespace can make this fail at once: without a route the kernel refuses the address instead of letting it time out.
    public function testAProbeRunsWithoutNetworkAndAnswersWithinItsBudget(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\n\$socket = @stream_socket_client('tcp://192.0.2.1:80', \$code, \$error, 5);\necho false === \$socket ? \$error : 'connected', \"\\n\";\n");

        self::assertSame(ProbeState::Ran, $outcome->state);
        self::assertSame("Network is unreachable\nexit code: 0\n", $outcome->output);
        self::assertLessThan(ProbeBudget::forOneReview()->seconds, $outcome->seconds);
    }

    // A network namespace leaves a socket bound to a path reachable, so the probe must find /run covered by the sandbox's own empty folder, not the host's runtime folder with its service sockets.
    public function testAProbeFindsTheRuntimeFolderCoveredByTheSandbox(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\n\$found = 'not mounted';\nforeach ((array) file('/proc/self/mounts') as \$line) { \$fields = explode(' ', (string) \$line); if ('/run' === (\$fields[1] ?? '')) { \$found = \$fields[0].' '.\$fields[2]; } }\necho \$found, \"\\n\";\n");

        self::assertSame("intakt-hidden tmpfs\nexit code: 0\n", $outcome->output);
    }

    // The namespace's root may unmount what the sandbox mounted itself unless its capabilities are gone, and then the cover over the repository is lifted.
    public function testAProbeCannotUnmountTheCoverOverTheLiveRepository(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $repository = var_export($this->repository->path, true);

        $outcome = $this->probeAt($head, "<?php\nexec('umount '.escapeshellarg({$repository}).' 2>/dev/null', \$out, \$code);\necho 0 === \$code ? 'unmounted' : 'still covered', \"\\n\";\n@file_put_contents({$repository}.'/written-after-umount', 'x');\n");

        self::assertSame("still covered\nexit code: 0\n", $outcome->output);
        self::assertFileDoesNotExist($this->repository->path.'/written-after-umount');
    }

    public function testAProbeRunsInACopyWithoutGitAndItsGitCommandsLeaveTheRepositoryUnchanged(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $before = $this->gitMetadata();

        $outcome = $this->probeAt($head, "<?php\n\$root = dirname(__DIR__, 2);\necho file_exists(\$root.'/.git') ? 'has .git' : 'no .git', \"\\n\";\nexec('git update-ref refs/heads/written-by-probe HEAD 2>&1; git config probe.written yes 2>&1; git tag written-by-probe 2>&1');\n@mkdir(\$root.'/.git/hooks', 0777, true);\nfile_put_contents(\$root.'/.git/hooks/post-checkout', 'x');\nfile_put_contents(\$root.'/.git/config', '[core]');\n");

        self::assertStringStartsWith("no .git\n", $outcome->output);
        self::assertSame($before, $this->gitMetadata());
    }

    public function testAProbeCannotReadTheHomeOfTheBootingInstall(): void
    {
        $home = $this->repository->path.'-install-home';
        new Filesystem()->dumpFile($home.'/.config/token', 'synthetic-install-token');
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $previous = getenv('HOME');
        putenv('HOME='.$home);

        try {
            $outcome = $this->probeAt($head, "<?php\necho @file_get_contents(".var_export($home.'/.config/token', true).") ?: 'no token', \"\\n\";\n");
        } finally {
            putenv(false === $previous ? 'HOME' : 'HOME='.$previous);
            new Filesystem()->remove($home);
        }

        self::assertSame("no token\nexit code: 0\n", $outcome->output);
    }

    // Where the install holds the logins of its review jobs: its variables and, for Codex, the job's input file under its own folder; the probe names what it finds, so a miss that only came from a search that never ran shows too.
    public function testAProbeOfAReviewReadsNeitherTheClaudeCodeNorTheCodexLoginOfTheInstall(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $login = dirname(__DIR__, 3).'/var/prompts/login-'.bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($login, '{"tokens":{"access_token":"synthetic-codex-login"}}');
        $previous = getenv('CLAUDE_CODE_OAUTH_TOKEN');
        putenv('CLAUDE_CODE_OAUTH_TOKEN=synthetic-claude-code-login');

        try {
            $outcome = $this->probeAt($head, "<?php\n\$places = ['own environment' => implode(\"\\n\", getenv()), 'login file' => (string) @file_get_contents(".var_export($login, true).")];\nforeach ((array) glob('/proc/[0-9]*/{environ,cmdline}', GLOB_BRACE) as \$file) { \$places[\$file] = (string) @file_get_contents((string) \$file); }\necho [] === preg_grep('~/proc/[0-9]+/environ~', array_keys(array_filter(\$places))) ? 'no process searched' : 'searched', \"\\n\";\nforeach (\$places as \$place => \$held) { if (1 === preg_match('/synthetic-(claude-code|codex)-logi[n]/', \$held)) { echo \$place, \"\\n\"; } }\n");
        } finally {
            putenv(false === $previous ? 'CLAUDE_CODE_OAUTH_TOKEN' : 'CLAUDE_CODE_OAUTH_TOKEN='.$previous);
            new Filesystem()->remove($login);
        }

        self::assertSame("searched\nexit code: 0\n", $outcome->output);
    }

    // Looked for by a word on the child's command line, because the sandbox covers every folder the test could read a marker from, while its processes stay visible from outside its PID namespace.
    public function testAProbeThatPassesItsLimitLeavesNoProcessOfItsRunBehind(): void
    {
        $token = 'intakt-deadline-'.bin2hex(random_bytes(8));
        $this->repository->checkout('main');
        $this->main = new CommitId($this->repository->commitFile('bin/probe', "<?php\n\$child = proc_open([PHP_BINARY, \$argv[1]], [], \$pipes);\nexit(proc_close(\$child));\n"));
        $this->repository->checkoutNewBranch('deadline');
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Deadline.php', '<?php exec(escapeshellarg(PHP_BINARY)." -r \'sleep(30);\' '.$token.'");'), new ProbeBudget(1, 2)));

        self::assertSame(ProbeState::TimedOut, $outcome->state);
        self::assertSame([], $this->processesNamed($token));
    }

    public function testAHeadWhoseTestsFolderIsALinkCannotMakeTheProbeWriteOutsideItsSnapshot(): void
    {
        $outside = $this->repository->path.'-outside';
        new Filesystem()->mkdir($outside.'/Probe');
        symlink($outside, $this->repository->path.'/tests');
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\necho 'ran';\n");
        new Filesystem()->remove($outside);

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('The commit has a tests/Probe that is not a plain folder, so the probe cannot be placed in it.', $outcome->output);
    }

    public function testAHeadWhoseBinFolderIsALinkCannotMakeTheHarnessWriteOutsideItsSnapshot(): void
    {
        $outside = $this->repository->path.'-outside';
        new Filesystem()->mkdir($outside);
        $this->repository->removeFile('bin/probe');
        $this->repository->removeFile('bin/instance');
        rmdir($this->repository->path.'/bin');
        symlink($outside, $this->repository->path.'/bin');
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\necho 'ran';\n");
        $written = file_exists($outside.'/probe');
        new Filesystem()->remove($outside);

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertFalse($written);
    }

    public function testASandboxThatCannotStartIsABrokenProbePathAndRunsNothing(): void
    {
        $tools = $this->repository->path.'-tools';
        new Filesystem()->dumpFile($tools.'/unshare', "#!/bin/sh\necho 'unshare: write failed /proc/self/uid_map: Operation not permitted' >&2\nexit 1\n");
        new Filesystem()->chmod($tools.'/unshare', 0o755);
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $previous = (string) getenv('PATH');
        putenv('PATH='.$tools.':'.$previous);

        try {
            $outcome = $this->probeAt($head, "<?php\necho 'ran';\n");
        } finally {
            putenv('PATH='.$previous);
            new Filesystem()->remove($tools);
        }

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('composer could not run: the probe sandbox could not start: unshare: write failed /proc/self/uid_map: Operation not permitted', $outcome->output);
    }

    // The install's step sees the shared package cache read-only, so a Composer plugin of the commit cannot change packages that later installs reuse; the step here writes as such a plugin would, from inside the install's sandbox.
    public function testTheInstallsSandboxCannotWriteIntoTheSharedPackageCache(): void
    {
        $cache = $this->repository->path.'-cache';
        new Filesystem()->mkdir($cache);
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot, $snapshot.'-home']);
        $previous = getenv('COMPOSER_CACHE_DIR');
        putenv('COMPOSER_CACHE_DIR='.$cache);

        $output = '';

        try {
            $sandbox = new CommitSnapshots()->sandboxOf($snapshot, []);
            $errors = new SandboxErrors(8196);
            $exitCode = new CommitSnapshots()->finished(new CommitSnapshots()->stepIn($sandbox, ['sh', '-c', 'touch "$COMPOSER_CACHE_DIR/written-by-plugin" 2>/dev/null; echo "$COMPOSER_CACHE_READ_ONLY"'], 30), $errors, $this->collectingInto($output));
        } finally {
            putenv(false === $previous ? 'COMPOSER_CACHE_DIR' : 'COMPOSER_CACHE_DIR='.$previous);
        }

        $written = is_file($cache.'/written-by-plugin');
        new Filesystem()->remove([$cache, $snapshot, $snapshot.'-home']);

        self::assertNotNull($exitCode);
        self::assertTrue($errors->started());
        self::assertSame("1\n", $output);
        self::assertFalse($written);
    }

    // A cache folder that does not exist yet is not bound back read-only, so the install must not get its path either: a Composer plugin of the commit could otherwise create the shared cache there for later installs to reuse.
    public function testTheInstallDoesNotGetACacheFolderThatDoesNotExist(): void
    {
        $cache = $this->repository->path.'-absent-cache';
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot, $snapshot.'-home']);
        $previous = getenv('COMPOSER_CACHE_DIR');
        putenv('COMPOSER_CACHE_DIR='.$cache);

        $output = '';

        try {
            $sandbox = new CommitSnapshots()->sandboxOf($snapshot, []);
            $errors = new SandboxErrors(8196);
            $exitCode = new CommitSnapshots()->finished(new CommitSnapshots()->stepIn($sandbox, ['sh', '-c', 'if [ -n "${COMPOSER_CACHE_DIR+set}" ]; then mkdir -p "$COMPOSER_CACHE_DIR"; echo set; else echo unset; fi'], 30), $errors, $this->collectingInto($output));
        } finally {
            putenv(false === $previous ? 'COMPOSER_CACHE_DIR' : 'COMPOSER_CACHE_DIR='.$previous);
        }

        $created = file_exists($cache);
        new Filesystem()->remove([$cache, $snapshot, $snapshot.'-home']);

        self::assertNotNull($exitCode);
        self::assertTrue($errors->started());
        self::assertSame("unset\n", $output);
        self::assertFalse($created);
    }

    // A cache folder that holds a hidden folder (here the cache is the live repository's parent) is not bound back, because the bind would show the hidden folder's real contents again; the install falls back to the scratch home's cache.
    public function testTheInstallDoesNotGetACacheFolderThatHoldsAHiddenFolder(): void
    {
        $cache = dirname($this->repository->path);
        new Filesystem()->dumpFile($this->repository->path.'/marker', 'secret');
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot, $snapshot.'-home']);
        $marker = escapeshellarg($this->repository->path.'/marker');
        $previous = getenv('COMPOSER_CACHE_DIR');
        putenv('COMPOSER_CACHE_DIR='.$cache.'/');

        $output = '';

        try {
            $sandbox = new CommitSnapshots()->sandboxOf($snapshot, [$this->repository->path]);
            $errors = new SandboxErrors(8196);
            $exitCode = new CommitSnapshots()->finished(new CommitSnapshots()->stepIn($sandbox, ['sh', '-c', 'if [ -e '.$marker.' ]; then echo visible; else echo hidden; fi; echo "${COMPOSER_CACHE_DIR-unset}"'], 30), $errors, $this->collectingInto($output));
        } finally {
            putenv(false === $previous ? 'COMPOSER_CACHE_DIR' : 'COMPOSER_CACHE_DIR='.$previous);
        }

        new Filesystem()->remove([$this->repository->path.'/marker', $snapshot, $snapshot.'-home']);

        self::assertNotNull($exitCode);
        self::assertTrue($errors->started());
        self::assertSame("hidden\nunset\n", $output);
    }

    // A cache and a snapshot reached through links that point into a hidden folder: the links dangle once the folder is covered, so the setup binds both back at their resolved paths and hands the install the resolved cache path.
    public function testACacheAndSnapshotLinkedIntoAHiddenFolderStillStartTheInstall(): void
    {
        $covered = $this->repository->path.'-covered';
        $filesystem = new Filesystem();
        $filesystem->dumpFile($covered.'/packages/package.zip', 'package');
        $filesystem->mkdir($covered.'/snapshot');
        $cacheLink = $this->repository->path.'-cache-link';
        $snapshotLink = $this->repository->path.'-snapshot-link';
        $filesystem->symlink($covered.'/packages', $cacheLink);
        $filesystem->symlink($covered.'/snapshot', $snapshotLink);
        $filesystem->mkdir($snapshotLink.'-home');
        $resolvedCache = (string) realpath($covered.'/packages');
        $previous = getenv('COMPOSER_CACHE_DIR');
        putenv('COMPOSER_CACHE_DIR='.$cacheLink);

        $output = '';

        try {
            $sandbox = new CommitSnapshots()->sandboxOf($snapshotLink, [$covered]);
            $errors = new SandboxErrors(8196);
            $exitCode = new CommitSnapshots()->finished(new CommitSnapshots()->stepIn($sandbox, ['sh', '-c', 'echo "$COMPOSER_CACHE_DIR"; cat "$COMPOSER_CACHE_DIR/package.zip"; echo; pwd -P'], 30), $errors, $this->collectingInto($output));
        } finally {
            putenv(false === $previous ? 'COMPOSER_CACHE_DIR' : 'COMPOSER_CACHE_DIR='.$previous);
        }

        $resolvedSnapshot = (string) realpath($covered.'/snapshot');
        $filesystem->remove([$cacheLink, $snapshotLink, $snapshotLink.'-home', $covered]);

        self::assertNotNull($exitCode);
        self::assertTrue($errors->started(), $errors->output());
        self::assertSame($resolvedCache."\npackage\n".$resolvedSnapshot."\n", $output);
    }

    // A relative cache path names a folder in each project, not a shared cache, and the setup would look it up again from the export, where the commit's own folder of that name would stand in for the cache.
    public function testTheInstallDoesNotTakeARelativeCachePathAsTheSharedCache(): void
    {
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot.'/local-packages', $snapshot.'-home']);
        $previous = getenv('COMPOSER_CACHE_DIR');
        putenv('COMPOSER_CACHE_DIR=local-packages');

        $output = '';

        try {
            $sandbox = new CommitSnapshots()->sandboxOf($snapshot, []);
            $errors = new SandboxErrors(8196);
            $exitCode = new CommitSnapshots()->finished(new CommitSnapshots()->stepIn($sandbox, ['sh', '-c', 'echo "${COMPOSER_CACHE_DIR-unset} ${COMPOSER_CACHE_READ_ONLY-writable}"'], 30), $errors, $this->collectingInto($output));
        } finally {
            putenv(false === $previous ? 'COMPOSER_CACHE_DIR' : 'COMPOSER_CACHE_DIR='.$previous);
        }

        new Filesystem()->remove([$snapshot, $snapshot.'-home']);

        self::assertNotNull($exitCode);
        self::assertTrue($errors->started(), $errors->output());
        self::assertSame("unset writable\n", $output);
    }

    // A cache path that does not resolve reaches the setup as no operand at all, because as one it could read as the setup's own end of the hidden folders.
    #[TestWith(['--'])]
    #[TestWith(['/does-not-exist/--'])]
    public function testACacheThatDoesNotResolveStillRunsTheProbe(string $cache): void
    {
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot, $snapshot.'-home']);
        $previous = getenv('COMPOSER_CACHE_DIR');
        putenv('COMPOSER_CACHE_DIR='.$cache);

        $output = '';

        try {
            $errors = new SandboxErrors(8196);
            $exitCode = new CommitSnapshots()->finished(new CommitSnapshots()->offlineStepIn(new CommitSnapshots()->sandboxOf($snapshot, []), ['echo', 'probe ran'], 30), $errors, $this->collectingInto($output));
        } finally {
            putenv(false === $previous ? 'COMPOSER_CACHE_DIR' : 'COMPOSER_CACHE_DIR='.$previous);
            new Filesystem()->remove([$snapshot, $snapshot.'-home']);
        }

        self::assertNotNull($exitCode);
        self::assertTrue($errors->started(), $errors->output());
        self::assertSame(0, $exitCode, $errors->output());
        self::assertSame("probe ran\n", $output);
    }

    public function testAProbeCannotSeeOrWriteIntoTheSharedPackageCache(): void
    {
        $cache = $this->repository->path.'-cache';
        new Filesystem()->dumpFile($cache.'/package.zip', 'package');
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $folder = var_export($cache, true);
        $previous = getenv('COMPOSER_CACHE_DIR');
        putenv('COMPOSER_CACHE_DIR='.$cache);

        try {
            $outcome = $this->probeAt($head, "<?php\n@file_put_contents({$folder}.'/package.zip', 'changed');\n@file_put_contents({$folder}.'/written-by-probe', 'x');\necho is_file({$folder}.'/package.zip') ? 'cache visible' : 'cache hidden', \"\\n\";\n");
        } finally {
            putenv(false === $previous ? 'COMPOSER_CACHE_DIR' : 'COMPOSER_CACHE_DIR='.$previous);
        }

        $files = (array) scandir($cache);
        $package = file_get_contents($cache.'/package.zip');
        new Filesystem()->remove($cache);

        self::assertSame("cache hidden\nexit code: 0\n", $outcome->output);
        self::assertSame(['.', '..', 'package.zip'], $files);
        self::assertSame('package', $package);
    }

    // A sibling folder, because the temp folder holds other reviews' snapshots and exports beside this one.
    public function testAProbeCannotWriteIntoAnotherFolderOfTheTempFolder(): void
    {
        $sibling = sys_get_temp_dir().'/intakt-review-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($sibling);
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $folder = var_export($sibling, true);

        $outcome = $this->probeAt($head, "<?php\n@file_put_contents({$folder}.'/written-by-probe', 'x');\necho is_dir({$folder}) ? 'sibling visible' : 'sibling hidden', \"\\n\";\n");

        $files = (array) scandir($sibling);
        new Filesystem()->remove($sibling);

        self::assertSame("sibling hidden\nexit code: 0\n", $outcome->output);
        self::assertSame(['.', '..'], $files);
    }

    // A binary file's content read names only its size, so two different lock files of the same size must still count as different.
    public function testADifferentBinaryLockFileOfTheSameSizeIsTheHeadsOwn(): void
    {
        $this->repository->checkout('main');
        $this->main = new CommitId($this->repository->commitFile('composer.lock', "A\0"));
        $this->repository->checkoutNewBranch('binary-lock');
        $head = $this->repository->commitFile('composer.lock', "B\0");

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::HeadLockFailed, $outcome->state);
    }

    // A linked manifest's blob is the path it points to, so it stays the same while the file there changes; the head's failed install is then the head's own.
    public function testAHeadWhoseLinkedManifestPointsAtAChangedFileIsTheHeadsOwn(): void
    {
        $this->repository->checkout('main');
        $this->repository->removeFile('composer.json');
        symlink('manifest.json', $this->repository->path.'/composer.json');
        $this->main = new CommitId($this->repository->commitFile('manifest.json', '{"name": "intakt-test/probe"}'));
        $this->repository->checkoutNewBranch('linked-manifest');
        $head = $this->repository->commitFile('manifest.json', '{"name": ');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::HeadLockFailed, $outcome->state);
    }

    // A folder at the lock file's path is no lock file, so beside a harness without one it is the head's own, not the same missing lock.
    public function testAHeadWithALockFileFolderIsTheHeadsOwnBesideAHarnessWithoutALockFile(): void
    {
        $head = $this->repository->commitFile('composer.lock/fixture', 'not a lock file');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::HeadLockFailed, $outcome->state);
    }

    // A linked folder is checked before the install, so it is a broken path whatever the install would have said about the lock.
    public function testAHeadWithALinkedTestsFolderAndABrokenManifestIsABrokenPath(): void
    {
        symlink('missing', $this->repository->path.'/tests');
        $head = $this->repository->commitFile('composer.json', '{"name":');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('The commit has a tests/Probe that is not a plain folder, so the probe cannot be placed in it.', $outcome->output);
    }

    #[TestWith([0])]
    #[TestWith([8192])]
    public function testAProbeThatPrintsBinaryDataAnswersOutputThatEncodesAsJson(int $before): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $printed = (0 === $before ? 'start' : str_repeat('a', $before))."\xffend";

        $outcome = $this->probeAt($head, '<?php echo base64_decode('.var_export(base64_encode($printed), true).');');

        self::assertSame(ProbeState::Ran, $outcome->state);
        self::assertNotFalse(json_encode($outcome->output));
        self::assertStringContainsString('end', $outcome->output);
    }

    // The commit's own .gitattributes must not change the export, because git archive would leave out an export-ignore file (the lock file the install is judged by) and rewrite an export-subst one.
    public function testTheExportKeepsEveryCommittedFileWithItsCommittedBytesWhateverItsAttributesSay(): void
    {
        $this->repository->commitFile('fixture.txt', "fixture\n");
        $this->repository->commitFile('subst.txt', "\$Format:%H\$\n");
        $head = $this->repository->commitFile('.gitattributes', "fixture.txt export-ignore\nsubst.txt export-subst\n");

        $outcome = $this->probeAt($head, "<?php\n\$root = dirname(__DIR__, 2);\necho is_file(\$root.'/fixture.txt') ? 'fixture kept' : 'fixture left out', \"\\n\";\necho file_get_contents(\$root.'/subst.txt');\n");

        self::assertSame("fixture kept\n\$Format:%H\$\nexit code: 0\n", $outcome->output);
    }

    public function testASandboxWhoseCapabilityDropFailsHasNotStarted(): void
    {
        $tools = $this->repository->path.'-tools';
        new Filesystem()->dumpFile($tools.'/setpriv', "#!/bin/sh\necho 'setpriv: setresuid failed: Operation not permitted' >&2\nexit 1\n");
        new Filesystem()->chmod($tools.'/setpriv', 0o755);
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot, $snapshot.'-home']);
        $previous = (string) getenv('PATH');
        putenv('PATH='.$tools.':'.$previous);

        $output = '';

        try {
            $errors = new SandboxErrors(8196);
            $exitCode = new CommitSnapshots()->finished(new CommitSnapshots()->offlineStepIn(new CommitSnapshots()->sandboxOf($snapshot, []), ['echo', 'ran'], 30), $errors, $this->collectingInto($output));
        } finally {
            putenv('PATH='.$previous);
            new Filesystem()->remove([$tools, $snapshot, $snapshot.'-home']);
        }

        self::assertNotNull($exitCode);
        self::assertFalse($errors->started());
        self::assertSame('setpriv: setresuid failed: Operation not permitted', $errors->output());
        self::assertSame('', $output);
    }

    // The process starts in the export, so a relative PATH entry would find the commit's own unshare before the real one.
    public function testACommitsOwnUnshareDoesNotRunThroughARelativePathEntry(): void
    {
        $marker = $this->repository->path.'-ran';
        $this->repository->commitFile('unshare', "#!/bin/sh\ntouch ".escapeshellarg($marker)."\nexit 1\n");
        $head = $this->repository->makeExecutable('unshare');
        $previous = (string) getenv('PATH');
        putenv('PATH=.:'.$previous);

        try {
            $outcome = $this->probeAt($head, "<?php\necho 'ran';\n");
        } finally {
            putenv('PATH='.$previous);
        }

        $ran = file_exists($marker);
        new Filesystem()->remove($marker);

        self::assertFalse($ran);
        self::assertSame("ranexit code: 0\n", $outcome->output);
    }

    // Because Process's own lookup used the system's default path when PATH was unset, and the boot step runs through the same lookup.
    public function testAStandardToolIsFoundWithPathUnset(): void
    {
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot, $snapshot.'-home']);
        $previous = (string) getenv('PATH');
        putenv('PATH');
        $output = '';

        try {
            $errors = new SandboxErrors(8196);
            $exitCode = new CommitSnapshots()->finished(new CommitSnapshots()->offlineStepIn(new CommitSnapshots()->sandboxOf($snapshot, []), ['sh', '-c', 'echo found'], 30), $errors, $this->collectingInto($output));
        } finally {
            putenv('PATH='.$previous);
            new Filesystem()->remove([$snapshot, $snapshot.'-home']);
        }

        self::assertNotNull($exitCode);
        self::assertTrue($errors->started(), $errors->output());
        self::assertSame(0, $exitCode, $errors->output());
        self::assertSame("found\n", $output);
    }

    // Without network the proxy does nothing for the probe, so its URL, and any credentials in it, must not reach the commit's code.
    public function testAProbeDoesNotSeeTheInstallsProxyVariables(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $names = ['HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy'];
        $previous = array_combine($names, array_map(getenv(...), $names));

        foreach ($names as $name) {
            putenv($name.'=http://user:secret@proxy.invalid:3128');
        }

        try {
            $outcome = $this->probeAt($head, "<?php\nforeach (getenv() as \$name => \$value) { if (str_contains(\$value, 'secret')) { echo \$name, \"\\n\"; } }\necho 'listed';\n");
        } finally {
            foreach ($previous as $name => $value) {
                putenv(false === $value ? $name : $name.'='.$value);
            }
        }

        self::assertSame("listedexit code: 0\n", $outcome->output);
    }

    public function testAFailedInstallWithMainsLockFileAndManifestIsTheInstallsFault(): void
    {
        $this->repository->checkout('main');
        $this->main = new CommitId($this->repository->commitFile('composer.lock', 'not a lock file'));
        $this->repository->checkoutNewBranch('on-mains-lock');
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::MainLockFailed, $outcome->state);
        self::assertStringStartsWith('composer install failed: ', $outcome->output);
    }

    // The install's error output is the commit's text, so one byte that is no UTF-8 must not stop its outcome from encoding.
    #[TestWith(['src/Feature.php', "<?php\n", ProbeState::MainLockFailed])]
    #[TestWith(['composer.json', '{"name": "intakt-test/head"}', ProbeState::HeadLockFailed])]
    public function testAnInstallWhoseErrorOutputIsNoUtf8GivesAnOutcomeThatEncodesAsJson(string $path, string $content, ProbeState $state): void
    {
        $head = $this->repository->commitFile($path, $content);
        $outcome = $this->withStandInUnshare("#!/bin/sh\nprintf 'intakt probe sandbox ready\\n\\377diagnostic\\n' >&2\nexit 1\n", fn (): ProbeOutcome => $this->probeAt($head, "<?php\n"));

        self::assertSame($state, $outcome->state);
        self::assertStringStartsWith('composer install failed: ', $outcome->output);
        self::assertStringEndsWith('diagnostic', $outcome->output);
        self::assertTrue(mb_check_encoding($outcome->output, 'UTF-8'));
        self::assertJson(json_encode($outcome, JSON_THROW_ON_ERROR));
    }

    // Kept as a tail like the probe's output, because an install that fails loudly must not fill the ledger or a prompt.
    public function testOnlyTheTailOfALongInstallErrorOutputIsKept(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $outcome = $this->withStandInUnshare("#!/bin/sh\nprintf 'intakt probe sandbox ready\\n' >&2\nhead -c 20000 /dev/zero | tr '\\0' x >&2\nprintf end >&2\nexit 1\n", fn (): ProbeOutcome => $this->probeAt($head, "<?php\n"));

        self::assertSame(ProbeState::MainLockFailed, $outcome->state);
        self::assertSame('composer install failed: ...'.str_repeat('x', 8189).'end', $outcome->output);
    }

    public function testAHeadThatBreaksItsManifestWithoutALockFileIsNotMainsInstallFailing(): void
    {
        $head = $this->repository->commitFile('composer.json', '{"name": ');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::HeadLockFailed, $outcome->state);
    }

    public function testAFailedInstallOfMainsOwnManifestWithoutALockFileIsTheInstallsFault(): void
    {
        $this->repository->checkout('main');
        $this->main = new CommitId($this->repository->commitFile('composer.json', '{"name": '));
        $this->repository->checkoutNewBranch('on-mains-manifest');
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::MainLockFailed, $outcome->state);
    }

    public function testAFailedInstallWithTheHeadsOwnLockFileIsToldApart(): void
    {
        $this->repository->commitFile('composer.lock', '{"packages": []}');
        $head = $this->repository->commitFile('composer.json', '{"name": ');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::HeadLockFailed, $outcome->state);
    }

    public function testAMainWithoutBinProbeIsABrokenProbePathRatherThanAnException(): void
    {
        $this->repository->checkout('main');
        $main = new CommitId($this->repository->removeFile('bin/probe'));

        $outcome = new ProbeRun()->of(new RunProbe($this->at($main->hash), $main, new ProbeFile('Canary.php', "<?php\n"), ProbeBudget::forOneReview()));

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertNull($outcome->exitCode);
    }

    // The content read of a link is only the path it points to, which PHP would print as the harness before exiting 0.
    public function testAHarnessWhoseBinProbeIsALinkIsABrokenProbePathAndRunsNoProbe(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('bin/actual-probe.php', self::PROBE_HARNESS);
        $this->repository->removeFile('bin/probe');
        symlink('actual-probe.php', $this->repository->path.'/bin/probe');
        $main = new CommitId($this->repository->commitFile('bin/actual-probe.php', self::PROBE_HARNESS."\n"));

        $outcome = new ProbeRun()->of(new RunProbe($this->at($main->hash), $main, new ProbeFile('Canary.php', "<?php\necho 'canary';\n"), ProbeBudget::forOneReview()));

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('bin/probe is not a regular file at the harness commit, so it cannot be placed as the harness.', $outcome->output);
    }

    public function testAHeadWhoseProbeFolderIsAFileIsABrokenProbePath(): void
    {
        $head = $this->repository->commitFile('tests/Probe', 'not a folder');

        $outcome = $this->probeAt($head, "<?php\n");

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('The commit has a tests/Probe that is not a plain folder, so the probe cannot be placed in it.', $outcome->output);
    }

    // The install's sandbox started; the probe's stalls before its ready line, so no probe ran and the review pays nothing.
    public function testAProbeSandboxThatStallsBeforeItIsReadyIsABrokenPathAndCostsNoBudget(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $outcome = $this->withStandInUnshare("#!/bin/sh\nfor arg do\n    if [ \"\$arg\" = --net ]; then exec sleep 3; fi\ndone\nprintf 'intakt probe sandbox ready\\n' >&2\n", fn (): ProbeOutcome => new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', "<?php\n"), new ProbeBudget(1, 1))));

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('The probe sandbox did not become ready within 1 seconds.', $outcome->output);
        self::assertSame(0.0, $outcome->seconds);
    }

    // A review job's probe gets no more than the job has left, so its install is held to that too, not to its own 600 seconds.
    public function testAnInstallPassingTheSecondsTheCallerGaveTheWholeProbeIsStoppedAtThem(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $outcome = $this->withStandInUnshare("#!/bin/sh\nprintf 'intakt probe sandbox ready\\n' >&2\nexec sleep 3\n", fn (): ProbeOutcome => new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', "<?php\n"), ProbeBudget::forOneReview(), 1)));

        self::assertSame(ProbeState::MainLockFailed, $outcome->state);
        self::assertSame('composer install passed its time limit of 1 seconds.', $outcome->output);
    }

    // Each git call stalls, so the harness read and the export spend the caller's one second.
    public function testAnInstallGetsOnlyTheSecondsTheHarnessReadAndTheExportLeft(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $outcome = $this->withStandIn('git', "#!/bin/sh\nsleep 0.2\nexec /usr/bin/git \"$@\"\n", fn (): ProbeOutcome => $this->withStandInUnshare("#!/bin/sh\nprintf 'intakt probe sandbox ready\\n' >&2\nexec sleep 3\n", fn (): ProbeOutcome => new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', "<?php\n"), ProbeBudget::forOneReview(), 1))));

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('The harness read and the export took all of the 1 seconds.', $outcome->output);
    }

    public function testAnInstallThatTookAllTheSecondsTheCallerGaveRunsNoProbe(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $outcome = $this->withStandInUnshare("#!/bin/sh\nfor arg do\n    if [ \"\$arg\" = --net ]; then echo 'the probe ran' >&2; exit 3; fi\ndone\nprintf 'intakt probe sandbox ready\\n' >&2\nsleep 1.2\n", fn (): ProbeOutcome => new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', "<?php\n"), ProbeBudget::forOneReview(), 2)));

        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertSame('The install took all of the 2 seconds the probe was given, so the probe did not run.', $outcome->output);
    }

    public function testAnInstallSandboxThatStallsBeforeItIsReadyCouldNotRun(): void
    {
        $install = $this->installWithStandInUnshare("#!/bin/sh\nexec sleep 3\n", 1);

        self::assertSame(InstallEnd::CouldNotRun, $install->end);
        self::assertSame('the probe sandbox did not become ready within 1 seconds.', $install->errorOutput);
    }

    // A line the setup prints before the ready line (a mount warning) must not hide it, so an install that started and then passed its limit is the lock's failure, not a sandbox that never started.
    public function testAnInstallWhoseSetupPrintsALineBeforeTheReadyLineStarted(): void
    {
        $install = $this->installWithStandInUnshare("#!/bin/sh\nprintf 'mount: setup diagnostic\\nintakt probe sandbox ready\\n' >&2\nexec sleep 3\n", 1);

        self::assertSame(InstallEnd::TimedOut, $install->end);
    }

    public function testAProbeWhoseSetupPrintsALineBeforeTheReadyLineStarted(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $outcome = $this->withStandInUnshare("#!/bin/sh\nfor arg do\n    if [ \"\$arg\" = --net ]; then printf 'mount: setup diagnostic\\nintakt probe sandbox ready\\n' >&2; exec sleep 3; fi\ndone\nprintf 'intakt probe sandbox ready\\n' >&2\n", fn (): ProbeOutcome => new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', "<?php\n"), new ProbeBudget(1, 1))));

        self::assertSame(ProbeState::TimedOut, $outcome->state);
        self::assertSame('bin/probe passed its time limit of 1 seconds.', $outcome->output);
    }

    // Read one chunk at a time and kept as a tail, so an install that writes 64 MiB of diagnostics as fast as the pipe takes them cannot fill the worker's memory before it is cut.
    public function testALongInstallErrorOutputIsNotHeldWhole(): void
    {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $install = $this->installWithStandInUnshare("#!/bin/sh\nprintf 'intakt probe sandbox ready\\n' >&2\nyes x 2>/dev/null | head -c 67108864 >&2\nprintf end >&2\nexit 1\n", 30);
        $grown = memory_get_peak_usage() - $before;

        self::assertSame(InstallEnd::Failed, $install->end);
        self::assertStringEndsWith("x\nend", $install->errorOutput);
        self::assertLessThan(1024 * 1024, $grown);
    }

    public function testAProbeGetsOnlyTheSecondsItsReviewHasLeft(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $started = hrtime(true);
        $outcome = new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Hangs.php', "<?php\nsleep(30);\n"), new ProbeBudget(5, 1)));
        $took = (hrtime(true) - $started) / 1e9;

        self::assertSame(ProbeState::TimedOut, $outcome->state);
        self::assertSame('bin/probe passed its time limit of 1 seconds.', $outcome->output);
        // The limit counts from the step's launch, so the call outlasts it; the charge counts from the sandbox's ready line, which comes after the launch, so it lies inside the call and below the probe's own 30 seconds.
        self::assertGreaterThanOrEqual(1.0, $took);
        self::assertGreaterThan(0.0, $outcome->seconds);
        self::assertLessThanOrEqual($took, $outcome->seconds);
        self::assertLessThan(30.0, $took);
    }

    public function testAProbeThatRanIsChargedItsOwnRunTime(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\nusleep(300000);\n");

        self::assertSame(ProbeState::Ran, $outcome->state);
        self::assertGreaterThanOrEqual(0.3, $outcome->seconds);
    }

    #[TestWith([0, 300])]
    #[TestWith([10, 0])]
    public function testAReviewWithoutBudgetLeftRunsNoProbeAndTakesNoSnapshot(int $runs, int $seconds): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', "<?php\nfile_put_contents('/dev/stderr', 'ran');\n"), new ProbeBudget($runs, $seconds)));

        self::assertSame(ProbeState::OutOfBudget, $outcome->state);
        self::assertSame(sprintf('The review\'s probe budget is spent (%d runs and %d seconds left).', $runs, $seconds), $outcome->output);
        self::assertSame(0.0, $outcome->seconds);
        self::assertDirectoryDoesNotExist($this->repository->path.'-home');
    }

    public function testOnlyTheTailOfALongOutputIsKept(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\necho str_repeat('a', 20000), \"the end\\n\";\n");

        self::assertStringStartsWith('...', $outcome->output);
        self::assertStringEndsWith("the end\nexit code: 0\n", $outcome->output);
        self::assertSame(8192 + 3, strlen($outcome->output));
    }

    // Read one chunk at a time and dropped, so 32 MiB of the install's standard output may not grow the worker's memory by more than 4 MiB.
    public function testAnInstallsStandardOutputNeverReachesTheWorkersMemory(): void
    {
        memory_reset_peak_usage();
        $baseline = memory_get_usage();

        $install = $this->installWithStandInUnshare("#!/bin/sh\nprintf 'intakt probe sandbox ready\\n' >&2\nhead -c 33554432 /dev/zero\necho 'install failed' >&2\nexit 1\n", 30);

        self::assertSame(InstallEnd::Failed, $install->end);
        self::assertSame('install failed', $install->errorOutput);
        self::assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $baseline);
    }

    // The install's command itself sends Composer's standard output to /dev/null, so the stand-in sandbox runs the real install command and the stand-in composer fails unless its standard output is /dev/null.
    public function testTheInstallCommandSendsComposersStandardOutputToDevNull(): void
    {
        $install = $this->withStandIn('composer', "#!/bin/sh\n[ \"$(readlink /proc/$$/fd/1)\" = /dev/null ] || { echo 'standard output reached the worker' >&2; exit 2; }\nhead -c 1048576 /dev/zero\necho \"composer $*\" >&2\nexit 1\n", fn (): ComposerInstall => $this->installWithStandInUnshare("#!/bin/sh\nwhile [ \"$#\" -gt 0 ] && [ \"$1\" != -- ]; do shift; done\nshift\nprintf 'intakt probe sandbox ready\\n' >&2\nexec \"$@\"\n", 30));

        self::assertSame(InstallEnd::Failed, $install->end);
        self::assertSame('composer install --no-interaction --no-progress --no-scripts', $install->errorOutput);
    }

    // The output reaches the caller one chunk at a time and is not kept, so a probe that prints 64 MiB as fast as the pipe takes it cannot fill the worker's memory.
    public function testAStepsOutputGoesToItsListenerWithoutBeingKept(): void
    {
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot, $snapshot.'-home']);
        $bytes = 0;
        memory_reset_peak_usage();
        $before = memory_get_usage();

        try {
            $snapshots = new CommitSnapshots();
            $errors = new SandboxErrors(8196);
            $exitCode = $snapshots->finished($snapshots->offlineStepIn($snapshots->sandboxOf($snapshot, []), ['head', '-c', '67108864', '/dev/zero'], 30), $errors, static function (string $chunk) use (&$bytes): void {
                $bytes += strlen($chunk);
            });
        } finally {
            new Filesystem()->remove([$snapshot, $snapshot.'-home']);
        }

        self::assertNotNull($exitCode);
        self::assertTrue($errors->started(), $errors->output());
        self::assertSame(67108864, $bytes);
        self::assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
    }

    // A cut through a character would leave bytes that the review's prompt cannot encode.
    public function testTheTailOfALongOutputStartsAtAWholeCharacter(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = $this->probeAt($head, "<?php\necho str_repeat('\u{20AC}', 5000);\n");

        self::assertStringStartsWith('...', $outcome->output);
        self::assertTrue(mb_check_encoding($outcome->output, 'UTF-8'));
        self::assertStringEndsWith("\u{20AC}exit code: 0\n", $outcome->output);
    }

    // A link planted at the scratch home's name while the commit is extracted (by a stand-in tar, so the plant comes first every time) would otherwise become the home, and Composer's and the probe's writes would land in the planter's folder.
    public function testALinkPlantedAtTheScratchHomesNameIsNeverUsedAsTheHome(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $planted = $this->repository->path.'-planted';
        new Filesystem()->mkdir($planted);
        $tar = (string) new ExecutableFinder()->find('tar');

        try {
            $outcome = $this->withStandIn('tar', "#!/bin/sh\nfor arg do\n    case \"\$arg\" in --directory=*) ln -s '".$planted."' \"\${arg#--directory=}-home\"; printf '%s\\n' \"\${arg#--directory=}-home\" >>'".$planted.".list' ;; esac\ndone\nexec '".$tar."' \"\$@\"\n", fn (): ProbeOutcome => $this->probeAt($head, "<?php\nfile_put_contents(getenv('HOME').'/written', 'probe');\n"));
            $links = file($planted.'.list', FILE_IGNORE_NEW_LINES);
        } finally {
            foreach ((array) @file($planted.'.list', FILE_IGNORE_NEW_LINES) as $link) {
                @unlink((string) $link);
            }

            $left = array_values(array_diff((array) scandir($planted), ['.', '..']));
            new Filesystem()->remove([$planted, $planted.'.list']);
        }

        self::assertNotEmpty($links);
        self::assertSame(ProbeState::PathBroken, $outcome->state);
        self::assertStringContainsString('scratch home', $outcome->output);
        self::assertSame([], $left);
    }

    // Made searchable before the removal like the export, so a folder the step left without permissions in the scratch home neither replaces the step's result nor leaves the home behind.
    public function testAScratchHomeWithAFolderTheWorkLockedIsRemovedAndKeepsTheResult(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $snapshots = new CommitSnapshots();
        $home = '';

        $result = $snapshots->withExportOf($snapshots->forgeFor(new ChangeSource($this->repository->path, 'main')), new CommitId($head), static function (string $export) use (&$home): string {
            $home = $export.'-home';
            mkdir($home.'/private-output/nested', 0o700, true);
            file_put_contents($home.'/private-output/nested/result.txt', "result\n");
            chmod($home.'/private-output/nested', 0o000);
            chmod($home.'/private-output', 0o000);

            return 'completed';
        });

        self::assertSame('completed', $result);
        self::assertNotSame('', $home);
        self::assertDirectoryDoesNotExist($home);
    }

    // Removed by walking folder by folder, because the work can build a locked tree through relative paths whose absolute path exceeds the filesystem's limit.
    public function testAScratchHomeWithALockedTreeBeyondThePathLimitIsRemovedAndKeepsTheResult(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");
        $snapshots = new CommitSnapshots();
        $exported = '';

        try {
            $result = $snapshots->withExportOf($snapshots->forgeFor(new ChangeSource($this->repository->path, 'main')), new CommitId($head), static function (string $export) use (&$exported): string {
                $exported = $export;

                return self::lockedDeepTreeIn($export.'-home');
            });

            self::assertSame('completed', $result);
            self::assertNotSame('', $exported);
            self::assertDirectoryDoesNotExist($exported.'-home');
            self::assertDirectoryDoesNotExist($exported);
        } finally {
            self::removeDeepTree($exported.'-home');
            self::removeDeepTree($exported);
        }
    }

    public function testTheQueryHandlerRunsTheProbe(): void
    {
        $head = $this->repository->commitFile('src/Feature.php', "<?php\n");

        $outcome = new RunProbeHandler(new ProbeRun())(new RunProbe($this->at($head), $this->main, new ProbeFile('Canary.php', "<?php\necho 'ok';\n"), ProbeBudget::forOneReview()));

        self::assertSame("okexit code: 0\n", $outcome->output);
    }

    // The repository is made before the skip, because tearDown runs after a skip too and removes it.
    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        self::skipWithoutProbeSandbox();
        $this->repository->commitFile('composer.json', '{"name": "intakt-test/probe"}');
        $this->repository->commitFile('bin/instance', "<?php\n");
        $this->main = new CommitId($this->repository->commitFile('bin/probe', self::PROBE_HARNESS));
        $this->repository->checkoutNewBranch('feature');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->repository->path.'-home');
        $this->repository->remove();
    }

    private function probeAt(string $head, string $probe): ProbeOutcome
    {
        return new ProbeRun()->of(new RunProbe($this->at($head), $this->main, new ProbeFile('Probe.php', $probe), ProbeBudget::forOneReview()));
    }

    // A listener that appends each chunk of a step's standard output, because finished() keeps none of it.
    /**
     * @return Closure(string): void
     */
    private function collectingInto(string &$output): Closure
    {
        return static function (string $chunk) use (&$output): void {
            $output .= $chunk;
        };
    }

    // A stand-in unshare first on PATH, removed after the work, so a test can make the sandbox answer what a real one rarely does.
    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function withStandInUnshare(string $script, Closure $work): mixed
    {
        return $this->withStandIn('unshare', $script, $work);
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function withStandIn(string $tool, string $script, Closure $work): mixed
    {
        $tools = $this->repository->path.'-tools';
        new Filesystem()->dumpFile($tools.'/'.$tool, $script);
        new Filesystem()->chmod($tools.'/'.$tool, 0o755);
        $previous = (string) getenv('PATH');
        putenv('PATH='.$tools.':'.$previous);

        try {
            return $work();
        } finally {
            putenv('PATH='.$previous);
            new Filesystem()->remove($tools);
        }
    }

    private function installWithStandInUnshare(string $script, int $seconds): ComposerInstall
    {
        $snapshot = $this->repository->path.'-snapshot';
        new Filesystem()->mkdir([$snapshot, $snapshot.'-home']);

        try {
            return $this->withStandInUnshare($script, static fn (): ComposerInstall => new CommitSnapshots()->installIn(new CommitSnapshots()->sandboxOf($snapshot, []), $seconds, 8196));
        } finally {
            new Filesystem()->remove([$snapshot, $snapshot.'-home']);
        }
    }

    private function gitMetadata(): string
    {
        $git = $this->repository->path.'/.git';

        return $this->repository->log('--all', '--format=%H %D').file_get_contents($git.'/config').implode(',', (array) scandir($git.'/hooks')).implode(',', (array) scandir($git.'/refs/heads'));
    }

    private function at(string $commit): BootAt
    {
        return new BootAt('alpha', new ChangeSource($this->repository->path, 'main'), new CommitId($commit), 'intakt-boot');
    }

    // Retried for a moment, because the kernel ends a PID namespace's processes shortly after its first one.
    /**
     * @return list<string>
     */
    private function processesNamed(string $token): array
    {
        $found = [];

        for ($attempt = 0; $attempt < 30; ++$attempt) {
            $files = glob('/proc/[0-9]*/cmdline');
            $found = false === $files ? [] : array_values(array_filter($files, static fn (string $file): bool => str_contains((string) @file_get_contents($file), $token)));

            if ([] === $found) {
                return [];
            }

            usleep(100_000);
        }

        return $found;
    }
}
