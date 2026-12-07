<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Runs docker/job/boot.sh as the job container would, with folders in place of the mounts and a stub composer, so the script's files are what InstanceBoot reads.
#[CoversNothing]
final class BootScriptTest extends TestCase
{
    private const string STATUS_HARNESS = "<?php\necho \"log line\\n\";\nfile_put_contents('php://fd/3', '{\"status\":\"ready\"}'.\"\\n\");\n";

    private string $folder;

    public function testAnInstallThenTheHarnessOfMainBootsAndReportsItsStatusOnlyFromDescriptorThree(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);

        $this->runScript();

        self::assertSame("booted-run\n", $this->written('boot-result'));
        self::assertSame("{\"status\":\"ready\"}\n", $this->written('boot-status'));
        self::assertSame("0\n", $this->written('boot-exit'));
    }

    public function testAHarnessTheInstallWroteIntoBinIsReplacedByMainsHarness(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("mkdir -p bin\necho '<?php echo 1;' > bin/instance\n");

        $this->runScript();

        self::assertSame("{\"status\":\"ready\"}\n", $this->written('boot-status'));
    }

    public function testAHarnessThatIsALinkInTheCommitIsReplacedWithoutWritingThroughIt(): void
    {
        $this->snapshot();
        mkdir($this->folder.'/snapshot/bin');
        file_put_contents($this->folder.'/outside', "kept\n");
        symlink($this->folder.'/outside', $this->folder.'/snapshot/bin/instance');
        $this->harness(self::STATUS_HARNESS);

        $this->runScript();

        self::assertSame("booted-run\n", $this->written('boot-result'));
        self::assertSame("kept\n", file_get_contents($this->folder.'/outside'));
    }

    public function testAHarnessThatIsAFolderInTheCommitIsReplacedByMainsHarnessWhichReportsTheBoot(): void
    {
        $this->snapshot();
        mkdir($this->folder.'/snapshot/bin/instance', 0o777, true);
        file_put_contents($this->folder.'/snapshot/bin/instance/file', 'committed file');
        $this->harness("<?php\nfile_put_contents('php://fd/3', '{\"status\":\"failed\",\"reason\":\"kernel did not start\"}');\nexit(1);\n");

        $this->runScript();

        self::assertSame("booted-run\n", $this->written('boot-result'));
        self::assertSame('{"status":"failed","reason":"kernel did not start"}', $this->written('boot-status'));
    }

    public function testWhatTheCommitsInstallWritesIntoTheOutputIsRemovedAndTheStepIsTheScriptsOwn(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("printf 'booted-run\\n' > \"\$INTAKT_JOB_OUTPUT/boot-result\"\nprintf '0\\n' > \"\$INTAKT_JOB_OUTPUT/boot-exit\"\necho planted > \"\$INTAKT_JOB_OUTPUT/forged\"\nexit 1\n");

        $this->runScript();

        self::assertSame("install-failed\n", $this->written('boot-result'));
        self::assertSame(['boot-result', 'install.log'], $this->outputFiles());
    }

    public function testACommitWhoseBinIsALinkIsRefused(): void
    {
        $this->snapshot();
        mkdir($this->folder.'/elsewhere');
        symlink($this->folder.'/elsewhere', $this->folder.'/snapshot/bin');
        $this->harness(self::STATUS_HARNESS);

        $this->runScript();

        self::assertSame("bin-not-plain\n", $this->written('boot-result'));
        self::assertSame([], array_values(array_diff((array) scandir($this->folder.'/elsewhere'), ['.', '..'])));
    }

    public function testAnInstallThatFailsReportsItsLastLines(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("echo 'the lock file does not match' >&2\nexit 1\n");

        $this->runScript();

        self::assertSame("install-failed\n", $this->written('boot-result'));
        self::assertSame("the lock file does not match\n", $this->written('install.log'));
    }

    public function testAnInstallPastItsTimeLimitIsReportedAsTimedOut(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("exec sleep 30\n");

        $this->runScript(installSeconds: 1);

        self::assertSame("install-timed-out\n", $this->written('boot-result'));
    }

    public function testAComposerThatIsNotThereIsReportedAsCouldNotRun(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        unlink($this->folder.'/tools/composer');

        $this->runScript();

        self::assertSame("install-could-not-run\n", $this->written('boot-result'));
    }

    public function testAHarnessPastItsTimeLimitIsReportedAsTimedOut(): void
    {
        $this->snapshot();
        $this->harness("<?php\nsleep(30);\n");

        $this->runScript(bootSeconds: 1);

        self::assertSame("boot-timed-out\n", $this->written('boot-result'));
    }

    public function testAHarnessThatExitsWithAnErrorKeepsItsExitCode(): void
    {
        $this->snapshot();
        $this->harness("<?php\nfile_put_contents('php://fd/3', '{\"status\":\"failed\",\"reason\":\"x\"}');\nexit(3);\n");

        $this->runScript();

        self::assertSame("3\n", $this->written('boot-exit'));
    }

    protected function setUp(): void
    {
        $this->folder = (string) getenv('TMPDIR');
        $this->folder = ('' === $this->folder ? sys_get_temp_dir() : $this->folder).'/intakt-boot-script-'.bin2hex(random_bytes(4));
        mkdir($this->folder.'/tools', 0o777, true);
        mkdir($this->folder.'/output');
        mkdir($this->folder.'/work');
        $this->composer('');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function snapshot(): void
    {
        mkdir($this->folder.'/snapshot');
        file_put_contents($this->folder.'/snapshot/composer.json', '{}');
    }

    private function harness(string $code): void
    {
        file_put_contents($this->folder.'/instance', $code);
    }

    private function composer(string $body): void
    {
        file_put_contents($this->folder.'/tools/composer', "#!/bin/sh\n".$body);
        chmod($this->folder.'/tools/composer', 0o755);
    }

    private function runScript(int $installSeconds = 30, int $bootSeconds = 30): void
    {
        $path = dirname(PHP_BINARY).':'.$this->folder.'/tools:/usr/bin:/bin';
        $process = new Process(
            ['/bin/sh', '-c', (string) file_get_contents(dirname(__DIR__, 3).'/docker/job/boot.sh'), 'intakt-boot', $this->folder.'/snapshot', $this->folder.'/instance', (string) $installSeconds, (string) $bootSeconds],
            null,
            ['PATH' => $path, 'INTAKT_JOB_OUTPUT' => $this->folder.'/output', 'TMPDIR' => $this->folder.'/work'],
        );
        $process->run();
    }

    /**
     * @return list<string>
     */
    private function outputFiles(): array
    {
        $names = scandir($this->folder.'/output');
        self::assertIsArray($names);

        return array_values(array_diff($names, ['.', '..']));
    }

    private function written(string $name): ?string
    {
        $file = $this->folder.'/output/'.$name;

        return is_file($file) ? (string) file_get_contents($file) : null;
    }
}
