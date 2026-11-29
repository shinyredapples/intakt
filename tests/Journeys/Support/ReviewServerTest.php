<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(ReviewServer::class)]
#[UsesClass(ReviewServerExited::class)]
#[UsesClass(PortListener::class)]
final class ReviewServerTest extends TestCase
{
    public function testADashboardWhosePortAnotherProgramHoldsThrowsWithItsErrorOutput(): void
    {
        // Listening and accepting, so the port is open to a connect although the dashboard never took it.
        $taken = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($taken);
        $port = (int) array_last(explode(':', (string) stream_socket_get_name($taken, false)));

        try {
            $this->expectException(ReviewServerExited::class);
            $this->expectExceptionMessageMatches('/port '.$port.' exited before it answered: .*(another program listens on the port|Address already in use)/');

            ReviewServer::startOn($port);
        } finally {
            fclose($taken);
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
        putenv('PHPRC='.$ini);

        try {
            $this->expectException(ReviewServerExited::class);
            $this->expectExceptionMessageMatches('/another program listens on the port/');

            ReviewServer::startOn($port);
        } finally {
            putenv('PHPRC');
            new Filesystem()->remove($ini);
            $other->stop(0);
        }
    }
}
