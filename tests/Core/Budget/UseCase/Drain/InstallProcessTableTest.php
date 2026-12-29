<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\InstallProcessTable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

// The table DeployProcessesOnTheInstallTest gives the cleanup: a process it does not list cannot vanish or begin a session in a scan, so the machine's other processes cannot decide those tests.
#[CoversNothing]
final class InstallProcessTableTest extends TestCase
{
    private const string INSTALL = '/install-of-this-test/cache';

    private string|false $cacheFolder;

    /**
     * @var list<Process>
     */
    private array $started = [];

    public function testAProcessOfTheInstallIsListedAndOneOfTheMachineIsNot(): void
    {
        $ofTheInstall = $this->running(self::INSTALL, 'echo getmypid(), "\n"; sleep(60);');
        $ofAnotherInstall = $this->running(self::INSTALL.'-2', 'echo getmypid(), "\n"; sleep(60);');
        $ofTheMachine = $this->running(false, 'echo getmypid(), "\n"; sleep(60);');

        $listed = $this->listed();

        self::assertContains($ofTheInstall, $listed);
        self::assertNotContains($ofAnotherInstall, $listed);
        self::assertNotContains($ofTheMachine, $listed);
        self::assertContains($ofTheMachine, $this->listed('/proc'), 'The process should run while the table leaves it out.');
    }

    // The parent reports its child only once the child shows the state Z and never reaps it, so the zombie is surely there.
    public function testAZombieIsListedWhenItsParentIsOfTheInstall(): void
    {
        $leavesAZombie = '$child = pcntl_fork(); if (0 === $child) { posix_kill(getmypid(), SIGKILL); } while (!str_contains((string) file_get_contents("/proc/$child/stat"), ") Z ")) { usleep(1000); } echo $child, "\n"; sleep(60);';

        $ofTheInstall = $this->running(self::INSTALL, $leavesAZombie);
        $ofTheMachine = $this->running(false, $leavesAZombie);

        $listed = $this->listed();

        self::assertContains($ofTheInstall, $listed);
        self::assertNotContains($ofTheMachine, $listed);
    }

    protected function setUp(): void
    {
        $this->cacheFolder = getenv('APP_CACHE_DIR');
        putenv('APP_CACHE_DIR='.self::INSTALL);
        stream_wrapper_register(InstallProcessTable::SCHEME, InstallProcessTable::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->started as $process) {
            $process->stop(0);
        }

        stream_wrapper_unregister(InstallProcessTable::SCHEME);
        putenv(false === $this->cacheFolder ? 'APP_CACHE_DIR' : 'APP_CACHE_DIR='.$this->cacheFolder);
    }

    // Returns the pid the process reports, because only a process that reports has its own environment and not yet its parent's.
    private function running(string|false $cacheFolder, string $code): string
    {
        $process = new Process([PHP_BINARY, '-r', $code], env: ['APP_CACHE_DIR' => $cacheFolder]);
        $this->started[] = $process;
        $process->start();
        $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));

        return trim($process->getOutput());
    }

    /**
     * @return list<string>
     */
    private function listed(string $table = InstallProcessTable::SCHEME.':///proc'): array
    {
        $entries = scandir($table);
        self::assertNotFalse($entries);

        return $entries;
    }
}
