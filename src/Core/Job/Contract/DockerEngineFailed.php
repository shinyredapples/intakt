<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;
use Throwable;

final class DockerEngineFailed extends RuntimeException implements ReportableFailure
{
    private function __construct(string $message, private readonly string $refusedCall = '', ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    public static function unreachable(string $socket, Throwable $previous): self
    {
        return new self(sprintf('The Docker Engine is not reachable at %s: %s', $socket, $previous->getMessage()), previous: $previous);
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
