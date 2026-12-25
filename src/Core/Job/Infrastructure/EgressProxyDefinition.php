<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobServices;
use Intakt\Core\Job\Contract\JobSpec;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The whole Squid config travels in the proxy's environment, so the image holds no policy that could drift from this one.
final readonly class EgressProxyDefinition
{
    public const string ALIAS = EgressLogin::PROXY;
    public const int PORT = 3128;

    // The engine's default network, so the proxy, and only the proxy, has a route out of the job's internal network.
    private const string OUTSIDE = 'bridge';
    private const string CONFIG_DIRECTORY = '/run/squid';
    // The proxy user's ids, pinned in docker/egress-proxy/Dockerfile, so the tmpfs Docker creates for root is the proxy's own.
    public const int PROXY_UID = 13;
    public const int PROXY_GID = 13;

    // Fixed, so the traffic of a job cannot grow its proxy, which keeps no disk cache.
    private const int MEMORY_BYTES = 256 * 1024 * 1024;

    private const int SECOND_NS = 1_000_000_000;

    public function __construct(
        #[Autowire(param: JobServices::EGRESS_PROXY_IMAGE)]
        private string $image,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function of(JobSpec $spec, string $network): array
    {
        return [
            'Image' => $this->image,
            'Env' => ['INTAKT_EGRESS_SQUID_CONF='.$this->squidConfigOf($spec->egress), ...$this->gatewayEnvironmentOf($spec->egress->login)],
            'Labels' => [JobServices::JOB_LABEL => $spec->id->value],
            // Healthy once Squid, and the login gateway of a job that has one, accept a connection on their ports, checked with bash's /dev/tcp because the image has no HTTP client; the start interval needs Engine API 1.44.
            'Healthcheck' => [
                'Test' => ['CMD', 'bash', '-c', $this->healthCheckOf($spec->egress->login)],
                'Interval' => 30 * self::SECOND_NS,
                'Timeout' => self::SECOND_NS,
                'Retries' => 3,
                'StartPeriod' => 30 * self::SECOND_NS,
                'StartInterval' => self::SECOND_NS / 4,
            ],
            'HostConfig' => [
                'ReadonlyRootfs' => true,
                'Tmpfs' => [self::CONFIG_DIRECTORY => sprintf('rw,nosuid,nodev,noexec,uid=%d,gid=%d,mode=0700', self::PROXY_UID, self::PROXY_GID)],
                'Memory' => self::MEMORY_BYTES,
                'MemorySwap' => self::MEMORY_BYTES,
                'NetworkMode' => self::OUTSIDE,
                'CapDrop' => ['ALL'],
                'SecurityOpt' => ['no-new-privileges'],
            ],
            'NetworkingConfig' => ['EndpointsConfig' => [self::OUTSIDE => (object) [], $network => ['Aliases' => [self::ALIAS]]]],
        ];
    }

    // The one place that reads the login: this container runs nothing of the job, and only TLS to the one host carries it on.
    /**
     * @return list<string>
     */
    private function gatewayEnvironmentOf(?EgressLogin $login): array
    {
        if (!$login instanceof EgressLogin) {
            return [];
        }

        return [
            'INTAKT_EGRESS_LOGIN_PORT='.EgressLogin::PORT,
            'INTAKT_EGRESS_LOGIN_UPSTREAM=https://'.$login->host,
            'INTAKT_EGRESS_LOGIN_PASS='.$login->pass,
            'INTAKT_EGRESS_LOGIN_TOKEN='.$login->token(),
        ];
    }

    private function healthCheckOf(?EgressLogin $login): string
    {
        $ports = $login instanceof EgressLogin ? [self::PORT, EgressLogin::PORT] : [self::PORT];

        return implode(' && ', array_map(static fn (int $port): string => sprintf('exec 3<>/dev/tcp/127.0.0.1/%d', $port), $ports));
    }

    // Everything but a TLS tunnel to an allowlisted host falls through to deny all, so the proxy denies by default; only denials are logged, so allowed traffic and the health check's connections from localhost cannot push them out of the log.
    public function squidConfigOf(JobEgress $egress): string
    {
        return implode(PHP_EOL, [
            'http_port '.self::PORT,
            'acl intakt_allowed dstdomain -n '.implode(' ', [...$egress->hosts]),
            'acl intakt_tls port 443',
            'acl intakt_connect method CONNECT',
            'http_access allow intakt_connect intakt_tls intakt_allowed',
            'http_access deny all',
            'access_log none intakt_connect intakt_tls intakt_allowed',
            'access_log none localhost',
            'access_log stdio:/dev/stdout logformat=squid',
            'cache_log /dev/stderr',
            'cache deny all',
            'pid_filename none',
            'netdb_filename none',
            'coredump_dir '.self::CONFIG_DIRECTORY,
            'visible_hostname '.self::ALIAS,
        ]).PHP_EOL;
    }
}
