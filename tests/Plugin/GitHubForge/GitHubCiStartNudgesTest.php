<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiStartNudge;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(GitHubCiStartNudges::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(ChangeId::class)]
final class GitHubCiStartNudgesTest extends TestCase
{
    private const string PULL_REQUEST = 'https://github.com/acme/widget/pull/7';

    /** @var list<string> */
    private array $sent = [];

    public function testNudgingAnOpenPullRequestOnTheHeadReadsItOnceThenClosesAndOpensItAgain(): void
    {
        $outcome = $this->nudged('open', $this->head(), ['closed' => [200], 'open' => [200]]);

        self::assertSame(CiStartNudge::Sent, $outcome);
        self::assertSame(['GET', 'PATCH closed', 'PATCH open'], $this->sent);
    }

    public function testAPullRequestOnAnotherHeadIsReadOnceAndNotWrittenTo(): void
    {
        $outcome = $this->nudged('open', str_repeat('b', 40), []);

        self::assertSame(CiStartNudge::HeadMoved, $outcome);
        self::assertSame(['GET'], $this->sent);
    }

    public function testAClosedPullRequestIsReadOnceAndNotWrittenTo(): void
    {
        $outcome = $this->nudged('closed', $this->head(), []);

        self::assertSame(CiStartNudge::NotOpen, $outcome);
        self::assertSame(['GET'], $this->sent);
    }

    public function testAReopeningRefusedOnceIsTriedAgainAndOpensThePullRequest(): void
    {
        $outcome = $this->nudged('open', $this->head(), ['closed' => [200], 'open' => [422, 200]]);

        self::assertSame(CiStartNudge::Sent, $outcome);
        self::assertSame(['GET', 'PATCH closed', 'PATCH open', 'PATCH open'], $this->sent);
    }

    public function testAReopeningRefusedTwiceReportsThePullRequestLeftClosedInsteadOfFailing(): void
    {
        $outcome = $this->nudged('open', $this->head(), ['closed' => [200], 'open' => [422, 502]]);

        self::assertSame(CiStartNudge::LeftClosed, $outcome);
    }

    public function testAFailedCloseOpensThePullRequestAgainBeforeItFailsAsAForgeWrite(): void
    {
        $this->expectException(ForgeWriteFailed::class);

        try {
            $this->nudged('open', $this->head(), ['closed' => [502], 'open' => [200]]);
        } finally {
            self::assertSame(['GET', 'PATCH closed', 'PATCH open'], $this->sent);
        }
    }

    public function testAFailedCloseThatCannotBeOpenedAgainReportsThePullRequestLeftClosed(): void
    {
        $outcome = $this->nudged('open', $this->head(), ['closed' => [502], 'open' => [502, 502]]);

        self::assertSame(CiStartNudge::LeftClosed, $outcome);
    }

    public function testAPullRequestAnswerWithoutItsHeadIsAFailedReadAndWritesNothing(): void
    {
        $tracker = new ScriptedIssueTracker();
        $tracker->pullRequests = function (string $method): MockResponse {
            $this->sent[] = $method;

            return new MockResponse('{"state":"open"}', ['http_code' => 200]);
        };

        $this->expectException(ForgeReadFailed::class);

        try {
            new GitHubCiStartNudges($tracker->calls())->nudge($this->change());
        } finally {
            self::assertSame(['GET'], $this->sent);
        }
    }

    /**
     * @param array<string, list<int>> $answers the statuses GitHub gives each write of a state, in order
     */
    private function nudged(string $state, string $head, array $answers): CiStartNudge
    {
        $tracker = new ScriptedIssueTracker();
        $tracker->pullRequests = function (string $method, array $options) use ($state, $head, &$answers): MockResponse {
            if ('GET' === $method) {
                $this->sent[] = 'GET';

                return new MockResponse((string) json_encode(['state' => $state, 'head' => ['sha' => $head]]), ['http_code' => 200]);
            }

            $body = $options['body'] ?? '';
            $asked = json_decode(is_string($body) ? $body : '', true);
            $written = is_array($asked) && is_string($asked['state'] ?? null) ? $asked['state'] : '';
            $this->sent[] = $method.' '.$written;
            $status = array_shift($answers[$written]) ?? 500;

            return 200 === $status ? new MockResponse((string) json_encode(['state' => $written]), ['http_code' => 200]) : new MockResponse('{"message":"Refused"}', ['http_code' => $status]);
        };

        return new GitHubCiStartNudges($tracker->calls())->nudge($this->change());
    }

    private function change(): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL_REQUEST), new CommitId($this->head()), new DateTimeImmutable('2026-11-28T11:00:00Z'));
    }

    private function head(): string
    {
        return str_repeat('a', 40);
    }
}
