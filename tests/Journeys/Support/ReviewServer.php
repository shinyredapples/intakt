<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Symfony\Component\Process\Process;

// The dashboard on a port of its own, because a reviewer reads the change through its /mcp/review and the dashboard refuses any host name or port but the one DASHBOARD_PORT names, which the instance's own server does not listen on.
final readonly class ReviewServer
{
    private const string ROOT = __DIR__.'/../../..';
    private const float BOOT_SECONDS = 20.0;
    private const string LISTENING = 'Development Server (http://127.0.0.1:%d) started';

    // The review route answers a call without a credential with 401 and a Bearer challenge, because its access_token firewall demands a bearer token.
    private const string DASHBOARD_PAGE = '/mcp/review';
    private const int DASHBOARD_STATUS = 401;
    private const string DASHBOARD_CHALLENGE = '~^WWW-Authenticate:\s*Bearer\b~i';

    private function __construct(private Process $process, public int $port)
    {
    }

    public static function start(): self
    {
        return self::startedBy(self::dashboardProcess(...), self::BOOT_SECONDS);
    }

    /**
     * @param Closure(int): Process $launch
     */
    public static function startedBy(Closure $launch, float $bootSeconds): self
    {
        try {
            return self::attempt($launch, $bootSeconds);
        } catch (DashboardDidNotStart) {
            // The port may have been taken between choosing it and listening on it, so one more try on a fresh one.
            return self::attempt($launch, $bootSeconds);
        }
    }

    public function address(): string
    {
        return 'http://localhost:'.$this->port;
    }

    public function stop(): void
    {
        $this->process->stop(2);
    }

    private static function dashboardProcess(int $port): Process
    {
        // E in variables_order, because without it the runtime would never see the instance's environment (as in bin/instance's built-in server).
        return new Process([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', '127.0.0.1:'.$port, '-t', self::ROOT.'/public', self::ROOT.'/public/index.php'], self::ROOT, ['DASHBOARD_PORT' => (string) $port]);
    }

    /**
     * @param Closure(int): Process $launch
     */
    private static function attempt(Closure $launch, float $bootSeconds): self
    {
        $port = self::freePort();
        $process = $launch($port);
        $process->start();
        $server = new self($process, $port);
        $until = MonotonicSeconds::now() + $bootSeconds;

        // An open port is not proof, because another process may hold it while this one has already exited.
        while ($process->isRunning() && MonotonicSeconds::now() < $until) {
            if (self::answeredWhileRunning($process, $port)) {
                return $server;
            }

            usleep(50000);
        }

        $reason = $process->isRunning() ? 'did not answer as the dashboard' : 'exited';
        $output = trim($process->getErrorOutput().$process->getOutput());
        $server->stop();

        throw new DashboardDidNotStart('The dashboard on port '.$port.' '.$reason.': '.$output);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);

        if (false === $socket) {
            throw new DashboardDidNotStart('No free port: '.$message);
        }

        $port = (int) array_last(explode(':', (string) stream_socket_get_name($socket, false)));
        fclose($socket);

        return $port;
    }

    // Asked again after the answer, because the launched process may have exited while another one on the port answered.
    private static function answeredWhileRunning(Process $process, int $port): bool
    {
        return self::listens($process, $port) && self::dashboardAnswers($port) && $process->isRunning();
    }

    // PHP's built-in server writes this line only once it holds the port, so until then an answer on the port is another process's, also while the launched one still runs and has not yet failed to listen.
    private static function listens(Process $process, int $port): bool
    {
        return str_contains($process->getErrorOutput().$process->getOutput(), sprintf(self::LISTENING, $port));
    }

    private static function dashboardAnswers(int $port): bool
    {
        $context = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);

        if (false === @file_get_contents('http://127.0.0.1:'.$port.self::DASHBOARD_PAGE, false, $context)) {
            return false;
        }

        $headers = http_get_last_response_headers() ?? [];

        return 1 === preg_match('~^HTTP/\S+ '.self::DASHBOARD_STATUS.'\b~', $headers[0] ?? '')
            && array_any($headers, static fn (string $header): bool => 1 === preg_match(self::DASHBOARD_CHALLENGE, $header));
    }
}
