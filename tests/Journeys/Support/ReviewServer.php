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
    // The board's own page title (templates/dashboard/board.html.twig), because an open port alone may belong to another program.
    private const string BOARD_TITLE = '<title>Board - Intakt</title>';

    private function __construct(private Process $process, public int $port)
    {
    }

    // Once more on a fresh port, because another program can take the free port between freePort() and the server's bind.
    public static function start(): self
    {
        try {
            return self::startOn(self::freePort());
        } catch (ReviewServerExited) {
            return self::startOn(self::freePort());
        }
    }

    // Started only once its own process still runs, bound the port's listening socket itself and the port answers with the board, so a port another program holds never counts, also not while the server is still starting; a port held by another program ends the start at once, because the server's own bind can only fail there.
    /**
     * @throws ReviewServerExited
     * @throws ReviewServerDidNotAnswer
     */
    public static function startOn(int $port, float $bootSeconds = self::BOOT_SECONDS): self
    {
        // E in variables_order, because without it the runtime would never see the instance's environment (as in bin/instance's built-in server).
        $process = new Process([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', PortListener::ADDRESS.':'.$port, '-t', self::ROOT.'/public', self::ROOT.'/public/index.php'], self::ROOT, ['DASHBOARD_PORT' => (string) $port]);
        $process->start();
        $server = new self($process, $port);
        $listener = new PortListener();
        $clock = new MonotonicClock();
        $until = $clock->now()->modify(sprintf('+%d milliseconds', (int) ($bootSeconds * 1000)));

        while ($clock->now() < $until) {
            if (!$process->isRunning()) {
                throw new ReviewServerExited($port, $process->getErrorOutput().$process->getOutput());
            }

            $bound = $listener->boundBy($port, (int) $process->getPid(), posix_getpid());

            if (false === $bound) {
                $server->stop();

                throw new ReviewServerExited($port, 'another program listens on the port. '.$process->getErrorOutput());
            }

            if (true === $bound && $server->answersWithTheBoard()) {
                return $server;
            }

            $clock->sleep(0.05);
        }

        $server->stop();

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

    private function answersWithTheBoard(): bool
    {
        try {
            $response = HttpClient::create()->request('GET', $this->address().'/', ['timeout' => 1.0, 'max_duration' => 2.0]);

            return 200 === $response->getStatusCode() && str_contains($response->getContent(false), self::BOARD_TITLE);
        } catch (TransportExceptionInterface) {
            return false;
        }
    }
}
