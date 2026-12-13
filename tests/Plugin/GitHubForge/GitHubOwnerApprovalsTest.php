<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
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
#[UsesClass(GitHubIssueComments::class)]
#[UsesClass(PushApproval::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(WatchedRepositories::class)]
final class GitHubOwnerApprovalsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/8';
    private const string HEAD = '2222222222222222222222222222222222222222';
    private const string OWNER = 'acme-owner';

    private RecordedStatusOfPullRequest $pull;

    public function testTheOwnersApproveLineForTheHeadOnThePullRequestApprovesIt(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);

        self::assertTrue($this->approvals(self::OWNER)->approvesHead('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD)));
    }

    public function testAnApproveLineOfAnotherAccountApprovesNothing(): void
    {
        $this->pull->commented(RecordedTrust::WRITER, 'approve '.self::HEAD);

        self::assertFalse($this->approvals(self::OWNER)->approvesHead('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD)));
    }

    public function testNoOwnerLoginApprovesNothing(): void
    {
        $this->pull->commented(self::OWNER, 'approve '.self::HEAD);

        self::assertFalse($this->approvals('')->approvesHead('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD)));
    }

    public function testAPullRequestOutsideTheProjectsRepositoryIsRefusedBeforeAnyRead(): void
    {
        $this->expectException(ChangeNotFound::class);

        try {
            $this->approvals(self::OWNER)->approvesHead('alpha', new ChangeId('https://github.com/acme/other/pull/8'), new CommitId(self::HEAD));
        } finally {
            self::assertSame(0, $this->pull->commentReads);
        }
    }

    public function testAFailedReadOfTheCommentsFailsAsAForgeRead(): void
    {
        $this->pull->commentReadsToFail = 1;

        $this->expectException(ForgeReadFailed::class);

        $this->approvals(self::OWNER)->approvesHead('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));
    }

    protected function setUp(): void
    {
        $this->pull = new RecordedStatusOfPullRequest('/repos/acme/widgets/issues/8', RecordedTrust::OWN_IDENTITY);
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
