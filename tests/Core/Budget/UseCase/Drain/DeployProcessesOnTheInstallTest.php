<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

// The supervisor runs in a separate process of a migrated SQLite install, after the deploy's claim and idle check, as the deploy command will run it; each stand-in reports before it exits, so the test reads what it saw instead of racing it.
#[CoversClass(DeployProcesses::class)]
#[CoversClass(DeployRun::class)]
#[CoversClass(DeployEnd::class)]
final class DeployProcessesOnTheInstallTest extends TestCase
{
    private const int SECONDS_TO_WAIT = 60;

    private const int SIGKILL = 9;

    private const string DEPLOYED = '/^deployed (\S+) group (\d+) marker ([0-9a-f]{32})$/m';

    private string $directory;

    private ?int $child = null;

    public function testADeployRunsInASessionAndGroupOfItsOwnWithTheMarkerInItsInheritedEnvironment(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'report']);

        [$end, $group, $marker] = $this->deployed($deploy);
        if (1 !== preg_match('/^report (\d+) (\d+) (\d+) (\S+) (\S+)$/m', $deploy->getOutput(), $seen)) {
            self::fail($deploy->getOutput());
        }

        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertSame([$group, $group, $group], [(int) $seen[1], (int) $seen[2], (int) $seen[3]], 'The command should lead its own session and group.');
        self::assertNotSame(posix_getsid(0), (int) $seen[2]);
        self::assertSame([$marker, 'test'], [$seen[4], $seen[5]]);
    }

    // The leader prints its child's pid only once the child runs and exits right after; the child sleeps until the test kills it, so it is surely present when the test looks.
    public function testALeaderThatExitsAtOnceLeavesItsChildsGroupTracked(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-child']);

        [$end, $group] = $this->deployed($deploy);
        if (1 !== preg_match('/^child (\d+)$/m', $deploy->getOutput(), $child)) {
            self::fail($deploy->getOutput());
        }

        $this->child = (int) $child[1];
        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertFalse(posix_kill($group, 0), 'The leader should have exited.');
        self::assertTrue(posix_kill($this->child, 0), 'The child should still run.');
        self::assertSame($group, posix_getpgid($this->child));
    }

    public function testACommandNamedLikeAnOptionRunsAsTheDeployCommand(): void
    {
        new Filesystem()->dumpFile($this->directory.'/bin/--version', "#!/bin/sh\necho 'the stand-in named --version ran'\n");
        new Filesystem()->chmod($this->directory.'/bin/--version', 0755);

        $deploy = $this->deploy(['--version'], ['PATH' => $this->directory.'/bin:'.getenv('PATH')]);

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertStringContainsString('the stand-in named --version ran', $deploy->getOutput());
    }

    public function testACommandThatCannotBeStartedEndsTheDeployAsFailed(): void
    {
        $deploy = $this->deploy(['intakt-no-such-deploy-command']);

        self::assertSame(DeployEnd::Failed->value, $this->deployed($deploy)[0]);
        self::assertStringContainsString('intakt-no-such-deploy-command', $deploy->getOutput());
    }

    public function testACommandThatExitsNonZeroEndsTheDeployAsFailed(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fail', '3']);

        self::assertSame(DeployEnd::Failed->value, $this->deployed($deploy)[0]);
    }

    public function testALeaderEndedByASignalEndsTheDeployAsFailedAndKeepsItsGroup(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'signal']);

        [$end, $group, $marker] = $this->deployed($deploy);

        self::assertSame(DeployEnd::Failed->value, $end);
        self::assertGreaterThan(0, $group);
        self::assertNotSame('', $marker);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-deploy-processes-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $migrate = $this->onTheInstall([$this->php(), 'bin/console', 'doctrine:migrations:migrate', '--no-interaction'], []);
        self::assertSame(0, $migrate->getExitCode(), $migrate->getOutput());
    }

    protected function tearDown(): void
    {
        if (null !== $this->child) {
            posix_kill($this->child, self::SIGKILL);
        }

        new Filesystem()->remove($this->directory);
    }

    private function php(): string
    {
        $php = new PhpExecutableFinder()->find();
        self::assertNotFalse($php);

        return $php;
    }

    /**
     * @param non-empty-list<string> $command
     * @param array<string, string>  $environment
     */
    private function deploy(array $command, array $environment = []): Process
    {
        $deploy = $this->onTheInstall([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', '--deploy=+1 hour', '--wait-idle', '--run-deploy', '--', ...$command], $environment);
        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertStringStartsWith("claimed\nidle\n", $deploy->getOutput());

        return $deploy;
    }

    /**
     * @return array{string, int, string}
     */
    private function deployed(Process $deploy): array
    {
        if (1 !== preg_match(self::DEPLOYED, $deploy->getOutput(), $deployed)) {
            self::fail($deploy->getOutput());
        }

        return [$deployed[1], (int) $deployed[2], $deployed[3]];
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     */
    private function onTheInstall(array $command, array $environment): Process
    {
        $process = new Process($command, dirname(__DIR__, 5), [...$this->environment(), ...$environment], timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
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
            'APP_SHARE_DIR' => $this->directory.'/share',
        ];
    }
}
