<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class DockerEngineFailed extends RuntimeException implements ReportableFailure
{
    private function __construct(string $message, private readonly string $refusedCall = '')
    {
        parent::__construct($message);
    }

    // Takes the client's words and not its exception, because the trace of that one holds the whole request, and a request that creates a proxy may hold a login.
    public static function unreachable(string $socket, string $reason): self
    {
        return new self(sprintf('The Docker Engine is not reachable at %s: %s', $socket, $reason));
    }

    public static function noSocket(string $socket): self
    {
        return new self(sprintf('The Docker Engine is not reachable: there is no socket at %s.', $socket));
    }

    public static function refused(string $call, int $status, string $message): self
    {
        return new self(sprintf('The Docker Engine refused %s with status %d: %s', $call, $status, $message), $call);
    }

    public static function notStoppedAfterKill(string $container, int $graceSeconds): self
    {
        return new self(sprintf('The container %s did not stop within %d seconds after the kill; no exit code is recorded.', $container, $graceSeconds));
    }

    public static function proxyNotReady(string $proxy, string $reason): self
    {
        return new self(sprintf('The egress proxy %s did not get ready, because %s; the job was not started.', $proxy, $reason));
    }

    public static function installUnknown(string $file, string $reason): self
    {
        return new self(sprintf('The install id in %s, which labels this install\'s job containers and networks, cannot be used (%s); no job resource is touched without it.', $file, $reason));
    }

    public static function unexpected(string $call): self
    {
        return new self(sprintf('The Docker Engine answered %s with an unexpected body.', $call));
    }

    // Only an engine that answered with a refusal, because one that broke off can have started the job, and a caller must not run it twice.
    public function refusedTheContainer(): bool
    {
        return 1 === preg_match('#\Acontainers/(?:create|[^/]+/start)\z#', $this->refusedCall);
    }
}
