<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadReview;
use Intakt\Plugin\GitHubForge\Contract\InstallationToken;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\Installation;
use Intakt\Plugin\GitHubForge\Domain\RateLimitReading;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeReads;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RateLimitReadings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubChangeReads::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(ChangeNotFound::class)]
#[UsesClass(ChangeText::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(HeadReview::class)]
#[UsesClass(ForgeCredentialsRefused::class)]
#[UsesClass(ForgeReadFailed::class)]
#[UsesClass(RateLimitReadings::class)]
#[UsesClass(RateLimitReading::class)]
#[UsesClass(InstallationToken::class)]
#[UsesClass(InstallationTokenMinter::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(AppJwt::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationReadBack::class)]
#[UsesClass(InstallationReader::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(ExpectedInstallation::class)]
#[UsesClass(Installation::class)]
final class GitHubChangeReadsTest extends TestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string OLDER = '2222222222222222222222222222222222222222';
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string API = 'GET https://api.github.com/repos/acme/widgets/pulls/7';

    /** @var list<string> */
    private array $requested = [];
    /** @var list<string> */
    private array $pages = [];
    private int $status = 200;
    private string $pullBody = '{"title": "feat: the thing", "body": "Published body."}';
    private bool $unreachable = false;

    public function testOnlyReviewsOnTheGivenCommitByOtherAuthorsAreRead(): void
    {
        $this->pages = [$this->json([
            $this->review('carol', 'Rename the class.', self::HEAD),
            $this->review('dave', 'Looked at an older head.', self::OLDER),
            $this->review('erin', '', self::HEAD),
            $this->review('frank', '   ', self::HEAD),
            $this->review('intakt[bot]', "Findings.\n\n<!-- intakt-review-token: abc -->", self::HEAD),
            $this->review('gina', "Verdict.\n<!-- intakt-verdict: x -->", self::HEAD),
            ['body' => 'No author.', 'commit_id' => self::HEAD, 'user' => null],
            $this->review('henry', 'Uppercase sha.', strtoupper(self::HEAD)),
        ])];

        $reviews = $this->reads()->writtenOn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));

        self::assertEquals([new HeadReview('carol', 'Rename the class.'), new HeadReview('henry', 'Uppercase sha.')], $reviews);
        self::assertSame([self::API.'/reviews?per_page=100&page=1'], $this->requested);
    }

    public function testAFullPageIsFollowedByTheNextOne(): void
    {
        $full = array_map(fn (int $number): array => $this->review('user'.$number, 'Text '.$number, self::HEAD), range(1, 100));
        $this->pages = [$this->json($full), $this->json([$this->review('last', 'Last one.', self::HEAD)])];

        $reviews = $this->reads()->writtenOn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));

        self::assertCount(101, $reviews);
        self::assertCount(2, $this->requested);
    }

    public function testMoreThanTenFullPagesFailTheRead(): void
    {
        $full = $this->json(array_map(fn (int $number): array => $this->review('user'.$number, 'Text', self::HEAD), range(1, 100)));
        $this->pages = array_fill(0, 10, $full);

        $this->expectException(ForgeReadFailed::class);
        $this->expectExceptionMessageMatches('/more reviews/');
        $this->reads()->writtenOn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));
    }

    public function testAListingThatIsNotAListFailsTheRead(): void
    {
        $this->pages = ['{"message": "odd"}'];

        $this->expectException(ForgeReadFailed::class);
        $this->reads()->writtenOn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));
    }

    public function testAReviewThatIsNotAnObjectFailsTheRead(): void
    {
        $this->pages = ['["text"]'];

        $this->expectException(ForgeReadFailed::class);
        $this->reads()->writtenOn('alpha', new ChangeId(self::PULL), new CommitId(self::HEAD));
    }

    public function testThePublishedTextIsTheTitleAndBodyTheForgeShows(): void
    {
        self::assertEquals(new ChangeText('feat: the thing', 'Published body.'), $this->reads()->publishedOf('alpha', new ChangeId(self::PULL)));
        self::assertSame([self::API], $this->requested);
    }

    public function testAPullRequestWithoutABodyHasAnEmptyPublishedBody(): void
    {
        $this->pullBody = '{"title": "feat: the thing", "body": null}';

        self::assertEquals(new ChangeText('feat: the thing', ''), $this->reads()->publishedOf('alpha', new ChangeId(self::PULL)));
    }

    public function testAPullRequestWithoutATitleFailsTheRead(): void
    {
        $this->pullBody = '{"body": "Published body."}';

        $this->expectException(ForgeReadFailed::class);
        $this->reads()->publishedOf('alpha', new ChangeId(self::PULL));
    }

    public function testAMissingPullRequestIsNamedAsNotFound(): void
    {
        $this->status = 404;

        $this->expectException(ChangeNotFound::class);
        $this->reads()->publishedOf('alpha', new ChangeId(self::PULL));
    }

    public function testAnAnswerOtherThanSuccessFailsTheRead(): void
    {
        $this->status = 502;

        $this->expectException(ForgeReadFailed::class);
        $this->expectExceptionMessageMatches('/502/');
        $this->reads()->publishedOf('alpha', new ChangeId(self::PULL));
    }

    public function testRefusedCredentialsAreTheCauseOfAFailedRead(): void
    {
        $this->status = 401;

        try {
            $this->reads()->publishedOf('alpha', new ChangeId(self::PULL));
            self::fail('A refused read was expected to fail.');
        } catch (ForgeReadFailed $failed) {
            self::assertInstanceOf(ForgeCredentialsRefused::class, $failed->getPrevious());
        }
    }

    public function testAnUnreachableForgeFailsTheReadWithoutTheClientsException(): void
    {
        $this->unreachable = true;

        try {
            $this->reads()->publishedOf('alpha', new ChangeId(self::PULL));
            self::fail('An unreachable forge was expected to fail the read.');
        } catch (ForgeReadFailed $failed) {
            self::assertNull($failed->getPrevious());
        }
    }

    public function testAnAnswerThatIsNoJsonFailsTheRead(): void
    {
        $this->pullBody = 'not json';

        $this->expectException(ForgeReadFailed::class);
        $this->reads()->publishedOf('alpha', new ChangeId(self::PULL));
    }

    /**
     * @return array{body: string, commit_id: string, user: array{login: string}}
     */
    private function review(string $author, string $body, string $commit): array
    {
        return ['body' => $body, 'commit_id' => $commit, 'user' => ['login' => $author]];
    }

    /**
     * @param array<mixed> $data
     */
    private function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function reads(): GitHubChangeReads
    {
        $clock = new MockClock('2026-11-02 09:00:00 UTC');
        $http = new MockHttpClient(function (string $method, string $url): ResponseInterface {
            $this->requested[] = $method.' '.$url;

            return $this->answer($url);
        }, 'https://api.github.com');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());

        return new GitHubChangeReads(new GitHubCalls($http, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens));
    }

    private function answer(string $url): ResponseInterface
    {
        if ($this->unreachable) {
            throw new TransportException('connection refused');
        }

        if ($this->status >= 300) {
            return new MockResponse('{}', ['http_code' => $this->status]);
        }

        if (str_contains($url, '/reviews')) {
            return new MockResponse(array_shift($this->pages) ?? '[]');
        }

        return new MockResponse($this->pullBody);
    }
}
