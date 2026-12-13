<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubOwnerApprovals;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubOwnerApprovals::class)]
#[UsesClass(AwaitedOwnerApproval::class)]
#[UsesClass(GitHubIssueComments::class)]
#[UsesClass(PushApproval::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(WatchedRepositories::class)]
final class GitHubOwnerApprovalsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/8';
    private const string HEAD = '2222222222222222222222222222222222222222';
    private const string OWNER = 'acme-owner';
    private const string ROUND = '0198c1a0-0000-7000-8000-000000000001';
    private const string EARLIER_ROUND = '0198c1a0-0000-7000-8000-000000000000';

    private RecordedStatusOfPullRequest $pull;

    public function testTheOwnersApproveLineForTheHeadAfterTheRoundsVerdictApprovesIt(): void
    {
        $this->verdictOf(self::ROUND);
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);

        self::assertTrue($this->approves(self::OWNER));
    }

    public function testAnApproveLineTheOwnerWroteBeforeTheRoundsVerdictApprovesNothing(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);
        $this->verdictOf(self::ROUND);

        self::assertFalse($this->approves(self::OWNER));
    }

    // The publisher finds its verdict by the marker at the end, so an App comment that only quotes the marker shows the owner no verdict yet.
    public function testAnAppCommentThatQuotesTheVerdictMarkerOpensNoApprovalWindow(): void
    {
        $this->pull->postedByTheApp('A note quoting '.sprintf(GitHubForge::VERDICT_MARKER, self::ROUND).' in its text.');
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);
        $this->verdictOf(self::ROUND);
        $early = $this->approves(self::OWNER);
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);

        self::assertSame([false, true], [$early, $this->approves(self::OWNER)]);
    }

    // The approve answered an earlier round of the same head, so the owner never saw the findings of this one.
    public function testAnApproveLineAfterTheVerdictOfAnEarlierRoundOfTheSameHeadApprovesNothing(): void
    {
        $this->verdictOf(self::EARLIER_ROUND);
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);
        $this->verdictOf(self::ROUND);

        self::assertFalse($this->approves(self::OWNER));
    }

    public function testAnApproveLineWithoutTheRoundsVerdictOnThePullRequestApprovesNothing(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);

        self::assertFalse($this->approves(self::OWNER));
    }

    public function testTheVerdictMarkerInAPersonsCommentMarksNoVerdict(): void
    {
        $this->pull->commented(RecordedTrust::WRITER, sprintf(GitHubForge::VERDICT_MARKER, self::ROUND));
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);

        self::assertFalse($this->approves(self::OWNER));
    }

    public function testAnApproveLineOfAnotherAccountApprovesNothing(): void
    {
        $this->verdictOf(self::ROUND);
        $this->pull->commented(RecordedTrust::WRITER, 'approve '.self::HEAD);

        self::assertFalse($this->approves(self::OWNER));
    }

    public function testNoOwnerLoginApprovesNothing(): void
    {
        $this->verdictOf(self::ROUND);
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);

        self::assertFalse($this->approves(''));
    }

    public function testAPullRequestOutsideTheProjectsRepositoryIsRefusedBeforeAnyRead(): void
    {
        $this->expectException(ChangeNotFound::class);

        try {
            $this->approvals(self::OWNER)->approvesHead('alpha', new ChangeId('https://github.com/acme/other/pull/8'), new AwaitedOwnerApproval(new CommitId(self::HEAD), new ReviewToken(self::ROUND)));
        } finally {
            self::assertSame(0, $this->pull->commentReads);
        }
    }

    public function testAFailedReadOfTheCommentsFailsAsAForgeRead(): void
    {
        $this->pull->commentReadsToFail = 1;

        $this->expectException(ForgeReadFailed::class);

        $this->approves(self::OWNER);
    }

    protected function setUp(): void
    {
        $this->pull = new RecordedStatusOfPullRequest('/repos/acme/widgets/issues/8', RecordedTrust::OWN_IDENTITY);
    }

    private function verdictOf(string $round): void
    {
        $this->pull->postedByTheApp("Intakt asks for changes on this head.\n\n".sprintf(GitHubForge::VERDICT_MARKER, $round));
    }

    private function approves(string $owner): bool
    {
        return $this->approvals($owner)->approvesHead('alpha', new ChangeId(self::PULL), new AwaitedOwnerApproval(new CommitId(self::HEAD), new ReviewToken(self::ROUND)));
    }

    private function approvals(string $owner): GitHubOwnerApprovals
    {
        $identity = new RecordedTrust(TrustChecks::clock())->client();
        $pull = $this->pull;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use ($pull, $identity): ResponseInterface {
            $path = (string) parse_url($url, PHP_URL_PATH);

            return $pull->answers($path) ? $pull->answer($method, $path, '') : $identity->request($method, str_replace('/repos/acme/widgets/', '/repos/acme/widget/', $url), $options);
        }, 'https://api.github.com');
        $wiring = TrustChecks::wiring($http);
        $repositories = new WatchedRepositories(['alpha' => ['github' => 'acme/widgets']]);

        return new GitHubOwnerApprovals(new GitHubIssueComments($wiring->calls, $wiring->tokens, $repositories, '12345'), $repositories, new PushApproval(), $owner);
    }
}
