<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\GatesTestPass;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\SlowTestFile;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCheckTestReports;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\TestsGateLine;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(GitHubCheckTestReports::class)]
#[UsesClass(GitHubCiJobs::class)]
#[UsesClass(GitHubJobLogs::class)]
#[UsesClass(TestsGateLine::class)]
#[UsesClass(ForgeRateLimited::class)]
final class GitHubCheckTestReportsTest extends TestCase
{
    private const string JOBS = 'https://api.github.com/repos/acme/widget/actions/runs/30/attempts/2/jobs?per_page=100';
    private const string LOG = 'https://api.github.com/repos/acme/widget/actions/jobs/42/logs';

    /** @var list<string> */
    private array $requests = [];

    private string $job = 'check';

    private MockResponse $lookup;

    public function testTheReportComesFromTheLogOfTheAttemptsCheckJob(): void
    {
        self::assertEquals(new CheckTestReport([new SlowTestFile('tests/ATest.php', 1.5)], GatesTestPass::Ran), $this->report());
        self::assertSame([self::JOBS, self::LOG], $this->requests);
    }

    public function testAnAttemptWithoutACheckJobHasNoReportAndItsLogIsNotAskedFor(): void
    {
        $this->job = 'main';

        self::assertNull($this->report());
        self::assertSame([self::JOBS], $this->requests);
    }

    public function testALogThatIsGoneFailsTheRead(): void
    {
        $this->lookup = new MockResponse('{"message":"Gone"}', ['http_code' => 410]);

        $this->expectException(ForgeReadFailed::class);

        $this->report();
    }

    public function testARateLimitedLogLookupStaysARateLimit(): void
    {
        $this->lookup = new MockResponse('{"message":"Slow down"}', ['http_code' => 429, 'response_headers' => ['Retry-After: 60']]);

        $this->expectException(ForgeRateLimited::class);

        $this->report();
    }

    protected function setUp(): void
    {
        $this->lookup = new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://logs.example.com/42.log']]);
    }

    private function report(): ?CheckTestReport
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $checked = new CheckedInstallationTokens(new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger()), $tokens);
        $calls = new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens);
        $logs = new GitHubJobLogs($calls, $checked, new MockHttpClient(new MockResponse('2026-11-25T09:09:10.4000000Z {"gate":"tests","ok":true,"findings":[],"omitted":0,"slowest":[{"file":"tests/ATest.php","seconds":1.5}]}'."\n")));
        $line = new TestsGateLine(new LogStamps(new GitHubMoments()), new HeldCredentialRedactor(new Redaction(), new HeldCredentials([])));

        return new GitHubCheckTestReports(new GitHubCiJobs(new PartIssueCalls($calls, $checked, new NextLinks()), new GitHubMoments()), $logs, $line, new WatchedRepositories(['widget' => ['github' => 'acme/widget']]))->reportOf('widget', new MainCiRun(30, 2));
    }

    private function answer(string $method, string $url): MockResponse
    {
        $this->requests[] = $url;

        return self::LOG === $url ? $this->lookup : new MockResponse(json_encode(['total_count' => 1, 'jobs' => [['id' => 42, 'run_id' => 30, 'run_attempt' => 2, 'name' => $this->job]]], JSON_THROW_ON_ERROR));
    }
}
