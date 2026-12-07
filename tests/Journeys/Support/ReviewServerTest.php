<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Tests\Support\Log\LogRecords;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(ReviewServer::class)]
#[UsesClass(ReviewServerExited::class)]
#[UsesClass(ReviewServerDidNotAnswer::class)]
#[UsesClass(PortListener::class)]
final class ReviewServerTest extends TestCase
{
    private ?string $database = null;

    /** @var array<mixed> */
    private array $environmentBefore = [];

    public function testAStartedDashboardServesTheBoardOnItsOwnPort(): void
    {
        $this->useDatabase(migrated: true);
        $server = ReviewServer::start();

        try {
            self::assertStringContainsString('<title>Board - Intakt</title>', (string) file_get_contents($server->address().'/'));
        } finally {
            $server->stop();
        }
    }

    // The process's database has no tables, so only the migrated one the caller names can serve the board.
    public function testAStartedDashboardRunsOnTheDatabaseItsCallerNames(): void
    {
        $this->useDatabase(migrated: false);
        $own = new Filesystem()->tempnam(sys_get_temp_dir(), 'review-server-own-db-');

        try {
            $variables = ['DATABASE_URL' => 'sqlite:///'.$own];
            new Process([PHP_BINARY, __DIR__.'/../../../bin/console', 'doctrine:migrations:migrate', '--no-interaction'], null, $variables)->mustRun();

            self::assertStringContainsString('<title>Board - Intakt</title>', $this->boardOf(ReviewServer::start($variables)));
        } finally {
            new Filesystem()->remove($own);
        }
    }

    public function testADashboardThatBoundItsPortButAnswersWithoutTheBoardIsNotStarted(): void
    {
        // Without tables, so the dashboard's own process holds the port and answers, but with its error page; its failed pages log errors this test expects, so they do not go to the test run's records (false drops the variable from a child's environment).
        $this->useDatabase(migrated: false);
        $_ENV[LogRecords::FILE_VARIABLE] = false;
        [$socket, $port] = $this->listening();
        fclose($socket);

        $this->expectException(ReviewServerDidNotAnswer::class);
        $this->expectExceptionMessageMatches('/port '.$port.' did not answer with the board/');

        ReviewServer::startOn($port, 2.0);
    }

    public function testADashboardWhosePortAnotherProgramHoldsThrowsWithItsErrorOutput(): void
    {
        // Listening and accepting, so the port is open to a connect although the dashboard never took it.
        $taken = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($taken);
        $port = (int) array_last(explode(':', (string) stream_socket_get_name($taken, false)));

        try {
            $this->expectException(ReviewServerExited::class);
            $this->expectExceptionMessageMatches('/port '.$port.' exited before it answered: .*Address already in use/');

            ReviewServer::startOn($port);
        } finally {
            fclose($taken);
        }
    }

    public function testADashboardThatExitsRightAfterAnsweringWithTheBoardIsNotStarted(): void
    {
        // An ini file whose prepended script answers like the board and then kills the dashboard's own process, so the board's answer ends only once that process is gone.
        $directory = new Filesystem()->tempnam(sys_get_temp_dir(), 'dashboard-exit-');
        new Filesystem()->remove($directory);
        new Filesystem()->dumpFile($directory.'/prepend.php', '<?php echo "<title>Board - Intakt</title>"; flush(); posix_kill(posix_getpid(), SIGKILL);');
        new Filesystem()->dumpFile($directory.'/php.ini', "output_buffering=0\nauto_prepend_file=".$directory."/prepend.php\n");
        // In $_ENV, because a child process takes only the variables PHP saw at its own start from the real environment, never one set by putenv().
        $_ENV['PHPRC'] = $directory.'/php.ini';
        [$socket, $port] = $this->listening();
        fclose($socket);

        try {
            $this->expectException(ReviewServerExited::class);
            $this->expectExceptionMessageMatches('/port '.$port.' exited before it answered/');

            ReviewServer::startOn($port, 5.0);
        } finally {
            unset($_ENV['PHPRC']);
            new Filesystem()->remove($directory);
        }
    }

    public function testADashboardWhoseBoardAnswersOnlyAfterTheBootTimeIsNotStarted(): void
    {
        // An ini file whose prepended script answers like the board only after the boot time, so a request started in time ends too late.
        $directory = new Filesystem()->tempnam(sys_get_temp_dir(), 'dashboard-late-');
        new Filesystem()->remove($directory);
        new Filesystem()->dumpFile($directory.'/prepend.php', '<?php usleep(850000); echo "<title>Board - Intakt</title>"; exit;');
        new Filesystem()->dumpFile($directory.'/php.ini', 'auto_prepend_file='.$directory."/prepend.php\n");
        $_ENV['PHPRC'] = $directory.'/php.ini';
        [$socket, $port] = $this->listening();
        fclose($socket);

        try {
            $this->expectException(ReviewServerDidNotAnswer::class);

            ReviewServer::startOn($port, 0.75)->stop();
        } finally {
            unset($_ENV['PHPRC']);
            new Filesystem()->remove($directory);
        }
    }

    public function testADashboardThatExitsAfterAnsweringOnlyAfterTheBootTimeThrowsWithItsErrorOutput(): void
    {
        // An ini file whose prepended script answers like the board only after the boot time, logs a line and then kills the dashboard's own process, so its exit comes after the boot time ended.
        $directory = new Filesystem()->tempnam(sys_get_temp_dir(), 'dashboard-late-exit-');
        new Filesystem()->remove($directory);
        new Filesystem()->dumpFile($directory.'/prepend.php', '<?php usleep(850000); error_log("dashboard exit diagnostic"); echo "<title>Board - Intakt</title>"; flush(); posix_kill(posix_getpid(), SIGKILL);');
        new Filesystem()->dumpFile($directory.'/php.ini', "output_buffering=0\nauto_prepend_file=".$directory."/prepend.php\n");
        $_ENV['PHPRC'] = $directory.'/php.ini';
        [$socket, $port] = $this->listening();
        fclose($socket);

        try {
            $this->expectException(ReviewServerExited::class);
            $this->expectExceptionMessageMatches('/port '.$port.' exited before it answered: .*dashboard exit diagnostic/s');

            ReviewServer::startOn($port, 0.75)->stop();
        } finally {
            unset($_ENV['PHPRC']);
            new Filesystem()->remove($directory);
        }
    }

    public function testAnotherProgramServingTheBoardWhileTheDashboardStillStartsIsNotTakenForIt(): void
    {
        // Another program that answers like the board, and a dashboard held at its start by an ini file nobody writes (a FIFO), so only the other program could answer.
        $other = new Process([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; while ($c = @stream_socket_accept($s, 10)) { fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 29\r\nConnection: close\r\n\r\n<title>Board - Intakt</title>"); fclose($c); }']);
        $other->start();
        $other->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
        $port = (int) array_last(explode(':', trim($other->getOutput())));
        $ini = new Filesystem()->tempnam(sys_get_temp_dir(), 'dashboard-ini-');
        new Filesystem()->remove($ini);
        self::assertTrue(posix_mkfifo($ini, 0o600));
        $_ENV['PHPRC'] = $ini;

        try {
            $this->expectException(ReviewServerExited::class);
            $this->expectExceptionMessageMatches('/another program listens on the port/');

            ReviewServer::startOn($port, 2.0);
        } finally {
            unset($_ENV['PHPRC']);
            new Filesystem()->remove($ini);
            $other->stop(0);
        }
    }

    public function testADashboardThatRedirectsToAnotherProgramServingTheBoardIsNotStarted(): void
    {
        // Another program that answers like the board, and an ini file whose prepended script makes the dashboard redirect there, so the board's title comes only from the other program.
        $other = new Process([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; while ($c = @stream_socket_accept($s, 10)) { fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 29\r\nConnection: close\r\n\r\n<title>Board - Intakt</title>"); fclose($c); }']);
        $other->start();
        $other->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
        $directory = new Filesystem()->tempnam(sys_get_temp_dir(), 'dashboard-redirect-');
        new Filesystem()->remove($directory);
        new Filesystem()->dumpFile($directory.'/prepend.php', '<?php header('.var_export('Location: http://'.trim($other->getOutput()).'/', true).'); exit;');
        new Filesystem()->dumpFile($directory.'/php.ini', 'auto_prepend_file='.$directory."/prepend.php\n");
        $_ENV['PHPRC'] = $directory.'/php.ini';
        [$socket, $port] = $this->listening();
        fclose($socket);

        try {
            $this->expectException(ReviewServerDidNotAnswer::class);

            ReviewServer::startOn($port, 2.0)->stop();
        } finally {
            unset($_ENV['PHPRC']);
            new Filesystem()->remove($directory);
            $other->stop(0);
        }
    }

    protected function tearDown(): void
    {
        if (null === $this->database) {
            return;
        }

        $_ENV = $this->environmentBefore;
        new Filesystem()->remove($this->database);
    }

    // A database of its own, as a journey's instance has. In $_ENV, because a child process takes it before the real environment; and no longer named in SYMFONY_DOTENV_VARS, because the child's .env would otherwise put the shared test database back.
    private function useDatabase(bool $migrated): void
    {
        $this->database = new Filesystem()->tempnam(sys_get_temp_dir(), 'review-server-db-');
        $this->environmentBefore = $_ENV;
        $loaded = $_ENV['SYMFONY_DOTENV_VARS'] ?? '';
        $_ENV['SYMFONY_DOTENV_VARS'] = implode(',', array_diff(explode(',', is_string($loaded) ? $loaded : ''), ['DATABASE_URL']));
        $_ENV['DATABASE_URL'] = 'sqlite:///'.$this->database;

        if ($migrated) {
            new Process([PHP_BINARY, __DIR__.'/../../../bin/console', 'doctrine:migrations:migrate', '--no-interaction'])->mustRun();
        }
    }

    private function boardOf(ReviewServer $server): string
    {
        try {
            return (string) file_get_contents($server->address().'/');
        } finally {
            $server->stop();
        }
    }

    /**
     * @return array{resource, int}
     */
    private function listening(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);

        return [$socket, (int) array_last(explode(':', (string) stream_socket_get_name($socket, false)))];
    }
}
