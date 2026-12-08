<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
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

#[CoversClass(GitHubCiStartNudges::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(NextLinks::class)]
final class GitHubCiStartNudgesTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/7';

    /** @var list<string> */
    private array $requests = [];

    /** @var list<string> */
    private array $answers = [];

    /**
     * @return iterable<string, array{string, BranchChangeState}>
     */
    public static function pullRequestStates(): iterable
    {
        yield 'open' => ['{"number":7,"state":"open","merged":false}', BranchChangeState::Open];
        yield 'merged' => ['{"number":7,"state":"closed","merged":true}', BranchChangeState::Merged];
        yield 'closed' => ['{"number":7,"state":"closed","merged":false}', BranchChangeState::ClosedUnmerged];
    }

    #[DataProvider('pullRequestStates')]
    public function testThePullRequestIsReadAsOpenMergedOrClosed(string $answer, BranchChangeState $state): void
    {
        $this->answers = [$answer];

        self::assertSame([$state, ['GET https://api.github.com/repos/acme/widget/pulls/7']], [$this->nudges()->stateOf('widget', new ChangeId(self::PULL)), $this->requests]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function answersThatAreNoRead(): iterable
    {
        yield 'another pull request' => ['{"number":8,"state":"open","merged":false}'];
        yield 'an unknown state' => ['{"number":7,"state":"draft","merged":false}'];
        yield 'no merged flag' => ['{"number":7,"state":"closed"}'];
        yield 'a list' => ['[]'];
        yield 'not JSON' => ['<html>'];
    }

    #[DataProvider('answersThatAreNoRead')]
    public function testAnAnswerThatIsNotThisPullRequestsStateFailsTheRead(string $answer): void
    {
        $this->answers = [$answer];

        $this->expectException(ForgeReadFailed::class);

        $this->nudges()->stateOf('widget', new ChangeId(self::PULL));
    }

    public function testAPullRequestOfAnotherRepositoryIsNeitherReadNorNudged(): void
    {
        $other = new ChangeId('https://github.com/acme/gadget/pull/7');

        try {
            $this->nudges()->nudge('widget', $other);
            self::fail('A pull request of another repository was nudged.');
        } catch (ChangeNotFound) {
        }

        $this->expectException(ChangeNotFound::class);

        try {
            $this->nudges()->stateOf('widget', $other);
        } finally {
            self::assertSame([], $this->requests);
        }
    }

    public function testANudgeClosesThePullRequestAndReopensIt(): void
    {
        $this->answers = ['{"number":7,"state":"closed"}', '{"number":7,"state":"open"}'];

        $this->nudges()->nudge('widget', new ChangeId(self::PULL));

        self::assertSame(['PATCH https://api.github.com/repos/acme/widget/pulls/7 {"state":"closed"}', 'PATCH https://api.github.com/repos/acme/widget/pulls/7 {"state":"open"}'], $this->requests);
    }

    public function testAFailedCloseStillSendsTheReopenAndFailsTheNudge(): void
    {
        $this->answers = ['502', '{"number":7,"state":"open"}'];

        try {
            $this->nudges()->nudge('widget', new ChangeId(self::PULL));
            self::fail('A failed close passed as a nudge.');
        } catch (ForgeWriteFailed $failed) {
            self::assertSame('GitHub answered 502 to a write.', $failed->getMessage());
        }

        self::assertCount(2, $this->requests);
        self::assertStringEndsWith('{"state":"open"}', $this->requests[1]);
    }

    public function testAReopenAnsweredWithoutThePullRequestOpenFailsTheNudge(): void
    {
        $this->answers = ['{"number":7,"state":"closed"}', '{"number":7,"state":"closed"}'];

        $this->expectExceptionObject(new ForgeWriteFailed('GitHub answered the nudge of pull request #7 without it open.'));

        $this->nudges()->nudge('widget', new ChangeId(self::PULL));
    }

    private function nudges(): GitHubCiStartNudges
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens);

        return new GitHubCiStartNudges(new PartIssueCalls($calls, new CheckedInstallationTokens($readBack, $tokens), new NextLinks()), new WatchedRepositories(['widget' => ['github' => 'acme/widget']]));
    }

    /**
     * @param array<mixed> $options
     */
    private function answer(string $method, string $url, array $options): ResponseInterface
    {
        $body = $options['body'] ?? '';
        $this->requests[] = trim($method.' '.$url.' '.(is_string($body) ? $body : ''));
        $answer = array_shift($this->answers) ?? '{}';

        return 1 === preg_match('/^\d{3}$/', $answer) ? new MockResponse('{"message":"Failed"}', ['http_code' => (int) $answer]) : new MockResponse($answer);
    }
}
