<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpKernel\Profiler\Profiler;

// The reader as the container wires it, because the profiler's TraceableHttpClient wraps only the framework's clients and records each request's address.
#[CoversClass(GitHubJobLogs::class)]
final class GitHubJobLogsOnTheContainerTest extends KernelTestCase
{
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
}
