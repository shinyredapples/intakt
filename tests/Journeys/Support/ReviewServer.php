<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use RuntimeException;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

// The dashboard on a port of its own, because a reviewer reads the change through its /mcp/review and the dashboard refuses any host name or port but the one DASHBOARD_PORT names, which the instance's own server does not listen on.
final readonly class ReviewServer
{
    private const string ROOT = __DIR__.'/../../..';
    private const int BOOT_SECONDS = 20;
    private const float SETTLE_SECONDS = 0.2;
    // The board's own page title (templates/dashboard/board.html.twig), because an open port alone may belong to another program.
    private const string BOARD_TITLE = '<title>Board - Intakt</title>';

    private function __construct(private Process $process, public int $port)
    {
    }

    // Once more on a fresh port, because another program can take the free port between freePort() and the server's bind.
    /**
     * @param array<string, string> $environment
     */
    public static function start(array $environment = []): self
    {
        try {
            return self::startOn(self::freePort(), environment: $environment);
        } catch (ReviewServerExited) {
            return self::startOn(self::freePort(), environment: $environment);
        }
    }

    // Started only once its own process bound the port's listening socket itself, the port answered with the board and the process still runs after that answer, so a port another program holds never counts, also not while the server is still starting, and neither does a server that exits right after it answered or once the boot time ended.
    /**
     * @param array<string, string> $environment
     *
     * @throws ReviewServerExited
     * @throws ReviewServerDidNotAnswer
     */
    public static function startOn(int $port, float $bootSeconds = self::BOOT_SECONDS, array $environment = []): self
    {
        // E in variables_order, because without it the runtime would never see the instance's environment (as in bin/instance's built-in server).
        $process = new Process([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', PortListener::ADDRESS.':'.$port, '-t', self::ROOT.'/public', self::ROOT.'/public/index.php'], self::ROOT, [...$environment, 'DASHBOARD_PORT' => (string) $port]);
        $process->start();
        $server = new self($process, $port);
        $listener = new PortListener();
        $clock = new MonotonicClock();
        $until = $clock->now()->modify(sprintf('+%d milliseconds', (int) ($bootSeconds * 1000)));
        $heldByAnother = false;

        while ($clock->now() < $until) {
            $server->throwIfExited();
            $bound = $listener->boundBy($port, (int) $process->getPid(), posix_getpid());
            // Not stopped at once when another program holds the port, because the server's own bind fails there, and its "Address already in use" is the error output the failure has to carry.
            $heldByAnother = false === $bound;

            // The answer counts only when it came before the boot time ended, because a request started in time may end long after it.
            if (true === $bound && $server->answersWithTheBoard() && $clock->now() < $until) {
                // A moment before the last look, because a process that dies right after its answer closes the connection, which ends the answer, before the system reports it exited.
                $clock->sleep(self::SETTLE_SECONDS);
                $server->throwIfExited();

                return $server;
            }

            $clock->sleep(0.05);
        }

        // Before stop(), because a process that exited during a late answer is an exit start() retries on a fresh port, not a timeout; and after the same settle, because its closed connection may end that answer before the system reports the exit.
        $clock->sleep(self::SETTLE_SECONDS);
        $server->throwIfExited();
        $server->stop();

        if ($heldByAnother) {
            throw new ReviewServerExited($port, 'another program listens on the port. '.$process->getErrorOutput());
        }

        throw new ReviewServerDidNotAnswer($port, $bootSeconds, $process->getErrorOutput());
    }

    // The address the server binds, not localhost, because localhost may resolve to the IPv6 loopback first, where another program may listen on the same port number.
    public function address(): string
    {
        return 'http://'.PortListener::ADDRESS.':'.$this->port;
    }

    public function stop(): void
    {
        $this->process->stop(2);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://'.PortListener::ADDRESS.':0', $code, $message);

        if (false === $socket) {
            throw new RuntimeException('No free port: '.$message);
        }

        $port = (int) array_last(explode(':', (string) stream_socket_get_name($socket, false)));
        fclose($socket);

        return $port;
    }

    private function throwIfExited(): void
    {
        if (!$this->process->isRunning()) {
            throw new ReviewServerExited($this->port, $this->process->getErrorOutput().$this->process->getOutput());
        }
    }

    private function answersWithTheBoard(): bool
    {
        try {
            // No proxy, because an http_proxy from the environment would take the request away from the loopback the server listens on; and no redirect, because the board's title must come from the dashboard's own answer, not from another program it points to.
            $response = HttpClient::create()->request('GET', $this->address().'/', ['timeout' => 1.0, 'max_duration' => 2.0, 'no_proxy' => '*', 'max_redirects' => 0]);

            return 200 === $response->getStatusCode() && str_contains($response->getContent(false), self::BOARD_TITLE);
        } catch (TransportExceptionInterface) {
            return false;
        }
    }
}
