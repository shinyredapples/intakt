<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\UseCase\Undrain\UndrainCommand;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

// Each process is its own install process on one SQLite file and one share directory, because the deploy lock only means something between processes; the test waits for each owner's report before the next step, so the order is forced, never raced.
#[CoversClass(DeployOwnership::class)]
#[CoversClass(DeployInProgress::class)]
#[CoversClass(DeployLockUnreadable::class)]
#[CoversClass(UndrainCommand::class)]
final class DeployDrainTest extends TestCase
{
    private const int SECONDS_TO_WAIT = 60;

    private const int SIGKILL = 9;

    private string $directory;

    private string $share;

    private ?Process $owner = null;

    private ?int $child = null;

    public function testUndrainLeavesTheDrainOfALiveDeployInPlace(): void
    {
        $this->drainTheInstall();
        $this->startTheOwner([]);

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('A deploy is running', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
        self::assertFileExists($this->share.'/test/deploy/intakt-deploy.lock');
    }

    public function testTheOwnerUndrainsTheDrainOfAKilledDeploy(): void
    {
        $this->drainTheInstall();
        $this->startTheOwner([]);
        $refused = $this->console(['intakt:undrain']);
        self::assertSame(1, $refused->getExitCode(), $refused->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());

        $this->killTheOwner();
        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('the owner\'s drain is lifted', $undrain->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testTheOwnerUndrainsTheDrainOfAKilledDeployWhoseChildProcessStillRuns(): void
    {
        $this->drainTheInstall();
        $this->startTheOwner(['--with-child']);

        $this->killTheOwner();
        $undrain = $this->console(['intakt:undrain']);

        self::assertNotNull($this->child);
        self::assertTrue(posix_kill($this->child, 0), 'The deploy\'s child process should still run.');
        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockDirectoryIsAFileFromTheStart(): void
    {
        $this->drainTheInstall();
        new Filesystem()->dumpFile($this->share.'/test/deploy', 'not a directory');

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockDirectoryCannotBeMade(): void
    {
        $this->share = $this->directory.'/a-file/share';
        new Filesystem()->dumpFile($this->directory.'/a-file', 'not a directory');
        $this->drainTheInstall();

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockPathIsAFifoWithNoReader(): void
    {
        $this->drainTheInstall();
        new Filesystem()->mkdir($this->share.'/test/deploy');
        self::assertTrue(posix_mkfifo($this->share.'/test/deploy/intakt-deploy.lock', 0600));

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-deploy-drain-'.bin2hex(random_bytes(6));
        $this->share = $this->directory.'/share';
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        if (null !== $this->child) {
            posix_kill($this->child, self::SIGKILL);
        }

        $this->owner?->stop(0, self::SIGKILL);
        new Filesystem()->remove($this->directory);
    }

    private function drainTheInstall(): void
    {
        $migrate = $this->console(['doctrine:migrations:migrate', '--no-interaction']);
        self::assertSame(0, $migrate->getExitCode(), $migrate->getOutput());
        $drain = $this->console(['intakt:drain', '+2 hours']);
        self::assertSame(0, $drain->getExitCode(), $drain->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    /**
     * @param list<string> $arguments
     */
    private function startTheOwner(array $arguments): void
    {
        $this->owner = new Process([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', ...$arguments], dirname(__DIR__, 5), $this->environment());
        $this->owner->start();
        $owner = $this->owner;
        $ready = [] === $arguments ? '/^claimed\n/m' : '/^child (\d+)\n/m';
        $owner->waitUntil(static fn (): bool => 1 === preg_match($ready, $owner->getOutput()));
        self::assertMatchesRegularExpression($ready, $owner->getOutput(), $owner->getErrorOutput());

        if (1 === preg_match('/^child (\d+)$/m', $owner->getOutput(), $match)) {
            $this->child = (int) $match[1];
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function console(array $arguments): Process
    {
        $process = new Process([$this->php(), 'bin/console', ...$arguments], dirname(__DIR__, 5), $this->environment(), timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
    }

    // Joined, because SymfonyStyle wraps its blocks at the terminal width and a phrase may span two lines.
    private function oneLine(string $output): string
    {
        return (string) preg_replace('/\s+/', ' ', $output);
    }

    private function drainsInTheDatabase(): int
    {
        $count = new PDO('sqlite:'.$this->directory.'/intakt.db')->query("SELECT COUNT(*) FROM budget_owner_hold WHERE hold = 'drain'");
        self::assertNotFalse($count);

        return (int) $count->fetchColumn();
    }

    private function killTheOwner(): void
    {
        self::assertNotNull($this->owner);
        $this->owner->signal(self::SIGKILL);
        $this->owner->wait();
        self::assertFalse($this->owner->isRunning());
    }

    private function php(): string
    {
        $php = new PhpExecutableFinder()->find();
        self::assertNotFalse($php);

        return $php;
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'DATABASE_URL' => 'sqlite:///'.$this->directory.'/intakt.db',
            'APP_CACHE_DIR' => $this->directory.'/cache',
            'APP_LOG_DIR' => $this->directory.'/log',
            'APP_SHARE_DIR' => $this->share,
        ];
    }
}
