<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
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

    public function testAServerThatAnswersAsTheDashboardDoesIsStarted(): void
    {
        $router = tempnam(sys_get_temp_dir(), 'router');
        self::assertNotFalse($router);
        file_put_contents($router, '<?php http_response_code(401); echo "credential needed";');

        try {
            $server = ReviewServer::startedBy(static fn (int $port): Process => new Process([PHP_BINARY, '-S', '127.0.0.1:'.$port, $router]), 5.0);
            self::assertSame('http://localhost:'.$server->port, $server->address());
            $server->stop();
        } finally {
            unlink($router);
        }
    }
}
