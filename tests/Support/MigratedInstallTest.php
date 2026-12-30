<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(MigratedInstall::class)]
final class MigratedInstallTest extends TestCase
{
    private string $directory;

    // The prepared folder and the one it was compiled in are gone before the copy runs, so a container that still pointed to either would make it again or fail.
    public function testACopyRunsOnItsOwnFoldersWithoutThePreparedInstall(): void
    {
        $install = MigratedInstall::ofThisProcess();
        $install->copyTo($this->directory.'/first');
        $install->copyTo($this->directory.'/second');
        new Filesystem()->remove($install->prepared);

        $drain = new Process([PHP_BINARY, 'bin/console', 'intakt:drain', '+2 hours'], dirname(__DIR__, 2), MigratedInstall::environment($this->directory.'/first'), timeout: 60);
        $drain->run();

        self::assertSame(0, $drain->getExitCode(), $drain->getOutput().$drain->getErrorOutput());
        self::assertSame([1, 0], [$this->drainsIn('first'), $this->drainsIn('second')]);
        self::assertDirectoryExists($this->directory.'/first/share/test/deploy');
        self::assertDirectoryDoesNotExist($install->prepared);
        self::assertDirectoryDoesNotExist($install->prepared.'.partial');
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-migrated-copies-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    private function drainsIn(string $copy): int
    {
        $count = new PDO('sqlite:'.$this->directory.'/'.$copy.'/intakt.db')->query("SELECT COUNT(*) FROM budget_owner_hold WHERE hold = 'drain'");
        self::assertNotFalse($count);

        return (int) $count->fetchColumn();
    }
}
