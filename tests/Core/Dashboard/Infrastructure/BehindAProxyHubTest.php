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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Uri\Rfc3986\Uri;

// Against two running web servers, because only they show that the page's cookie and stream address work through a second one (#4489); the browser half is UseCase/behind-a-proxy.e2e.mjs.
#[Group('hub')]
#[CoversNothing]
final class BehindAProxyHubTest extends TestCase
{
    private const string SECRET = 'a-test-key-that-is-at-least-thirty-two-bytes-long';

    private const int SECONDS_TO_WAIT = 60;

    private const string PROXY_NAME = 'intakt.test';

    // The image's own, because the default install publishes it on the same host port.
    private const string DEFAULT_DASHBOARD_PORT = '7781';

    private const string DEMO_CARD = 'demo-replay';

    /** @var list<Process> */
    private array $servers = [];

    /** @var array<string, false|string> */
    private array $environment;

    private string $directory;

    private string $project;

    private string $serverPort;

    private string $proxyPort;

    private HttpClientInterface $client;

    public function testABoardUpdateReachesASubscriberThroughASecondWebServerOnAnotherHostName(): void
    {
        $this->choosePorts();
        $host = self::PROXY_NAME.':'.$this->proxyPort;
        $this->start(['DASHBOARD_HOSTS' => $host, 'MERCURE_PUBLIC_URL' => 'http://'.$host.'/.well-known/mercure']);
        $this->startTheProxy();

        $stream = $this->subscribeAsTheBoardPageDoes($this->proxyPort, $host, 'http://'.$host.'/.well-known/mercure?');
        $this->console('intakt:demo:remove');

        $this->assertTheDemoCardLeft($stream);
    }

    public function testTheDefaultInstallDeliversABoardUpdateOnLocalhostWithoutAProxySetting(): void
    {
        $this->choosePorts();
        $this->start([]);

        // The server listens on a test port, so the subscription goes there while the page names the default install's own.
        $stream = $this->subscribeAsTheBoardPageDoes($this->serverPort, 'localhost:'.self::DEFAULT_DASHBOARD_PORT, 'http://localhost:'.self::DEFAULT_DASHBOARD_PORT.'/.well-known/mercure?');
        $this->console('intakt:demo:remove');

        $this->assertTheDemoCardLeft($stream);
    }

    // Removed once per class, not per test, so the tests of one process share the copy that ProjectCopy::refresh only updates.
    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(self::projectCopy());
    }

    protected function setUp(): void
    {
        $this->client = HttpClient::create();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop(5);
        }

        if (isset($this->directory)) {
            new Filesystem()->remove($this->directory);
        }
    }

    private static function projectCopy(): string
    {
        return sys_get_temp_dir().'/intakt-behind-a-proxy-project-'.getmypid();
    }

    private function choosePorts(): void
    {
        $ports = WorkerPorts::ofThisWorker();
        $this->serverPort = (string) $ports->next();
        $this->proxyPort = (string) $ports->next();
        $this->directory = sys_get_temp_dir().'/intakt-behind-a-proxy-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $this->environment = $this->environmentOfTheInstall('localhost:'.$ports->next());
    }

    /**
     * @return array<string, false|string>
     */
    private function environmentOfTheInstall(string $admin): array
    {
        return [
            // As the image runs, and because the test environment records hub updates in a file instead of posting them.
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            // Off, so the values here win over what the test run's own .env files left in its environment.
            'SYMFONY_DOTENV_VARS' => false,
            'APP_SECRET' => self::SECRET,
            'APP_CACHE_DIR' => $this->directory.'/cache',
            'DATABASE_URL' => 'sqlite:///'.$this->directory.'/intakt.db',
            'MESSENGER_TRANSPORT_DSN' => 'doctrine://default',
            'SERVER_PORT' => $this->serverPort,
            'DASHBOARD_PORT' => self::DEFAULT_DASHBOARD_PORT,
            'DASHBOARD_HOSTS' => false,
            'CADDY_ADMIN' => $admin,
            'MERCURE_URL' => 'http://localhost:'.$this->serverPort.'/.well-known/mercure',
            'MERCURE_PUBLIC_URL' => false,
            'MERCURE_JWT_SECRET' => self::SECRET,
            'MERCURE_JWT_ISSUER' => 'http://localhost:'.$this->serverPort,
            'MERCURE_BOLT_PATH' => $this->directory.'/hub.db',
            'INTAKT_COMPOSE_SERVICE' => 'intakt',
            'INTAKT_SAMPLE_REPOSITORY' => false,
            LogRecords::FILE_VARIABLE => false,
        ];
    }

    // The server starts first because the replay posts to its hub; the review is there before the page is opened, so removing it later is a change that page must hear of.
    /**
     * @param array<string, string> $proxySettings
     */
    private function start(array $proxySettings): void
    {
        $frankenphp = $this->frankenphp();
        $this->environment = [...$this->environment, ...$proxySettings];
        $this->copyTheProjectWithTheDownloadedScripts();
        $this->console('doctrine:migrations:migrate', '--no-interaction');
        $this->serve([$frankenphp, 'run', '--config', 'Caddyfile', '--adapter', 'caddyfile'], $this->serverPort);
        $this->console('intakt:demo:create');
        $this->console('intakt:demo:replay', '--factor=1000', 'fixtures/demo/sample-change-review.json');
    }

    // The same server binary as a plain reverse proxy, because it forwards the Host it received and passes the stream on unbuffered.
    private function startTheProxy(): void
    {
        $this->serve([$this->frankenphp(), 'reverse-proxy', '--from', ':'.$this->proxyPort, '--to', 'localhost:'.$this->serverPort], $this->proxyPort);
    }

    private function frankenphp(): string
    {
        $frankenphp = new ExecutableFinder()->find('frankenphp');

        if (null === $frankenphp) {
            self::markTestSkipped('The hub tests need the frankenphp binary, see docs/architecture/requirements.md.');
        }

        return $frankenphp;
    }

    // A copy, because the board renders its import map only with the scripts importmap:install downloads (which needs the network), and empty stand-ins in the checkout's assets/vendor would reach every other test's asset mapper.
    private function copyTheProjectWithTheDownloadedScripts(): void
    {
        $this->project = self::projectCopy();
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->project);
        ProjectCopy::refresh(dirname(__DIR__, 4), $this->project, 'assets', 'bin', 'config', 'fixtures', 'migrations', 'public', 'src', 'templates', 'composer.json', 'importmap.php', 'Caddyfile', '.env');
        $filesystem->remove($this->project.'/config/reference.php');
        $storage = new RemotePackageStorage($this->project.'/assets/vendor');

        /** @var array<string, array{version?: string}> $entries */
        $entries = require $this->project.'/importmap.php';
        foreach (array_keys(array_filter($entries, static fn (array $entry): bool => isset($entry['version']))) as $package) {
            $filesystem->dumpFile($storage->getDownloadPath($package, ImportMapType::JS), '');
        }
    }

    /**
     * @param list<string> $command
     */
    private function serve(array $command, string $port): void
    {
        // Its own folders, because the second server must not write its state into the home of whoever runs the tests.
        $server = new Process($command, $this->project, [...$this->environment, 'XDG_CONFIG_HOME' => $this->directory.'/config', 'XDG_DATA_HOME' => $this->directory.'/data'], timeout: null);
        $server->start();
        $this->servers[] = $server;
        $deadline = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        while (hrtime(true) < $deadline && $server->isRunning()) {
            $connection = @fsockopen('127.0.0.1', (int) $port, $code, $message, 0.2);

            if (false !== $connection) {
                fclose($connection);

                return;
            }

            usleep(100_000);
        }

        self::fail('The server did not start: '.$server->getErrorOutput());
    }

    // With the cookie and the stream address the board page hands a browser asking under that host, so a wrong one of either fails here.
    /**
     * @param non-empty-string $expectedHub
     */
    private function subscribeAsTheBoardPageDoes(string $port, string $host, string $expectedHub): ResponseInterface
    {
        $page = $this->client->request('GET', 'http://127.0.0.1:'.$port.'/', ['headers' => ['Host' => $host]]);
        self::assertSame(200, $page->getStatusCode(), $page->getContent(false));
        self::assertStringContainsString(self::DEMO_CARD, new Crawler($page->getContent())->filter('#col-done')->html());
        $source = (string) new Crawler($page->getContent())->filter('turbo-mercure-stream-source')->attr('src');
        self::assertStringStartsWith($expectedHub, $source);
        $cookie = Cookie::fromString($page->getHeaders()['set-cookie'][0]);
        $address = new Uri($source);

        $stream = $this->client->request('GET', 'http://127.0.0.1:'.$port.$address->getRawPath().'?'.$address->getRawQuery(), [
            'headers' => ['Host' => $host, 'Cookie' => $cookie->getName().'='.$cookie->getValue()],
            // Bounds the whole stream, because the hub's heartbeats keep resetting an inactivity timeout.
            'max_duration' => self::SECONDS_TO_WAIT,
        ]);
        // The hub answers once the subscription is registered, so a change made after this cannot be missed.
        self::assertSame(200, $stream->getStatusCode());

        return $stream;
    }

    private function console(string ...$arguments): void
    {
        $php = new PhpExecutableFinder()->find();
        self::assertNotFalse($php);
        new Process([$php, 'bin/console', ...$arguments], $this->project, $this->environment, timeout: self::SECONDS_TO_WAIT)->mustRun();
    }

    private function assertTheDemoCardLeft(ResponseInterface $stream): void
    {
        $received = '';

        foreach ($this->client->stream($stream, self::SECONDS_TO_WAIT) as $chunk) {
            $received .= $chunk->getContent();

            if (1 === preg_match('#target="col-done".*?</turbo-stream>#s', $received, $column)) {
                self::assertStringNotContainsString(self::DEMO_CARD, $column[0]);

                return;
            }
        }

        self::fail('The stream ended without the Done column: '.$received);
    }
}
