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

    // Started only once its own process still runs and the port answers with the board, so a port another program holds never counts.
    /**
     * @throws ReviewServerExited
     */
    public static function startOn(int $port): self
    {
        // E in variables_order, because without it the runtime would never see the instance's environment (as in bin/instance's built-in server).
        $process = new Process([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:'.$port, '-t', self::ROOT.'/public', self::ROOT.'/public/index.php'], self::ROOT, ['DASHBOARD_PORT' => (string) $port]);
        $process->start();
        $server = new self($process, $port);
        $clock = new MonotonicClock();
        $until = $clock->now()->modify(sprintf('+%d seconds', self::BOOT_SECONDS));

        while ($clock->now() < $until) {
            if (!$process->isRunning()) {
                throw new ReviewServerExited($port, $process->getErrorOutput().$process->getOutput());
            }

            if ($server->answersWithTheBoard()) {
                return $server;
            }

            $clock->sleep(0.05);
        }

        $server->stop();

        throw new RuntimeException('The dashboard did not answer on port '.$port.': '.$process->getErrorOutput());
    }

    public function address(): string
    {
        return 'http://localhost:'.$this->port;
    }

    public function stop(): void
    {
        $this->process->stop(2);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);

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
