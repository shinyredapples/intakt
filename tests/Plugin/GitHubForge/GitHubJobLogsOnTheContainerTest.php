<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Contracts\HttpClient\ResponseInterface;

// The reader as the container wires it, because the profiler's TraceableHttpClient wraps only the framework's clients and records each request's address.
#[CoversClass(GitHubJobLogs::class)]
final class GitHubJobLogsOnTheContainerTest extends KernelTestCase
{
    private const array SETTINGS = [
        'GITHUB_APP_ID' => '12345',
        'GITHUB_APP_INSTALLATION_ID' => '678',
        'GITHUB_APP_PERMISSIONS' => 'contents:write,pull_requests:write,workflows:write',
        'GITHUB_APP_REPOSITORIES' => 'acme/widget,acme/gadget',
    ];

    private const string PRIVATE_KEY = 'GITHUB_APP_PRIVATE_KEY';

    private const string SIGNED_ADDRESS = 'https://logs.example.test/job/42?sig=canary-signature-5e2b';

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedEnv = [];

    public function testTheSignedDownloadGoesThroughABareTransportThatNoProfilerTraces(): void
    {
        self::bootKernel();
        $logs = self::getContainer()->get('intakt.test.job_logs');
        self::assertInstanceOf(GitHubJobLogs::class, $logs);

        $downloads = new ReflectionProperty(GitHubJobLogs::class, 'downloads')->getValue($logs);

        self::assertNotInstanceOf(TraceableHttpClient::class, $downloads);
        self::assertIsObject($downloads);
        self::assertSame(HttpClient::create()::class, $downloads::class);
    }

    // Because the lookup's 302 carries the signed address in its headers, and only an http_client collector would store them (the allow-list in ProfileOnlyRequestMeasuresPass drops it).
    public function testTheLookupsRedirectHeadersReachNoProfileBecauseNoHttpCollectorIsRegistered(): void
    {
        self::bootKernel();

        $profiler = self::getContainer()->get('profiler');
        self::assertInstanceOf(Profiler::class, $profiler);
        self::assertFalse($profiler->has('http_client'));
    }

    // Through the traced scoped client with profiling on, because the lookup's 302 hands the signed address to the profiler's tracing before any download starts.
    public function testALookupTracedWithProfilingOnLeavesTheSignedAddressAndTheTokenOutOfTheSavedProfile(): void
    {
        self::bootKernel();
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(ClockInterface::class, $clock);
        $trust = new RecordedTrust($clock);
        $lookups = [];
        $github = new MockHttpClient(static function (string $method, string $url, array $options) use ($trust, &$lookups): ResponseInterface {
            if (!str_contains($url, '/actions/jobs/')) {
                return $trust->answer($url, $options);
            }
            $lookups[] = $url;

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => self::SIGNED_ADDRESS]]);
        });
        self::getContainer()->set('http_client.transport', $github);
        $profiler = self::getContainer()->get('profiler');
        self::assertInstanceOf(Profiler::class, $profiler);
        $profiler->enable();
        $logs = self::getContainer()->get('intakt.test.job_logs');
        self::assertInstanceOf(GitHubJobLogs::class, $logs);

        $logs->linesOf(new RepositoryAddress('acme', 'widget'), 42);
        $profile = $profiler->collect(Request::create('/'), new Response());
        self::assertNotNull($profile);
        self::assertTrue($profiler->saveProfile($profile));
        $saved = serialize($profile);

        self::assertCount(1, $lookups);
        self::assertStringNotContainsString('canary-signature-5e2b', $saved);
        self::assertStringNotContainsString('minted-value', $saved);
    }

    protected function setUp(): void
    {
        $this->savedServer = [];
        $this->savedEnv = [];
        foreach ([...self::SETTINGS, self::PRIVATE_KEY => AppKey::generate()->private] as $name => $value) {
            if (array_key_exists($name, $_SERVER)) {
                $this->savedServer[$name] = $_SERVER[$name];
            }
            if (array_key_exists($name, $_ENV)) {
                $this->savedEnv[$name] = $_ENV[$name];
            }
            $_SERVER[$name] = $_ENV[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ([...array_keys(self::SETTINGS), self::PRIVATE_KEY] as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }
        $_SERVER = [...$_SERVER, ...$this->savedServer];
        $_ENV = [...$_ENV, ...$this->savedEnv];
        parent::tearDown();
    }
}
