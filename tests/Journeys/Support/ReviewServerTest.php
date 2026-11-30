<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(ReviewServer::class)]
#[CoversClass(DashboardDidNotStart::class)]
final class ReviewServerTest extends TestCase
{
    public function testAServerWhosePortWasTakenExitsAndIsReportedWithItsErrorOutput(): void
    {
        $taken = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($taken);
        $port = (int) array_last(explode(':', (string) stream_socket_get_name($taken, false)));

        $this->expectException(DashboardDidNotStart::class);
        $this->expectExceptionMessageMatches('~Address already in use~');

        try {
            ReviewServer::startedBy(static fn (): Process => new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port]), 5.0);
        } finally {
            fclose($taken);
        }
    }

    public function testAnOpenPortAnsweredByAnotherServerIsNotReportedAsStarted(): void
    {
        $router = tempnam(sys_get_temp_dir(), 'router');
        self::assertNotFalse($router);
        file_put_contents($router, '<?php http_response_code(200); echo "another server";');

        try {
            $this->expectException(DashboardDidNotStart::class);
            $this->expectExceptionMessageMatches('~did not answer as the dashboard~');

            ReviewServer::startedBy(static fn (int $port): Process => new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $router]), 0.6);
        } finally {
            unlink($router);
        }
    }

    public function testAServerThatAnswersWith401WithoutABearerChallengeIsNotReportedAsStarted(): void
    {
        $router = $this->router('<?php http_response_code(401); echo "credential needed";');

        try {
            $this->expectException(DashboardDidNotStart::class);
            $this->expectExceptionMessageMatches('~did not answer as the dashboard~');

            ReviewServer::startedBy(static fn (int $port): Process => new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $router]), 0.6);
        } finally {
            unlink($router);
        }
    }

    public function testAServerThatAnswersAsTheDashboardDoesIsStarted(): void
    {
        $router = $this->router('<?php http_response_code(401); header("WWW-Authenticate: Bearer"); echo "credential needed";');

        try {
            $server = ReviewServer::startedBy(static fn (int $port): Process => new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $router]), 5.0);
            self::assertSame('http://localhost:'.$server->port, $server->address());
            $server->stop();
        } finally {
            unlink($router);
        }
    }

    // Another server on the port answers as the dashboard does while the launched process, which wrote the listening line, exits during that request, so the line and the answer alone would count it as started.
    public function testALaunchedProcessThatExitsWhileAnotherServerAnswersIsReportedWithItsOutput(): void
    {
        $marker = sys_get_temp_dir().'/intakt-served-'.bin2hex(random_bytes(6));
        $router = $this->router('<?php touch('.var_export($marker, true).'); usleep(300000); http_response_code(401); header("WWW-Authenticate: Bearer");');
        $listeners = [];

        try {
            $this->expectException(DashboardDidNotStart::class);
            $this->expectExceptionMessageMatches('~fixture exit~');

            ReviewServer::startedBy(static function (int $port) use ($router, $marker, &$listeners): Process {
                new Filesystem()->remove($marker);
                $listener = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $router]);
                $listeners[] = $listener;
                $listener->start();
                $listener->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'started'));

                return new Process([PHP_BINARY, '-r', 'fwrite(STDERR, "Development Server (http://127.0.0.1:".$argv[2].") started\n"); while (!is_file($argv[1])) usleep(1000); fwrite(STDERR, "fixture exit"); exit(1);', $marker, (string) $port]);
            }, 5.0);
        } finally {
            foreach ($listeners as $listener) {
                $listener->stop(0);
            }

            new Filesystem()->remove([$router, $marker]);
        }
    }

    // Another server on the port answers as the dashboard does while the launched process still runs and has not listened yet, so the answer and a running process together would count it as started before it reports that the port is taken.
    public function testAnotherServersAnswerWhileTheLaunchedProcessStillStartsIsNotReportedAsStarted(): void
    {
        $router = $this->router('<?php http_response_code(401); header("WWW-Authenticate: Bearer");');
        $listeners = [];

        try {
            $this->expectException(DashboardDidNotStart::class);
            $this->expectExceptionMessageMatches('~Address already in use~');

            ReviewServer::startedBy(static function (int $port) use ($router, &$listeners): Process {
                $listener = new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $router]);
                $listeners[] = $listener;
                $listener->start();
                $listener->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'started'));

                return new Process([PHP_BINARY, '-r', 'usleep(250000); fwrite(STDERR, "Address already in use"); exit(1);']);
            }, 5.0)->stop();
        } finally {
            foreach ($listeners as $listener) {
                $listener->stop(0);
            }

            unlink($router);
        }
    }

    private function router(string $code): string
    {
        $router = tempnam(sys_get_temp_dir(), 'router');
        self::assertNotFalse($router);
        file_put_contents($router, $code);

        return $router;
    }
}
