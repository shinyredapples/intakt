<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class DockerEngineFailed extends RuntimeException implements ReportableFailure
{
    private const int BUILD_OUTPUT_LINES = 20;

    // Null until a caller set it with withKeySafeReason(), because the message can echo what the engine was sent, a login included, so only this reason may be recorded.
    private function __construct(string $message, private readonly string $refusedCall = '', public readonly ?string $keySafeReason = null)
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

    public static function proxySourcesUnreadable(string $directory, string $reason): self
    {
        return new self(sprintf('The sources of the egress proxy image in %s cannot be read: %s', $directory, $reason));
    }

    // With the command to build it by hand, because an engine without a way to the registries keeps failing here, and with the build's last lines, because the failed step says there what broke.
    public static function proxyImageNotBuilt(string $image, string $reason, string $output = ''): self
    {
        $lines = array_slice(explode("\n", rtrim($output)), -self::BUILD_OUTPUT_LINES);

        return new self(rtrim(sprintf("The egress proxy image %s could not be built. The next job tries again; to build it by hand on the engine's host, run \"%s\" in a checkout of this release. The reason: %s\n%s", $image, ReviewProxyUnavailable::buildCommandOf($image), $reason, implode("\n", $lines))));
    }

    public static function installUnknown(string $file, string $reason): self
    {
        return new self(sprintf('The install id in %s, which labels this install\'s job containers and networks, cannot be used (%s); no job resource is touched without it.', $file, $reason));
    }

    public static function unexpected(string $call): self
    {
        return new self(sprintf('The Docker Engine answered %s with an unexpected body.', $call));
    }

    // A new failure without this one as its cause, because a log prints a cause with its own message; scrubbed, because a reason that is no UTF-8 could not be written to the ledger as JSON.
    public function withKeySafeReason(string $reason): self
    {
        $scrubbed = mb_scrub($reason, 'UTF-8');

        return new self($scrubbed, $this->refusedCall, $scrubbed);
    }

    // Only an engine that answered with a refusal, because one that broke off can have started the job, and a caller must not run it twice.
    public function refusedTheContainer(): bool
    {
        return 1 === preg_match('#\Acontainers/(?:create|[^/]+/start)\z#', $this->refusedCall);
    }
}
