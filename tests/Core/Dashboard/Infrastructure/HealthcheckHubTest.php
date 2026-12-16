<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\ProjectCopy;
use Intakt\Tests\Support\WorkerPorts;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\ImportMap\RemotePackageStorage;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

// Against a running FrankenPHP whose listening port differs from the dashboard port, because that is how the image runs when the owner publishes `-p 127.0.0.1:8080:7781`.
#[Group('hub')]
#[CoversNothing]
final class HealthcheckHubTest extends TestCase
{
    private const string SECRET = 'a-test-key-that-is-at-least-thirty-two-bytes-long';

    private const int SECONDS_TO_WAIT = 60;

    private const string PUBLISHED_PORT = '8080';

    private const array PUBLIC_HUB_ON_ITS_OWN_HOST = [
        'MERCURE_PUBLIC_URL' => 'http://intakt.example/.well-known/mercure',
        'DASHBOARD_HOSTS' => 'intakt.example',
    ];

    private const string WITHOUT_LIVE_UPDATES = 'rendered without live updates';

    private const string MARKER_PATH = '/the-log-has-caught-up';

    private Process $server;

    /** @var array<string, string> */
    private array $settings = [];

    private string $directory;

    private string $project;

    private string $port;

    private string $admin;

    public function testTheHealthCheckPassesAgainstAServerWhoseListeningPortDiffersFromTheDashboardPort(): void
    {
        $this->start();

        $process = $this->healthCheck();

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertSame("healthy\n", $process->getOutput());
    }

    public function testTheServerAnswersARequestOnItsPortWithTheHostOfTheDashboardPort(): void
    {
        $this->start();

        $response = HttpClient::create()->request('GET', 'http://localhost:'.$this->port.'/', ['headers' => ['Host' => 'localhost:'.self::PUBLISHED_PORT]]);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testTheHealthCheckLogsNoBoardWithoutLiveUpdatesWhenThePublicHubHasItsOwnHost(): void
    {
        $this->start(self::PUBLIC_HUB_ON_ITS_OWN_HOST);

        $process = $this->healthCheck();

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringNotContainsString(self::WITHOUT_LIVE_UPDATES, $this->serverLogUpToAMarker());
    }

    public function testAVisitorOnAnotherHostThanThePublicHubStillLogsTheBoardWithoutLiveUpdates(): void
    {
        $this->start(self::PUBLIC_HUB_ON_ITS_OWN_HOST);

        $response = HttpClient::create()->request('GET', 'http://localhost:'.$this->port.'/', ['headers' => ['Host' => 'localhost:'.self::PUBLISHED_PORT]]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(self::WITHOUT_LIVE_UPDATES, $this->serverLogUpToAMarker());
    }

    // Removed once per class, not per test, so the tests of one process share the copy that ProjectCopy::refresh only updates.
    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(self::projectCopy());
    }

    protected function tearDown(): void
    {
        if (isset($this->server)) {
            $this->server->stop(5);
        }

        if (isset($this->directory)) {
            new Filesystem()->remove($this->directory);
        }
    }

    private static function projectCopy(): string
    {
        return sys_get_temp_dir().'/intakt-healthcheck-hub-project-'.getmypid();
    }

    /**
     * @param array<string, string> $settings
     */
    private function start(array $settings = []): void
    {
        $this->settings = $settings;
        $frankenphp = new ExecutableFinder()->find('frankenphp');

        if (null === $frankenphp) {
            self::markTestSkipped('The hub tests need the frankenphp binary, see docs/architecture/requirements.md.');
        }

        $ports = WorkerPorts::ofThisWorker();
        $this->port = (string) $ports->next();
        $this->admin = 'localhost:'.$ports->next();
        $this->directory = sys_get_temp_dir().'/intakt-healthcheck-hub-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $this->copyTheProjectWithTheDownloadedScripts();
        $php = new PhpExecutableFinder()->find();
        self::assertNotFalse($php);
        new Process([$php, 'bin/console', 'doctrine:migrations:migrate', '--no-interaction'], $this->project, $this->environment())->mustRun();
        $this->server = new Process([$frankenphp, 'run', '--config', 'Caddyfile', '--adapter', 'caddyfile'], $this->project, $this->environment());
        $this->server->start();
        $this->waitForTheServer();
    }

    // A copy, because the board renders its import map only with the scripts importmap:install downloads (which needs the network), and empty stand-ins in the checkout's assets/vendor would reach every other test's asset mapper.
    private function copyTheProjectWithTheDownloadedScripts(): void
    {
        $this->project = self::projectCopy();
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->project);
        ProjectCopy::refresh(dirname(__DIR__, 4), $this->project, 'assets', 'bin', 'config', 'migrations', 'public', 'src', 'templates', 'composer.json', 'importmap.php', 'Caddyfile', '.env', '.env.test');
        $filesystem->remove($this->project.'/config/reference.php');
        $storage = new RemotePackageStorage($this->project.'/assets/vendor');

        /** @var array<string, array{version?: string}> $entries */
        $entries = require $this->project.'/importmap.php';
        foreach (array_keys(array_filter($entries, static fn (array $entry): bool => isset($entry['version']))) as $package) {
            $filesystem->dumpFile($storage->getDownloadPath($package, ImportMapType::JS), '');
        }
    }

    /**
     * @return array<string, false|string>
     */
    private function environment(): array
    {
        return [
            'SERVER_PORT' => $this->port,
            'DASHBOARD_PORT' => self::PUBLISHED_PORT,
            'DATABASE_URL' => 'sqlite:///'.$this->directory.'/intakt.db',
            'CADDY_ADMIN' => $this->admin,
            'MERCURE_JWT_SECRET' => self::SECRET,
            'MERCURE_JWT_ISSUER' => 'http://localhost:'.$this->port,
            'MERCURE_BOLT_PATH' => $this->directory.'/hub.db',
            'INTAKT_SAMPLE_REPOSITORY' => false,
            // The copy's own, because the cache a test worker sets holds the checkout's container, which loads services from tests/ that the copy leaves out.
            'APP_CACHE_DIR' => $this->directory.'/cache',
            'MERCURE_PUBLIC_URL' => false,
            // Off, so the server logs to its stderr as an install does, because that log is what these tests read.
            LogRecords::FILE_VARIABLE => false,
            ...$this->settings,
        ];
    }

    private function waitForTheServer(): void
    {
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && $this->server->isRunning()) {
            $connection = @fsockopen('127.0.0.1', (int) $this->port, $code, $message, 0.2);

            if (false !== $connection) {
                fclose($connection);

                return;
            }

            usleep(100_000);
        }

        self::fail('FrankenPHP did not start: '.$this->server->getErrorOutput());
    }

    // The checkout's script, from the served project's root as the image's working directory, because the script runs bin/console; the admin URL follows CADDY_ADMIN there.
    private function healthCheck(): Process
    {
        $process = new Process([dirname(__DIR__, 4).'/docker/healthcheck.sh'], $this->project, [...$this->environment(), 'FRANKENPHP_ADMIN_URL' => false]);
        $process->run();

        return $process;
    }

    // A request for a missing page, whose warning names its path, so the log read up to that line holds every record of the requests before it.
    private function serverLogUpToAMarker(): string
    {
        $response = HttpClient::create()->request('GET', 'http://localhost:'.$this->port.self::MARKER_PATH, ['headers' => ['Host' => 'localhost:'.self::PUBLISHED_PORT]]);
        self::assertSame(404, $response->getStatusCode());
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && !str_contains($this->server->getErrorOutput(), self::MARKER_PATH)) {
            usleep(100_000);
        }

        $log = $this->server->getErrorOutput();
        self::assertStringContainsString(self::MARKER_PATH, $log);

        return $log;
    }
}
