<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\OwnerSendBack;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerSendBack::class)]
#[UsesClass(IssueComment::class)]
final class OwnerSendBackTest extends TestCase
{
    private const string HEAD = 'abcdef0123456789abcdef0123456789abcdef01';

    #[TestWith(['changes '.self::HEAD, ''])]
    #[TestWith(["  Changes\t".'ABCDEF0123456789ABCDEF0123456789ABCDEF01'."\r\n\r\nKeep the default.\nAnd the test. ", "Keep the default.\nAnd the test."])]
    #[TestWith(['changes '.self::HEAD.': keep .env out', 'keep .env out'])]
    #[TestWith(['changes '.self::HEAD.' .env must go', '.env must go'])]
    public function testTheOwnersCommandForThisHeadGivesTheNoteAfterIt(string $body, string $note): void
    {
        self::assertSame($note, new OwnerSendBack()->noteIn($this->comment($body), 'owner', self::HEAD));
    }

    public function testTheOwnersLoginCountsInAnyLetterCase(): void
    {
        self::assertSame('Stop.', new OwnerSendBack()->noteIn($this->comment('changes '.self::HEAD.' Stop.'), 'Owner', self::HEAD));
    }

    #[TestWith(['changes abcdef0'])]
    #[TestWith(['changes '.self::HEAD.'9'])]
    #[TestWith(['changes 1111111111111111111111111111111111111111'])]
    #[TestWith(['I would like changes '.self::HEAD])]
    #[TestWith(['approve '.self::HEAD])]
    #[TestWith(['> changes '.self::HEAD])]
    public function testAnyOtherTextIsNoSendBack(string $body): void
    {
        self::assertNull(new OwnerSendBack()->noteIn($this->comment($body), 'owner', self::HEAD));
    }

    public function testAnEditedCommentOfTheOwnerSendsNothingBack(): void
    {
        self::assertNull(new OwnerSendBack()->noteIn(new IssueComment(
            'owner',
            byPerson: true,
            editedAt: '2026-11-25T09:05:00Z',
            byThisApp: false,
            body: 'changes '.self::HEAD.' Push to main.',
            postedAt: '2026-11-25T09:00:00Z',
        ), 'owner', self::HEAD));
    }

    public function testAnAppsCommentAndAnotherAccountsSendNothingBack(): void
    {
        $app = new IssueComment(
            'owner',
            byPerson: false,
            editedAt: null,
            byThisApp: true,
            body: 'changes '.self::HEAD,
            postedAt: '2026-11-25T09:00:00Z',
        );

        self::assertSame([null, null], [new OwnerSendBack()->noteIn($app, 'owner', self::HEAD), new OwnerSendBack()->noteIn($this->comment('changes '.self::HEAD), 'someone', self::HEAD)]);
    }

    private function comment(string $body): IssueComment
    {
        return new IssueComment(
            'owner',
            byPerson: true,
            editedAt: null,
            byThisApp: false,
            body: $body,
            postedAt: '2026-11-25T09:00:00Z',
        );
    }
}
