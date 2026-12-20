<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\FailedCiRun;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobReruns;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubFailedJobReruns::class)]
#[UsesClass(FailedCiRun::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
final class GitHubFailedJobRerunsTest extends TestCase
{
    /** @var list<string> */
    private array $requests = [];

    /** @var list<MockResponse> */
    private array $answers = [];

    public function testTheRerunPostsOnceToTheFailedJobsOfTheRunInTheProjectsRepository(): void
    {
        $this->answers = [new MockResponse('', ['http_code' => 201])];

        $this->reruns()->rerunFailedJobsOf('widget', new FailedCiRun('701', 1));

        self::assertSame(['POST https://api.github.com/repos/acme/widget/actions/runs/701/rerun-failed-jobs'], $this->requests);
    }

    /**
     * @return iterable<string, array{MockResponse, string}>
     */
    public static function refusedReruns(): iterable
    {
        yield 'a refusal' => [new MockResponse('{"message":"Resource not accessible by integration"}', ['http_code' => 403]), 'GitHub answered 403 to the rerun of the failed jobs of run 701.'];
        yield 'a server error' => [new MockResponse('{"message":"Server Error"}', ['http_code' => 502]), 'GitHub answered 502 to the rerun of the failed jobs of run 701.'];
        yield 'an answer that is no creation' => [new MockResponse('{}', ['http_code' => 200]), 'GitHub answered 200 to the rerun of the failed jobs of run 701.'];
        yield 'no answer' => [new MockResponse('', ['error' => 'connection reset']), 'GitHub could not be reached for a rerun (Symfony\Component\HttpClient\Exception\TransportException).'];
    }

    #[DataProvider('refusedReruns')]
    public function testARerunGitHubDidNotConfirmFailsAfterExactlyOnePost(MockResponse $answer, string $message): void
    {
        $this->answers = [$answer, new MockResponse('', ['http_code' => 201])];

        try {
            $this->reruns()->rerunFailedJobsOf('widget', new FailedCiRun('701', 1));
            self::fail('An unconfirmed rerun passed.');
        } catch (ForgeWriteFailed $failed) {
            self::assertSame($message, $failed->getMessage());
        }

        self::assertCount(1, $this->requests);
    }

    public function testARerunRefusedForTheCredentialsSaysSo(): void
    {
        $this->answers = [new MockResponse('{"message":"Bad credentials"}', ['http_code' => 401])];

        try {
            $this->reruns()->rerunFailedJobsOf('widget', new FailedCiRun('701', 1));
            self::fail('A refused rerun passed.');
        } catch (ForgeWriteFailed $failed) {
            self::assertInstanceOf(ForgeCredentialsRefused::class, $failed->getPrevious());
        }
    }

    public function testARateLimitedRerunIsRaisedAsTheLimit(): void
    {
        $this->answers = [new MockResponse('{"message":"API rate limit exceeded"}', ['http_code' => 403, 'response_headers' => ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '1764068400']])];

        $this->expectException(ForgeRateLimited::class);

        $this->reruns()->rerunFailedJobsOf('widget', new FailedCiRun('701', 1));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function runIdsThatAreNoRunId(): iterable
    {
        yield 'a path' => ['701/../../../pulls/7'];
        yield 'empty' => [''];
        yield 'zero' => ['0'];
        yield 'a sign' => ['-701'];
        yield 'a trailing newline' => ["701\n"];
    }

    #[DataProvider('runIdsThatAreNoRunId')]
    public function testARunIdThatIsNoRunIdIsRefusedWithoutARequest(string $id): void
    {
        try {
            $this->reruns()->rerunFailedJobsOf('widget', new FailedCiRun($id, 1));
            self::fail('A malformed run id was sent.');
        } catch (ForgeWriteFailed) {
        }

        self::assertSame([], $this->requests);
    }

    private function reruns(): GitHubFailedJobReruns
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens);

        return new GitHubFailedJobReruns($calls, new CheckedInstallationTokens($readBack, $tokens), new WatchedRepositories(['widget' => ['github' => 'acme/widget']]));
    }

    private function answer(string $method, string $url): ResponseInterface
    {
        $this->requests[] = $method.' '.$url;

        return array_shift($this->answers) ?? new MockResponse('', ['http_code' => 500]);
    }
}
