<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Plugin\LocalGitForge\UseCase\BootHead\BootStep;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// Runs docker/job/boot.sh as the job container would, with folders in place of the mounts and a stub composer, so its exit code is the step InstanceBoot reads and its files are what InstanceBoot quotes.
#[CoversNothing]
final class BootScriptTest extends TestCase
{
    private const string STATUS_HARNESS = "<?php\necho \"log line\\n\";\nfile_put_contents('php://fd/3', '{\"status\":\"ready\"}'.\"\\n\");\n";

    private const array SYSTEM_COMMANDS = ['chmod', 'cp', 'head', 'ls', 'mkdir', 'rm', 'sh', 'sleep', 'tail', 'timeout', 'touch'];

    private string $folder;

    public function testAnInstallThenTheHarnessOfMainBootsAndReportsItsStatusOnlyFromDescriptorThree(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);

        self::assertSame(BootStep::HarnessExitedZero->value, $this->runScript());
        self::assertSame("{\"status\":\"ready\"}\n", $this->written('boot-status'));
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

        self::assertSame(BootStep::HarnessExitedZero->value, $this->runScript());
        self::assertSame("kept\n", file_get_contents($this->folder.'/outside'));
    }

    public function testAHarnessThatIsAFolderInTheCommitIsReplacedByMainsHarnessWhichReportsTheBoot(): void
    {
        $this->snapshot();
        mkdir($this->folder.'/snapshot/bin/instance', 0o777, true);
        file_put_contents($this->folder.'/snapshot/bin/instance/file', 'committed file');
        $this->harness("<?php\nfile_put_contents('php://fd/3', '{\"status\":\"failed\",\"reason\":\"kernel did not start\"}');\nexit(1);\n");

        self::assertSame(BootStep::HarnessExitedNonZero->value, $this->runScript());
        self::assertSame('{"status":"failed","reason":"kernel did not start"}', $this->written('boot-status'));
    }

    public function testWhatTheCommitsInstallWritesIntoTheOutputIsRemovedAndTheStepIsTheScriptsOwn(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("echo planted > \"\$INTAKT_JOB_OUTPUT/boot-status\"\necho planted > \"\$INTAKT_JOB_OUTPUT/forged\"\nexit 1\n");

        self::assertSame(BootStep::InstallFailed->value, $this->runScript());
        self::assertSame(['install.log'], $this->outputFiles());
    }

    public function testAnOutputTheCommitMadeUnwritableIsStillClearedBeforeTheStepIsReported(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("mkdir \"\$INTAKT_JOB_OUTPUT/locked\"\necho planted > \"\$INTAKT_JOB_OUTPUT/locked/boot-status\"\nchmod 500 \"\$INTAKT_JOB_OUTPUT/locked\"\necho planted > \"\$INTAKT_JOB_OUTPUT/forged\"\nchmod 500 \"\$INTAKT_JOB_OUTPUT\"\nexit 1\n");

        self::assertSame(BootStep::InstallFailed->value, $this->runScript());
        self::assertSame(['install.log'], $this->outputFiles());
    }

    public function testACommitWhoseBinIsALinkIsRefused(): void
    {
        $this->snapshot();
        mkdir($this->folder.'/elsewhere');
        symlink($this->folder.'/elsewhere', $this->folder.'/snapshot/bin');
        $this->harness(self::STATUS_HARNESS);

        self::assertSame(BootStep::BinNotPlain->value, $this->runScript());
        self::assertSame([], array_values(array_diff((array) scandir($this->folder.'/elsewhere'), ['.', '..'])));
    }

    public function testAnInstallThatFailsReportsItsLastLines(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("echo 'the lock file does not match' >&2\nexit 1\n");

        self::assertSame(BootStep::InstallFailed->value, $this->runScript());
        self::assertSame("the lock file does not match\n", $this->written('install.log'));
    }

    public function testAnInstallPastItsTimeLimitIsReportedAsTimedOut(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("exec sleep 30\n");

        self::assertSame(BootStep::InstallTimedOut->value, $this->runScript(installSeconds: 1));
    }

    public function testAnInstallThatIgnoresTermIsKilledAfterTheGraceAndStillReportedAsTimedOut(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("trap '' TERM\nsleep 60\nsleep 60\n");

        self::assertSame(BootStep::InstallTimedOut->value, $this->runScript(installSeconds: 1));
    }

    public function testAHarnessThatIgnoresTermIsKilledAfterTheGraceAndStillReportedAsTimedOut(): void
    {
        $this->snapshot();
        $this->harness("<?php\npcntl_signal(SIGTERM, SIG_IGN);\nsleep(60);\n");

        self::assertSame(BootStep::BootTimedOut->value, $this->runScript(bootSeconds: 1));
    }

    public function testAJobInItsReducedModeStopsBeforeTheInstall(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("touch \"\$INTAKT_JOB_OUTPUT/installed\"\n");

        self::assertSame(BootStep::StartCheckFailed->value, $this->runScript(reducedMode: 'egress'));
        self::assertSame([], $this->outputFiles());
    }

    public function testAStatusFileTheInstallPlantedAsAFolderIsStillAFailedBoot(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        $this->composer("mkdir ../boot.status\n");

        self::assertSame(BootStep::HarnessExitedNonZero->value, $this->runScript());
        self::assertNull($this->written('boot-status'));
    }

    public function testAComposerThatIsNotThereIsReportedAsCouldNotRun(): void
    {
        $this->snapshot();
        $this->harness(self::STATUS_HARNESS);
        unlink($this->folder.'/tools/composer');

        self::assertSame(BootStep::InstallCouldNotRun->value, $this->runScript());
    }

    public function testAHarnessPastItsTimeLimitIsReportedAsTimedOut(): void
    {
        $this->snapshot();
        $this->harness("<?php\nsleep(30);\n");

        self::assertSame(BootStep::BootTimedOut->value, $this->runScript(bootSeconds: 1));
    }

    public function testAFailureLinePastTheLengthLimitIsCutWhileTheStepStillSaysTheHarnessExitedWithAnError(): void
    {
        $this->snapshot();
        $line = json_encode(['status' => 'failed', 'reason' => str_repeat('error details ', 400)], JSON_THROW_ON_ERROR);
        $this->harness("<?php\nfile_put_contents('php://fd/3', ".var_export($line, true).");\nexit(1);\n");

        self::assertSame(BootStep::HarnessExitedNonZero->value, $this->runScript());
        self::assertSame(substr($line, 0, 4000), $this->written('boot-status'));
    }

    public function testAMissingSnapshotIsReportedAsNotPrepared(): void
    {
        $this->harness(self::STATUS_HARNESS);

        self::assertSame(BootStep::NotPrepared->value, $this->runScript());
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
        $filesystem = new Filesystem();
        // First, because chmod follows a link, which would reach the system's own commands.
        $filesystem->remove($this->folder.'/system');
        $filesystem->chmod($this->folder, 0o700, 0o000, true);
        $filesystem->remove($this->folder);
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

    // Only links to the commands the script and the stubs run, because a folder of the system's (the PHP binary's own in the CI image) may hold a real composer, which would run in place of the stub.
    private function runScript(int $installSeconds = 30, int $bootSeconds = 30, string|false $reducedMode = false): int
    {
        $finder = new ExecutableFinder();
        mkdir($this->folder.'/system');
        symlink(PHP_BINARY, $this->folder.'/system/php');

        foreach (self::SYSTEM_COMMANDS as $command) {
            symlink((string) $finder->find($command), $this->folder.'/system/'.$command);
        }

        $path = $this->folder.'/tools:'.$this->folder.'/system';
        $process = new Process(
            ['/bin/sh', '-c', (string) file_get_contents(dirname(__DIR__, 3).'/docker/job/boot.sh'), 'intakt-boot', $this->folder.'/snapshot', $this->folder.'/instance', (string) $installSeconds, (string) $bootSeconds],
            null,
            ['PATH' => $path, 'INTAKT_JOB_OUTPUT' => $this->folder.'/output', 'TMPDIR' => $this->folder.'/work', 'INTAKT_REDUCED_MODE' => $reducedMode],
        );

        return $process->run();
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
