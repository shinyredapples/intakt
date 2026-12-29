<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\IssueNumbers;
use Intakt\Plugin\Forge\Contract\PastPullRequest;
use Intakt\Plugin\Forge\Contract\PastPullRequests;
use Intakt\Plugin\GitHubForge\Contract\ClosingReferences;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPullRequestHistory;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(GitHubPullRequestHistory::class)]
#[CoversClass(ClosingReferences::class)]
#[CoversClass(IssueNumbers::class)]
#[CoversClass(PastPullRequest::class)]
#[CoversClass(PastPullRequests::class)]
final class GitHubPullRequestHistoryTest extends TestCase
{
    private const array PULL = ['html_url' => 'https://github.com/acme/widgets/pull/7', 'user' => ['login' => 'loop[bot]'], 'body' => "Closes #42\nFixes #43, closes #42", 'created_at' => '2026-12-15T10:00:00Z', 'closed_at' => '2026-12-16T10:00:00Z', 'merged_at' => '2026-12-16T10:00:00Z'];

    /** @var list<string> */
    private array $requested = [];

    public function testAPullRequestIsReadWithItsAuthorItsIssuesAndItsMoments(): void
    {
        $history = $this->historyOver([$this->bodyOf(self::PULL)]);

        self::assertTrue($history->complete);
        [$pull] = $history->all;
        self::assertSame(['https://github.com/acme/widgets/pull/7', 'loop[bot]', [42, 43]], [$pull->id->value, $pull->author, [...$pull->closes]]);
        self::assertSame(['2026-12-15T10:00:00+00:00', '2026-12-16T10:00:00+00:00', '2026-12-16T10:00:00+00:00'], [$pull->openedAt->format('c'), $pull->closedAt?->format('c'), $pull->mergedAt?->format('c')]);
        self::assertStringContainsString('state=all&sort=created&direction=desc', $this->requested[0]);
    }

    public function testAnOpenPullRequestOfADeletedAccountWithoutATextIsReadWithoutThem(): void
    {
        [$pull] = $this->historyOver([$this->bodyOf([...self::PULL, 'user' => null, 'body' => null, 'closed_at' => null, 'merged_at' => null])])->all;

        self::assertSame([null, [], null, null], [$pull->author, [...$pull->closes], $pull->closedAt, $pull->mergedAt]);
    }

    public function testAPullRequestListedOnTwoPagesIsReturnedOnce(): void
    {
        $history = $this->historyOver([$this->bodyOf(self::PULL), $this->bodyOf(self::PULL, [...self::PULL, 'html_url' => 'https://github.com/acme/widgets/pull/6'])]);

        self::assertCount(2, $history->all);
        self::assertTrue($history->complete);
    }

    public function testAListingLongerThanThePageCapIsMarkedIncomplete(): void
    {
        $history = $this->historyOver(array_fill(0, GitHubPullRequestHistory::MAX_PAGES + 1, $this->bodyOf(self::PULL)));

        self::assertFalse($history->complete);
        self::assertCount(GitHubPullRequestHistory::MAX_PAGES, $this->requested);
    }

    public function testAListingThatEndsOnTheLastPageOfTheCapIsComplete(): void
    {
        self::assertTrue($this->historyOver(array_fill(0, GitHubPullRequestHistory::MAX_PAGES, $this->bodyOf(self::PULL)))->complete);
    }

    #[TestWith(['{}'])]
    #[TestWith(['not json'])]
    #[TestWith(['[7]'])]
    #[TestWith(['[{"html_url":"https://example.org/7","created_at":"2026-12-15T10:00:00Z"}]'])]
    #[TestWith(['[{"html_url":"https://github.com/acme/widgets/pull/7"}]'])]
    #[TestWith(['[{"html_url":"https://github.com/acme/widgets/pull/7","created_at":"2026-12-15T10:00:00Z","merged_at":true}]'])]
    public function testAnAnswerThatIsNoReadableListOfPullRequestsIsAFailedRead(string $body): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->historyOver([$body]);
    }

    #[TestWith(['loop[bot]'])]
    #[TestWith([true])]
    #[TestWith([[]])]
    #[TestWith([['id' => 7]])]
    #[TestWith([['login' => '']])]
    #[TestWith([['login' => 7]])]
    public function testAnAuthorThatNamesNoAccountIsAFailedRead(mixed $user): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->historyOver([$this->bodyOf([...self::PULL, 'user' => $user])]);
    }

    /**
     * @param array<string, mixed> ...$pulls
     */
    private function bodyOf(array ...$pulls): string
    {
        return json_encode(array_values($pulls), JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $pages
     */
    private function historyOver(array $pages): PastPullRequests
    {
        $http = new MockHttpClient(function (string $method, string $url) use ($pages): MockResponse {
            $this->requested[] = $url;
            $page = count($this->requested);
            $links = $page < count($pages) ? ['link' => '<https://api.github.com/repos/acme/widgets/pulls?page='.($page + 1).'>; rel="next"'] : [];

            return new MockResponse($pages[$page - 1], ['response_headers' => $links]);
        }, 'https://api.github.com');
        $clock = new MockClock('2026-12-21 00:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $readings = FreshReadings::at($clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $checked = new CheckedInstallationTokens(new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger()), $tokens);

        return new GitHubPullRequestHistory(new PartIssueCalls(new GitHubCalls($http, $readings, $tokens), $checked, new NextLinks()), new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]), FreshReadings::reserveOf($readings, $tokens, $clock), new GitHubMoments(), new ClosingReferences())->of('alpha');
    }
}
