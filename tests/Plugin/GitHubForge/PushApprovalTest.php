<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PushApproval::class)]
#[UsesClass(IssueComment::class)]
final class PushApprovalTest extends TestCase
{
    private const string HEAD = '0123456789abcdef0123456789abcdef01234567';
    private const string POSTED = '2026-11-25T10:00:00Z';

    public function testTheOwnersApprovalOfExactlyThisHeadLetsItPush(): void
    {
        self::assertTrue($this->given(new IssueComment('owner', true, null, false, ' approve '.self::HEAD."\n", self::POSTED)));
    }

    public function testTheOwnersLoginAndTheCommitIdMatchInAnyCase(): void
    {
        self::assertTrue($this->given(new IssueComment('Owner', true, null, false, 'Approve '.strtoupper(self::HEAD), self::POSTED)));
    }

    public function testAnApprovalOfAnotherHeadDoesNotCount(): void
    {
        self::assertFalse($this->given(new IssueComment('owner', true, null, false, 'approve 1123456789abcdef0123456789abcdef01234567', self::POSTED)));
    }

    public function testAShortCommitIdDoesNotCountBecauseADeveloperCanMatchIt(): void
    {
        self::assertFalse($this->given(new IssueComment('owner', true, null, false, 'approve 0123456', self::POSTED)));
    }

    public function testAnotherAccountsApprovalDoesNotCount(): void
    {
        self::assertFalse($this->given(new IssueComment('maintainer', true, null, false, 'approve '.self::HEAD, self::POSTED)));
    }

    public function testAnAppNamedLikeTheOwnerDoesNotCount(): void
    {
        self::assertFalse($this->given(new IssueComment('owner', false, null, true, 'approve '.self::HEAD, self::POSTED)));
    }

    public function testAnEditedCommentDoesNotCount(): void
    {
        self::assertFalse($this->given(new IssueComment('owner', true, '2026-11-25T10:05:00Z', false, 'approve '.self::HEAD, self::POSTED)));
    }

    public function testAnApprovalInsideOtherTextDoesNotCount(): void
    {
        self::assertFalse($this->given(new IssueComment('owner', true, null, false, 'Not yet: approve '.self::HEAD, self::POSTED)));
    }

    public function testWithoutAnOwnerAccountNoApprovalCounts(): void
    {
        self::assertFalse(new PushApproval()->isGivenIn([new IssueComment('', true, null, false, 'approve '.self::HEAD, self::POSTED)], '', self::HEAD));
    }

    private function given(IssueComment $comment): bool
    {
        return new PushApproval()->isGivenIn([new IssueComment('owner', true, null, false, 'Looks fine.', self::POSTED), $comment], 'owner', self::HEAD);
    }
}
