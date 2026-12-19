<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Infrastructure\DashboardHost;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubRegistry;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Process\Process;

// Runs the image's health script with a stand-in for php, and for curl except against a loopback dashboard that answers late or never, because what is proven here is when the container is called healthy, not the server's answer (CheckServerHealthCommandTest proves the server's health).
#[CoversNothing]
final class HealthcheckScriptTest extends TestCase
{
    // Past the old 4 second cap and inside the 10 second request limit, because a large ledger renders the board that slowly.
    private const int SLOW_BOARD_SECONDS = 5;

    private const string PUBLISHED_PORT = '8080';

    private string $directory;

    private string $receivedHost = '';

    public function testTheHealthCheckFailsWhileTheServerHealthCommandFails(): void
    {
        $process = $this->check(['FAIL_ON' => 'intakt:server:health']);

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('bin/console intakt:server:health', (string) file_get_contents($this->directory.'/calls'));
    }

    public function testTheHealthCheckPointsTheServerHealthCommandAtAMovedAdminApi(): void
    {
        $process = $this->check(['CADDY_ADMIN' => 'localhost:2999']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('admin=http://localhost:2999 bin/console', (string) file_get_contents($this->directory.'/calls'));
    }

    public function testTheHealthCheckChecksTheListenerOfItsOwnServerWhenAnAdminUrlIsSetBesideIt(): void
    {
        $process = $this->check(['CADDY_ADMIN' => 'localhost:2999', 'FRANKENPHP_ADMIN_URL' => 'http://localhost:3000']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('admin=http://localhost:2999 bin/console', (string) file_get_contents($this->directory.'/calls'));
    }

    public function testABarePortInTheMovedAdminApiMeansLocalhost(): void
    {
        $process = $this->check(['CADDY_ADMIN' => ':2999']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('admin=http://localhost:2999 bin/console', (string) file_get_contents($this->directory.'/calls'));
    }

    public function testWithoutAMovedAdminApiTheServerHealthCommandReadsTheDefaultListener(): void
    {
        $process = $this->check([]);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('admin=http://localhost:2019 bin/console', (string) file_get_contents($this->directory.'/calls'));
    }

    #[DataProvider('listenersBesideAStaleAdminUrl')]
    public function testTheHealthCheckIgnoresAStaleAdminUrlForEveryListener(false|string $listener, string $expected): void
    {
        $process = $this->check(['CADDY_ADMIN' => $listener, 'FRANKENPHP_ADMIN_URL' => 'http://localhost:3000']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('admin=http://'.$expected.' bin/console', (string) file_get_contents($this->directory.'/calls'));
    }

    /**
     * @return iterable<string, array{false|string, string}>
     */
    public static function listenersBesideAStaleAdminUrl(): iterable
    {
        yield 'an explicit host' => ['localhost:2999', 'localhost:2999'];
        yield 'a bare port' => [':2999', 'localhost:2999'];
        yield 'the default listener' => [false, 'localhost:2019'];
        yield 'an empty listener setting' => ['', 'localhost:2019'];
    }

    public function testTheHealthCheckStaysGreenWhileASlowBoardStillAnswers(): void
    {
        $dashboard = $this->listen();
        $process = $this->startWithRealCurl($dashboard);

        $request = $this->accept($dashboard);
        sleep(self::SLOW_BOARD_SECONDS);
        fwrite($request, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nboard");
        fclose($request);
        $process->wait();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getOutput());
        self::assertSame('Host: localhost:'.self::PUBLISHED_PORT, $this->receivedHost);
    }

    public function testTheHealthCheckTurnsRedWhenTheDashboardNeverAnswers(): void
    {
        $dashboard = $this->listen();
        $process = $this->startWithRealCurl($dashboard);

        $request = $this->accept($dashboard);
        $process->wait();
        fclose($request);

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('timed out', $process->getErrorOutput());
        self::assertSame('Host: localhost:'.self::PUBLISHED_PORT, $this->receivedHost);
    }

    public function testTheHealthCheckFailsBeforeTheSampleIsSeededEvenWhenTheDashboardAnswers(): void
    {
        $process = $this->check(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample']);

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('not seeded', $process->getErrorOutput());
    }

    public function testTheHealthCheckBootsNoConsoleBeforeTheSampleIsSeeded(): void
    {
        $this->check(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample']);

        self::assertFileDoesNotExist($this->directory.'/calls', 'the health check called the console or the board before the seed');
    }

    public function testTheHealthCheckBootsNoConsoleWhileTheStartBuildsTheContainer(): void
    {
        new Filesystem()->touch($this->directory.'/var/booting');

        $process = $this->check([]);

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('still building the container', $process->getErrorOutput());
        self::assertFileDoesNotExist($this->directory.'/calls', 'the health check called the console or the board during the rebuild');
    }

    public function testTheHealthCheckBootsNoConsoleWhileTheDemoStartBuildsTheContainer(): void
    {
        $filesystem = new Filesystem();
        $filesystem->touch($this->directory.'/var/booting');
        $filesystem->touch($this->directory.'/var/sample-ready');

        $process = $this->check(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample']);

        self::assertNotSame(0, $process->getExitCode());
        self::assertFileDoesNotExist($this->directory.'/calls', 'the health check called the console or the board during the rebuild');
    }

    public function testTheHealthCheckPassesOnceTheDashboardAnswersAndTheSeedHasFinished(): void
    {
        new Filesystem()->touch($this->directory.'/var/sample-ready');

        $process = $this->check(['INTAKT_SAMPLE_REPOSITORY' => '/data/sample']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    public function testTheHealthCheckPassesWithoutASampleOnceTheServerAndTheDashboardAnswer(): void
    {
        $process = $this->check([]);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    public function testTheHealthCheckCallsTheServerPortWithThePublishedPortAsHost(): void
    {
        $process = $this->check(['SERVER_PORT' => '7781', 'DASHBOARD_PORT' => '8080']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $calls = (string) file_get_contents($this->directory.'/calls');
        self::assertStringContainsString('-H Host: localhost:8080 http://localhost:7781/', $calls);
        self::assertStringNotContainsString('8080/', $calls);
    }

    public function testWithBothPortsAtTheirDefaultTheHealthCheckCallsLocalhost7781AsBefore(): void
    {
        $process = $this->check(['SERVER_PORT' => false, 'DASHBOARD_PORT' => false]);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('-H Host: localhost:7781 http://localhost:7781/', (string) file_get_contents($this->directory.'/calls'));
    }

    #[DataProvider('publicHubsOnAnotherHost')]
    public function testTheBoardRequestNamesTheHostOfAPublicHubOnAnotherHost(string $publicHub, string $expected): void
    {
        $process = $this->check(['MERCURE_PUBLIC_URL' => $publicHub]);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('-H Host: '.$expected.' http://localhost:7781/', (string) file_get_contents($this->directory.'/calls'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function publicHubsOnAnotherHost(): iterable
    {
        yield 'a hub on another host' => ['http://intakt.example/.well-known/mercure', 'intakt.example'];
        yield 'a hub on another host and port' => ['https://intakt.example:8443/.well-known/mercure?x=1', 'intakt.example:8443'];
        yield 'a hub without a scheme' => ['//intakt.example/.well-known/mercure', 'intakt.example'];
    }

    public function testTheRealBoardRequestArrivesWithTheHostOfThePublicHub(): void
    {
        $dashboard = $this->listen();
        $process = $this->startWithRealCurl($dashboard, ['MERCURE_PUBLIC_URL' => 'http://intakt.example/.well-known/mercure']);

        $request = $this->accept($dashboard);
        fwrite($request, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nboard");
        fclose($request);
        $process->wait();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('Host: intakt.example', $this->receivedHost);
    }

    #[DataProvider('publicHubsOfTheDefaultInstall')]
    public function testTheDefaultInstallStillChecksTheLocalDashboardAddress(false|string $publicHub): void
    {
        $process = $this->check(['MERCURE_PUBLIC_URL' => $publicHub]);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('-H Host: localhost:7781 http://localhost:7781/', (string) file_get_contents($this->directory.'/calls'));
    }

    /**
     * @return iterable<string, array{false|string}>
     */
    public static function publicHubsOfTheDefaultInstall(): iterable
    {
        yield 'no public hub URL' => [false];
        yield 'an empty public hub URL' => [''];
        yield 'the default public hub URL' => ['http://localhost:7781/.well-known/mercure'];
        yield 'a hub on localhost without a port' => ['http://localhost/.well-known/mercure'];
        yield 'a hub on localhost in capitals' => ['http://LOCALHOST:7781/.well-known/mercure'];
        yield 'a URL without a host' => ['/.well-known/mercure'];
    }

    // The dashboard must also answer the request, or the check turns red; a hub on another host is listed in DASHBOARD_HOSTS, as a reverse proxy needs anyway.
    #[DataProvider('publicHubs')]
    public function testTheHubGrantsItsCookieToTheBoardRequestOfTheHealthCheck(false|string $publicHub, string $listedHost): void
    {
        $process = $this->check(['DASHBOARD_PORT' => self::PUBLISHED_PORT, 'MERCURE_PUBLIC_URL' => $publicHub]);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        preg_match('/-H Host: (\S+) http:/', (string) file_get_contents($this->directory.'/calls'), $sent);
        $host = $sent[1] ?? '';
        self::assertNotSame('', $host, 'the health check sent no Host header');
        $request = Request::create('http://'.$host.'/');
        $tokens = self::createStub(TokenFactoryInterface::class);
        $tokens->method('create')->willReturn('token');
        $hub = new Hub('http://localhost:7781/.well-known/mercure', new StaticTokenProvider('token'), $tokens, false === $publicHub ? null : $publicHub, cookieName: 'mercure_access_token');

        $cookie = new Authorization(new HubRegistry($hub))->createCookie($request);

        self::assertSame('token', $cookie->getValue());
        self::assertTrue(new DashboardHost((int) self::PUBLISHED_PORT, [$listedHost])->isNamedBy($request), $host);
    }

    /**
     * @return iterable<string, array{false|string, string}>
     */
    public static function publicHubs(): iterable
    {
        yield 'no public hub URL' => [false, ''];
        yield 'the default public hub URL' => ['http://localhost:'.self::PUBLISHED_PORT.'/.well-known/mercure', ''];
        yield 'a hub on another host' => ['http://intakt.example/.well-known/mercure', 'intakt.example'];
        yield 'a hub on another host and port' => ['https://intakt.example:8443/.well-known/mercure?x=1', 'intakt.example:8443'];
        yield 'a hub on another host in capitals' => ['HTTP://Intakt.Example/.well-known/mercure', 'intakt.example'];
        yield 'a hub with user info' => ['http://user@intakt.example/.well-known/mercure', 'intakt.example'];
        yield 'a hub without a scheme' => ['//intakt.example/.well-known/mercure', 'intakt.example'];
        yield 'a hub without a scheme and a URL in its query' => ['//intakt.example/.well-known/mercure?redirect=https://other.example/', 'intakt.example'];
        yield 'a hub on the IPv4 loopback address' => ['http://127.0.0.1:7781/.well-known/mercure', ''];
        yield 'a hub on the IPv6 loopback address' => ['http://[::1]:7781/.well-known/mercure', ''];
        yield 'a hub on another IPv6 address without a port' => ['http://[2001:db8::1]/.well-known/mercure', '[2001:db8::1]'];
        yield 'a URL without a host' => ['/.well-known/mercure', ''];
    }

    #[DataProvider('publicHubsOnALoopbackAddress')]
    public function testTheBoardRequestNamesTheLoopbackAddressOfThePublicHubOnThePublishedPort(string $publicHub, string $expected): void
    {
        $process = $this->check(['DASHBOARD_PORT' => self::PUBLISHED_PORT, 'MERCURE_PUBLIC_URL' => $publicHub]);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('-H Host: '.$expected.' http://localhost:7781/', (string) file_get_contents($this->directory.'/calls'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function publicHubsOnALoopbackAddress(): iterable
    {
        yield 'the IPv4 loopback address' => ['http://127.0.0.1:'.self::PUBLISHED_PORT.'/.well-known/mercure', '127.0.0.1:'.self::PUBLISHED_PORT];
        yield 'the IPv4 loopback address on another port' => ['http://127.0.0.1:9000/.well-known/mercure', '127.0.0.1:'.self::PUBLISHED_PORT];
        yield 'the IPv6 loopback address without a port' => ['http://[::1]/.well-known/mercure', '[::1]:'.self::PUBLISHED_PORT];
    }

    public function testAHubOnLocalhostFollowsThePublishedDashboardPort(): void
    {
        $process = $this->check(['DASHBOARD_PORT' => self::PUBLISHED_PORT, 'MERCURE_PUBLIC_URL' => 'http://localhost:'.self::PUBLISHED_PORT.'/.well-known/mercure']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('-H Host: localhost:'.self::PUBLISHED_PORT.' http://localhost:7781/', (string) file_get_contents($this->directory.'/calls'));
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-healthcheck-'.bin2hex(random_bytes(6));
        $filesystem = new Filesystem();
        $filesystem->dumpFile($this->directory.'/stubs/curl', "#!/bin/bash\necho \"\$*\" >> \"\$CALLS\"\n[[ \" \$* \" == *\" \$FAIL_ON \"* ]] && exit 22\nexit 0\n");
        $filesystem->dumpFile($this->directory.'/stubs/php', "#!/bin/bash\necho \"admin=\${FRANKENPHP_ADMIN_URL:-} \$*\" >> \"\$CALLS\"\n[[ \" \$* \" == *\" \$FAIL_ON \"* ]] && exit 1\nexit 0\n");
        $filesystem->chmod([$this->directory.'/stubs/curl', $this->directory.'/stubs/php'], 0755);
        $filesystem->mkdir($this->directory.'/var');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    /**
     * @param array<string, false|string> $environment
     */
    private function check(array $environment): Process
    {
        $process = $this->healthcheck($environment);
        $process->run();

        return $process;
    }

    /**
     * @param array<string, false|string> $environment
     */
    private function healthcheck(array $environment): Process
    {
        return new Process([dirname(__DIR__, 4).'/docker/healthcheck.sh'], $this->directory, [
            'PATH' => $this->directory.'/stubs:'.getenv('PATH'),
            'CALLS' => $this->directory.'/calls',
            'SERVER_PORT' => '7781',
            'DASHBOARD_PORT' => '7781',
            'CADDY_ADMIN' => false,
            'FRANKENPHP_ADMIN_URL' => false,
            'INTAKT_SAMPLE_REPOSITORY' => false,
            'MERCURE_PUBLIC_URL' => false,
            'FAIL_ON' => '-none-',
            ...$environment,
        ]);
    }

    /**
     * @return resource
     */
    private function listen()
    {
        // Port 0 lets the system pick a port this socket then holds, so the probe cannot reach another server.
        $dashboard = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        self::assertIsResource($dashboard, (string) $message);

        return $dashboard;
    }

    /**
     * @param resource                    $dashboard
     * @param array<string, false|string> $environment
     */
    private function startWithRealCurl($dashboard, array $environment = []): Process
    {
        new Filesystem()->remove($this->directory.'/stubs/curl');
        $port = (string) parse_url('tcp://'.stream_socket_get_name($dashboard, false), PHP_URL_PORT);
        $process = $this->healthcheck(['SERVER_PORT' => $port, 'DASHBOARD_PORT' => self::PUBLISHED_PORT, ...$environment]);
        $process->start();

        return $process;
    }

    /**
     * @param resource $dashboard
     *
     * @return resource
     */
    private function accept($dashboard)
    {
        $request = stream_socket_accept($dashboard, 10);
        self::assertIsResource($request, 'the health check did not call the dashboard');
        $headers = '';
        while (!str_contains($headers, "\r\n\r\n") && false !== ($line = fgets($request))) {
            $headers .= $line;
        }

        preg_match('/^Host: [^\r]*/m', $headers, $host);
        $this->receivedHost = $host[0] ?? '';

        return $request;
    }
}
