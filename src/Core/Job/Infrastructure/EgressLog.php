<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Job\Contract\EgressRefusal;
use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Job\Contract\VendorLimit;

// Reads Squid's native access log format (https://wiki.squid-cache.org/Features/LogFormat) and the login gateway's lines about the account beside it, because that is what the proxy's container writes.
final readonly class EgressLog
{
    // The last lines only, because the job decides how much the proxy logs and the orchestrator holds the log in memory.
    public const int LINES = 1000;

    // At most this many distinct refusals reach the ledger, so a job cannot flood it with one event per refused request.
    public const int MAX_REFUSALS = 20;

    private const int MAX_TARGET_BYTES = 255;

    // Printable ASCII targets only, so what the job asked for can always be stored as JSON.
    private const string REFUSAL = '#^\d+\.\d{3} +-?\d+ +\S+ +TCP_DENIED/\d{3} +\d+ +([A-Z]+) +([\x21-\x7E]+) #m';

    // A line of its own from its start, because Squid starts each of its lines with a time and encodes a line end in what the job asked for.
    private const string STANDING = '/^login gateway: the vendor (?:(?<limited>limits the account (?:until (?<end>\d{1,11})|with no end named))|(?<rejected>rejects the login of the account)|answers the account again)$/m';

    public function limitIn(string $log): ?VendorLimit
    {
        $last = $this->lastStandingIn($log);

        if (null === ($last['limited'] ?? null)) {
            return null;
        }

        $end = null === $last['end'] ? null : DateTimeImmutable::createFromFormat('U', $last['end'], new DateTimeZone('UTC'));

        return new VendorLimit($end instanceof DateTimeImmutable ? $end : null);
    }

    public function rejectsTheLoginIn(string $log): bool
    {
        return null !== ($this->lastStandingIn($log)['rejected'] ?? null);
    }

    /**
     * @return list<EgressRefusal>
     */
    public function refusalsIn(string $log, ?HeldLogin $login = null): array
    {
        preg_match_all(self::REFUSAL, $log, $lines, PREG_SET_ORDER);
        $refusals = [];

        foreach ($lines as [, $method, $logged]) {
            // Before the cut, because a cut inside the login would leave its start, which no longer reads as the login.
            $target = $login?->redactedIn($logged) ?? $logged;
            $refusals[$method.' '.$target] ??= new EgressRefusal($method, substr($target, 0, self::MAX_TARGET_BYTES));
        }

        return array_slice(array_values($refusals), 0, self::MAX_REFUSALS);
    }

    // The last word of the job's login gateway (docker/egress-proxy/login-gateway.mjs), because the vendor can answer the account again after a short limit or a passing rejection.
    /**
     * @return array{limited: string|null, end: string|null, rejected: string|null}|null
     */
    private function lastStandingIn(string $log): ?array
    {
        preg_match_all(self::STANDING, $log, $lines, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $last = array_last($lines);

        return null === $last ? null : ['limited' => $last['limited'], 'end' => $last['end'], 'rejected' => $last['rejected']];
    }
}
