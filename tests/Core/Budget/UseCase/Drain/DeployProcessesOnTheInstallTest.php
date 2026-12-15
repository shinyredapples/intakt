<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\LaunchedDeploy;
use Intakt\Core\Budget\UseCase\Drain\ProcessFinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

// The supervisor runs in a separate process of a migrated SQLite install (Fixtures/deploy-processes.php), because the issue asks for it on a running install and no console command reaches it yet.
#[CoversClass(DeployProcesses::class)]
#[CoversClass(LaunchedDeploy::class)]
#[CoversClass(DeployEnd::class)]
#[CoversClass(ProcessFinding::class)]
final class DeployProcessesOnTheInstallTest extends TestCase
{
    private const int SECONDS_TO_WAIT = 60;

    private string $directory;

    public function testALaunchOnTheInstallEndsSucceeded(): void
    {
        $report = $this->runTheScenario('succeeded');

        self::assertStringContainsString("budget_owner_hold present\nend: succeeded\n", $report);
    }

    public function testAMissingProgramOnTheInstallEndsInALaunchFailure(): void
    {
        self::assertStringContainsString("end: launch failed\n", $this->runTheScenario('launch-failed'));
    }

    public function testAFailingCommandOnTheInstallEndsFailedAndItsChildIsGone(): void
    {
        self::assertStringEndsWith("end: failed\ndescendant: gone when run() returned\n", $this->runTheScenario('failed'));
    }

    public function testALeaderThatExitsAtOnceOnTheInstallStillHasItsChildStopped(): void
    {
        self::assertStringEndsWith("end: succeeded\ndescendant: gone when run() returned\n", $this->runTheScenario('early-leader'));
    }

    public function testAProgramNamedLikeAnOptionRunsOnTheInstall(): void
    {
        self::assertStringEndsWith("end: succeeded\nprogram said: ran x\n", $this->runTheScenario('dash-led'));
    }

    public function testAStopOnTheInstallEndsADescendantSeenRunningBeforeTheCleanup(): void
    {
        $report = $this->runTheScenario('stopped');

        self::assertStringEndsWith("descendant: running while the deploy runs\nend: stopped\ndescendant: gone when run() returned\n", $report);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-deploy-processes-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory.'/stand-in');
        $migrate = $this->onTheInstall([$this->php(), 'bin/console', 'doctrine:migrations:migrate', '--no-interaction']);
        self::assertSame(0, $migrate->getExitCode(), $migrate->getOutput().$migrate->getErrorOutput());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function runTheScenario(string $scenario): string
    {
        $process = $this->onTheInstall([$this->php(), __DIR__.'/Fixtures/deploy-processes.php', '--scenario='.$scenario, '--folder='.$this->directory.'/stand-in']);
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());

        return $process->getOutput();
    }

    private function php(): string
    {
        $php = new PhpExecutableFinder()->find();
        self::assertNotFalse($php);

        return $php;
    }

    /**
     * @param list<string> $command
     */
    private function onTheInstall(array $command): Process
    {
        $process = new Process($command, dirname(__DIR__, 5), [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'DATABASE_URL' => 'sqlite:///'.$this->directory.'/intakt.db',
            'APP_CACHE_DIR' => $this->directory.'/cache',
            'APP_LOG_DIR' => $this->directory.'/log',
            'APP_SHARE_DIR' => $this->directory.'/share',
        ], timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
    }
}
