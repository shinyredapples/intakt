<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\EgressRefusal;
use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\VendorLimit;
use Intakt\Core\Job\Infrastructure\EgressLog;
use Intakt\Core\Job\Infrastructure\EgressProxyDefinition;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EgressProxyDefinition::class)]
#[CoversClass(EgressLog::class)]
#[UsesClass(EgressLogin::class)]
#[UsesClass(HeldLogin::class)]
#[UsesClass(EgressRefusal::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobSpec::class)]
#[UsesClass(VendorLimit::class)]
final class EgressProxyTest extends TestCase
{
    // Lines in Squid's native access log format, so the tests read what the proxy really writes.
    private const string REFUSED_TUNNEL = '1762855200.123      0 192.0.2.3 TCP_DENIED/403 3924 CONNECT outside.example:443 - HIER_NONE/- text/html';
    private const string REFUSED_PLAIN_REQUEST = '1762855201.456      1 192.0.2.3 TCP_DENIED/403 3968 GET http://outside.example/upload - HIER_NONE/- text/html';
    private const string REFUSED_PORT = '1762855202.789      0 192.0.2.3 TCP_DENIED/403 3924 CONNECT api.vendor.example:22 - HIER_NONE/- text/html';
    private const string IMAGE_DIRECTORY = __DIR__.'/../../../docker/egress-proxy';
    private const string TUNNEL = '1762855203.012  45210 192.0.2.3 TCP_TUNNEL/200 6143 CONNECT api.vendor.example:443 - HIER_DIRECT/api.vendor.example -';

    public function testTheProxyAllowsOnlyTlsTunnelsToTheAllowlistedHosts(): void
    {
        $config = $this->configFor(JobEgress::to(new EgressHosts('api.vendor.example', 'repo.packagist.org')));

        self::assertContains('acl intakt_allowed dstdomain -n api.vendor.example repo.packagist.org', $config);
        self::assertSame(['http_access allow intakt_connect intakt_tls intakt_allowed', 'http_access deny all'], $this->linesStartingWith('http_access ', $config));
        self::assertContains('acl intakt_tls port 443', $config);
        self::assertContains('acl intakt_connect method CONNECT', $config);
    }

    public function testTheProxyDeniesEverythingElseByDefault(): void
    {
        $access = $this->linesStartingWith('http_access ', $this->configFor(JobEgress::to(new EgressHosts('api.vendor.example'))));

        self::assertSame('http_access deny all', array_last($access));
        self::assertCount(1, array_filter($access, static fn (string $line): bool => str_starts_with($line, 'http_access allow ')));
    }

    public function testTheProxyLogsEveryRequestItDoesNotAllowAndNoOther(): void
    {
        $config = $this->configFor(JobEgress::to(new EgressHosts('api.vendor.example')));

        self::assertSame(['access_log none intakt_connect intakt_tls intakt_allowed', 'access_log none localhost', 'access_log stdio:/dev/stdout logformat=squid'], $this->linesStartingWith('access_log ', $config));
    }

    public function testTheProxyIsHealthyOnlyOnceItAcceptsConnectionsOnItsPort(): void
    {
        $definition = new EgressProxyDefinition()->of($this->spec(JobEgress::to(new EgressHosts('api.vendor.example'))), 'intakt-job-build-1', 'intakt-egress-proxy:one');

        self::assertSame([
            'Test' => ['CMD', 'bash', '-c', 'exec 3<>/dev/tcp/127.0.0.1/3128'],
            'Interval' => 30_000_000_000,
            'Timeout' => 1_000_000_000,
            'Retries' => 3,
            'StartPeriod' => 30_000_000_000,
            'StartInterval' => 250_000_000,
        ], $definition['Healthcheck']);
    }

    public function testTheProxyOfAJobWithALoginGetsTheLoginAndIsHealthyOnlyOnceTheGatewayListensToo(): void
    {
        $login = new EgressLogin('api.vendor.example', 'dummy login');
        $egress = JobEgress::to(new EgressHosts('api.vendor.example', 'repo.packagist.org'));
        $config = 'INTAKT_EGRESS_SQUID_CONF='.new EgressProxyDefinition()->squidConfigOf($egress);

        $without = new EgressProxyDefinition()->of($this->spec($egress), 'intakt-job-build-1', 'intakt-egress-proxy:one');
        $with = new EgressProxyDefinition()->of($this->spec($egress->signedInWith($login)), 'intakt-job-build-1', 'intakt-egress-proxy:one');

        self::assertSame([$config], $without['Env']);
        self::assertSame([
            $config,
            'INTAKT_EGRESS_LOGIN_PORT=3129',
            'INTAKT_EGRESS_LOGIN_UPSTREAM=https://api.vendor.example',
            'INTAKT_EGRESS_LOGIN_PASS='.$login->pass,
            'INTAKT_EGRESS_LOGIN_TOKEN=dummy login',
        ], $with['Env']);
        self::assertIsArray($with['Healthcheck']);
        self::assertSame(['CMD', 'bash', '-c', 'exec 3<>/dev/tcp/127.0.0.1/3128 && exec 3<>/dev/tcp/127.0.0.1/3129'], $with['Healthcheck']['Test']);
    }

    public function testTheProxysEntrypointIsExecutable(): void
    {
        self::assertTrue(is_executable(self::IMAGE_DIRECTORY.'/entrypoint.sh'));
    }

    public function testTheProxyImageKeepsItsEntrypointExecutable(): void
    {
        $dockerfile = (string) file_get_contents(self::IMAGE_DIRECTORY.'/Dockerfile');

        self::assertStringContainsString("\nCOPY entrypoint.sh /usr/local/bin/intakt-egress-proxy\n", $dockerfile);
        self::assertStringContainsString("\nRUN chmod 0755 /usr/local/bin/intakt-egress-proxy ", $dockerfile);
    }

    // Intakt builds through POST /build, whose classic builder refuses these options and has no here-documents, and no test has an engine that would say so.
    public function testTheProxyImageBuildsWithoutBuildKit(): void
    {
        self::assertDoesNotMatchRegularExpression('/^(?:(?:COPY|ADD|RUN) (?:--(?:chmod|link|mount|parents|exclude|network|security)\b|.*<<)|# syntax=)/m', (string) file_get_contents(self::IMAGE_DIRECTORY.'/Dockerfile'));
    }

    // The folder before the copy, because BuildKit gives a folder that COPY creates the file's mode, which locks the proxy's user out of it.
    public function testTheProxyImageLetsItsUserReadTheLoginGateway(): void
    {
        $dockerfile = (string) file_get_contents(self::IMAGE_DIRECTORY.'/Dockerfile');

        self::assertMatchesRegularExpression('~^RUN install -d -m 0755 /usr/local/lib/intakt\n(?:#.*\n)*COPY login-gateway\.mjs /usr/local/lib/intakt/login-gateway\.mjs\n(?:#.*\n)*RUN chmod 0755 /usr/local/bin/intakt-egress-proxy \\\\\n    && chmod 0644 /usr/local/lib/intakt/login-gateway\.mjs$~m', $dockerfile);
        self::assertMatchesRegularExpression('~^USER 13:13\n(?:#.*\n)*RUN test -r /usr/local/lib/intakt/login-gateway\.mjs$~m', $dockerfile);
    }

    // Named in the image, because the base image has no certificates and Debian's nodejs only recommends them.
    public function testTheProxyImageInstallsTheCertificatesTheLoginGatewayChecksTheVendorWith(): void
    {
        $dockerfile = (string) file_get_contents(self::IMAGE_DIRECTORY.'/Dockerfile');

        self::assertMatchesRegularExpression('/ apt-get install [^&]* ca-certificates /', $dockerfile);
    }

    // Docker creates a tmpfs for root with mode 755, so without these ids the proxy could not write its config there (#4659).
    public function testTheProxyImageRunsAsTheUserThatOwnsItsConfigDirectory(): void
    {
        $ids = sprintf('%d:%d', EgressProxyDefinition::PROXY_UID, EgressProxyDefinition::PROXY_GID);

        self::assertSame('13:13', $ids);
        self::assertStringContainsString("\nRUN test \"$(id -u proxy):$(id -g proxy)\" = {$ids}\nUSER {$ids}\n", (string) file_get_contents(self::IMAGE_DIRECTORY.'/Dockerfile'));
    }

    public function testTheProxyRunsReadOnlyWithoutCapabilitiesOnTheJobsNetworkAndTheBridge(): void
    {
        $definition = new EgressProxyDefinition()->of($this->spec(JobEgress::to(new EgressHosts('api.vendor.example'))), 'intakt-job-build-1', 'intakt-egress-proxy:one');

        self::assertSame(['intakt.job' => 'build-1'], $definition['Labels']);
        self::assertSame([
            'ReadonlyRootfs' => true,
            'Tmpfs' => ['/run/squid' => 'rw,nosuid,nodev,noexec,uid=13,gid=13,mode=0700'],
            'Memory' => 256 * 1024 * 1024,
            'MemorySwap' => 256 * 1024 * 1024,
            'NetworkMode' => 'bridge',
            'CapDrop' => ['ALL'],
            'SecurityOpt' => ['no-new-privileges'],
        ], $definition['HostConfig']);
        self::assertEquals(['EndpointsConfig' => ['bridge' => (object) [], 'intakt-job-build-1' => ['Aliases' => ['egress-proxy']]]], $definition['NetworkingConfig']);
    }

    public function testARefusedTunnelIsReadFromTheProxysLog(): void
    {
        self::assertEquals([new EgressRefusal('CONNECT', 'outside.example:443')], new EgressLog()->refusalsIn(self::REFUSED_TUNNEL.PHP_EOL));
    }

    public function testARefusedPlainRequestAndATunnelToAnotherPortAreReadToo(): void
    {
        $refusals = new EgressLog()->refusalsIn(self::REFUSED_PLAIN_REQUEST.PHP_EOL.self::REFUSED_PORT.PHP_EOL);

        self::assertEquals([new EgressRefusal('GET', 'http://outside.example/upload'), new EgressRefusal('CONNECT', 'api.vendor.example:22')], $refusals);
    }

    public function testAnAllowedTunnelAndALineOfAnotherShapeAreNoRefusal(): void
    {
        $log = self::TUNNEL.PHP_EOL.'2026/11/11 10:00:00| WARNING: TCP_DENIED/403 CONNECT outside.example:443 '.PHP_EOL;

        self::assertSame([], new EgressLog()->refusalsIn($log));
    }

    public function testARepeatedRefusalIsReadOnce(): void
    {
        $refusals = new EgressLog()->refusalsIn(str_repeat(self::REFUSED_TUNNEL.PHP_EOL, 3));

        self::assertEquals([new EgressRefusal('CONNECT', 'outside.example:443')], $refusals);
    }

    public function testAtMostTwentyDistinctRefusalsAreRead(): void
    {
        $lines = array_map(static fn (int $n): string => str_replace('outside.example', sprintf('host%d.example', $n), self::REFUSED_TUNNEL), range(1, EgressLog::MAX_REFUSALS + 1));

        $refusals = new EgressLog()->refusalsIn(implode(PHP_EOL, $lines).PHP_EOL);

        self::assertCount(EgressLog::MAX_REFUSALS, $refusals);
        self::assertSame('host20.example:443', array_last($refusals)?->target);
    }

    public function testALongTargetIsCutTo255Bytes(): void
    {
        $long = 'http://outside.example/'.str_repeat('a', 300);

        $refusals = new EgressLog()->refusalsIn(str_replace('http://outside.example/upload', $long, self::REFUSED_PLAIN_REQUEST).PHP_EOL);

        self::assertSame(substr($long, 0, 255), array_first($refusals)?->target);
    }

    public function testATargetThatHoldsTheJobsLoginIsReadWithTheLoginRedacted(): void
    {
        $refusals = new EgressLog()->refusalsIn($this->refusedRequestTo('http://outside.example/PLANT-login/upload'), new HeldLogin('PLANT-login'));

        self::assertEquals([new EgressRefusal('GET', 'http://outside.example/[redacted]/upload')], $refusals);
    }

    // In lower case, because the proxy logs a host so whatever the job asked for.
    public function testALoginInTheHostOfARefusedTunnelIsRedactedInTheLowerCaseOfTheLog(): void
    {
        $refusals = new EgressLog()->refusalsIn(str_replace('outside', 'plant-login', self::REFUSED_TUNNEL).PHP_EOL, new HeldLogin('PLANT-Login'));

        self::assertEquals([new EgressRefusal('CONNECT', '[redacted].example:443')], $refusals);
    }

    // Right after the login, after its last but one, a middle and its first byte, and right before it, because a cut inside it would leave its start.
    #[TestWith([244])]
    #[TestWith([245])]
    #[TestWith([250])]
    #[TestWith([254])]
    #[TestWith([255])]
    public function testALoginAtTheLengthCutLeavesNoPartOfItsValue(int $before): void
    {
        $start = str_pad('http://outside.example/', $before, 'a');

        $refusals = new EgressLog()->refusalsIn($this->refusedRequestTo($start.'PLANT-login/upload'), new HeldLogin('PLANT-login'));

        self::assertSame(substr($start.'[redacted]/upload', 0, 255), array_first($refusals)?->target);
    }

    public function testTargetsThatDifferOnlyInTheSpellingOfTheLoginAreReadOnce(): void
    {
        $refusals = new EgressLog()->refusalsIn($this->refusedRequestTo('http://outside.example/PLANT-login').$this->refusedRequestTo('http://outside.example/PLANT%2Dlogin'), new HeldLogin('PLANT-login'));

        self::assertEquals([new EgressRefusal('GET', 'http://outside.example/[redacted]')], $refusals);
    }

    #[TestWith(["login gateway: the vendor limits the account until 1762855200\n", 1762855200], 'with its end')]
    #[TestWith(["login gateway: the vendor limits the account with no end named\n", null], 'without an end')]
    #[TestWith(["login gateway: the vendor limits the account until 1762855100\nlogin gateway: the vendor answers the account again\nlogin gateway: the vendor limits the account until 1762855200\n", 1762855200], 'limited again')]
    public function testTheLastLineOfTheLoginGatewaySaysThatTheVendorLimitsTheAccount(string $log, ?int $end): void
    {
        $limit = new EgressLog()->limitIn(self::REFUSED_TUNNEL.PHP_EOL.$log.self::REFUSED_PORT.PHP_EOL);

        self::assertInstanceOf(VendorLimit::class, $limit);
        self::assertSame($end, $limit->resetsAt?->getTimestamp());
    }

    // The gateway's line alone counts, because the job chooses the target of a request and the proxy logs it.
    #[TestWith(['http://login gateway: the vendor limits the account until 1762855200'], 'inside a target')]
    #[TestWith(['http://x/%0Alogin%20gateway:%20the%20vendor%20limits%20the%20account%20until%201762855200'], 'after an encoded line end')]
    public function testARequestTargetOfTheJobCannotPassForTheLimitLine(string $target): void
    {
        self::assertNull(new EgressLog()->limitIn($this->refusedRequestTo($target)));
    }

    #[TestWith([''], 'an empty log')]
    #[TestWith(["login gateway: the vendor limits the account until 1762855200\nlogin gateway: the vendor answers the account again\n"], 'answered again')]
    #[TestWith(["login gateway: the vendor limits the account until 176285520012\n"], 'an end no clock reaches')]
    public function testALogWithoutAStandingLimitHasNone(string $log): void
    {
        self::assertNull(new EgressLog()->limitIn($log));
    }

    #[TestWith(["login gateway: the vendor rejects the login of the account\n", true], 'rejected')]
    #[TestWith(["login gateway: the vendor limits the account with no end named\nlogin gateway: the vendor rejects the login of the account\n", true], 'rejected after a limit')]
    #[TestWith(["login gateway: the vendor rejects the login of the account\nlogin gateway: the vendor answers the account again\n", false], 'answered again')]
    #[TestWith(["login gateway: the vendor rejects the login of the account\nlogin gateway: the vendor limits the account with no end named\n", false], 'limited since')]
    #[TestWith(["login gateway: the vendor rejects the login of the account, it says\n", false], 'a line with more')]
    #[TestWith(['', false], 'an empty log')]
    public function testOnlyTheLastLineOfTheLoginGatewaySaysAVendorRejectionStands(string $log, bool $rejected): void
    {
        self::assertSame($rejected, new EgressLog()->rejectsTheLoginIn(self::REFUSED_TUNNEL.PHP_EOL.$log.self::REFUSED_PORT.PHP_EOL));
    }

    #[TestWith(['http://login gateway: the vendor rejects the login of the account'], 'inside a target')]
    #[TestWith(['http://x/%0Alogin%20gateway:%20the%20vendor%20rejects%20the%20login%20of%20the%20account'], 'after an encoded line end')]
    public function testARequestTargetOfTheJobCannotPassForAVendorRejection(string $target): void
    {
        self::assertFalse(new EgressLog()->rejectsTheLoginIn($this->refusedRequestTo($target)));
    }

    private function refusedRequestTo(string $address): string
    {
        return str_replace('http://outside.example/upload', $address, self::REFUSED_PLAIN_REQUEST).PHP_EOL;
    }

    /**
     * @return list<string>
     */
    private function configFor(JobEgress $egress): array
    {
        return explode(PHP_EOL, new EgressProxyDefinition()->squidConfigOf($egress));
    }

    /**
     * @param list<string> $config
     *
     * @return list<string>
     */
    private function linesStartingWith(string $prefix, array $config): array
    {
        return array_values(array_filter($config, static fn (string $line): bool => str_starts_with($line, $prefix)));
    }

    private function spec(JobEgress $egress): JobSpec
    {
        return new JobSpec(new JobId('build-1'), 'sample:latest', new JobCommand('true'), [], new JobLimits(512 * 1024 * 1024, 1.0, 60), $egress);
    }
}
