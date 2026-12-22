<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use DateTimeImmutable;
use Intakt\Core\Build\UseCase\ReworkPullRequest\BlockerMergeRequests;
use Intakt\Core\Build\UseCase\ReworkPullRequest\SentBackHead;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SentBackHead::class)]
final class SentBackHeadTest extends TestCase
{
    private const string ADDRESS = 'https://github.com/acme/app/pull/7';

    public function testAHeadWithAChangeRequestIsSentBack(): void
    {
        self::assertTrue($this->sentBack(CiRunState::Succeeded, true)->isSentBack('app', $this->change()));
    }

    public function testAHeadWithAFailedCheckIsSentBack(): void
    {
        self::assertTrue($this->sentBack(CiRunState::Failed, false)->isSentBack('app', $this->change()));
    }

    public function testAHeadWithPassingChecksAndNoChangeRequestIsNotSentBack(): void
    {
        self::assertFalse($this->sentBack(CiRunState::Succeeded, false)->isSentBack('app', $this->change()));
    }

    private function sentBack(CiRunState $state, bool $asked): SentBackHead
    {
        $head = new CommitId(str_repeat('a', 40));
        $checks = self::createStub(HeadChecks::class);
        $checks->method('ciStateOf')->willReturn(new CiState($head, [new CiRun(new CiRunOrigin('ci', 'pull_request', new ChangeId(self::ADDRESS)), $state, new DateTimeImmutable('2026-11-10T10:00:00Z'))]));
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('areAskedOn')->willReturn($asked);

        return new SentBackHead($checks, $requests, new BlockerMergeRequests(new InMemoryLedger()));
    }

    private function change(): OpenChange
    {
        return new OpenChange(new ChangeId(self::ADDRESS), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-11-10T10:00:00Z'));
    }
}
