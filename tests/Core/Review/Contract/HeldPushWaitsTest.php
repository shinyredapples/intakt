<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HeldPushWaits::class)]
#[CoversClass(HeldPush::class)]
#[CoversClass(HeldPushNotRecorded::class)]
final class HeldPushWaitsTest extends TestCase
{
    private InMemoryLedger $lines;

    private Ledger $ledger;

    private HeldPushWaits $waits;

    public function testAPushBegunTwiceAndEndedTwiceLeavesOneLineOfEach(): void
    {
        $this->waits->begin($this->push('a'));
        $this->waits->begin($this->push('a'));
        $begun = $this->waits->standing();
        $this->waits->end($this->push('a'));
        $this->waits->end($this->push('a'));

        self::assertEquals([[$this->push('a')], []], [$begun, $this->waits->standing()]);
        self::assertSame([LedgerEventKind::PushApprovalAsked, LedgerEventKind::PushApprovalEnded], $this->lines->kinds());
    }

    public function testANewerCommitOfTheIssueWaitsInPlaceOfTheOlderOne(): void
    {
        $this->waits->begin($this->push('a'));
        $this->waits->begin($this->push('b'));

        self::assertEquals([$this->push('b')], $this->waits->standing());
    }

    // Written past the end's own look, because another worker can record the newer commit between that look and the line.
    public function testALateEndOfTheOlderCommitLeavesTheNewerOneWaiting(): void
    {
        $this->waits->begin($this->push('a'));
        $this->waits->begin($this->push('b'));
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::PushApprovalEnded, json_encode(['project' => 'alpha', 'issue' => 7, 'head' => str_repeat('a', 40)], JSON_THROW_ON_ERROR)))->succeeded());

        self::assertEquals($this->push('b'), $this->waits->of('alpha', 7));
    }

    public function testACommitAskedAboutAgainAfterItsWaitEndedWaitsAgain(): void
    {
        $this->waits->begin($this->push('a'));
        $this->waits->end($this->push('a'));
        $this->waits->begin($this->push('a'));

        self::assertEquals([$this->push('a')], $this->waits->standing());
    }

    public function testTheSameIssueNumberOfTwoProjectsIsTwoWaits(): void
    {
        $this->waits->begin($this->push('a'));
        $this->waits->begin(new HeldPush('beta', 7, str_repeat('a', 40)));
        $this->waits->end($this->push('a'));

        self::assertEquals([null, [new HeldPush('beta', 7, str_repeat('a', 40))]], [$this->waits->of('alpha', 7), $this->waits->standing()]);
    }

    public function testAWaitTheLedgerRefusesIsAFailureThatNamesTheCommit(): void
    {
        $waits = new HeldPushWaits(new InMemoryLedger(accepted: 0));

        $this->expectException(HeldPushNotRecorded::class);
        $this->expectExceptionMessage('The wait for the push approval of '.str_repeat('a', 40).' could not be recorded: the ledger is down');

        $waits->begin($this->push('a'));
    }

    protected function setUp(): void
    {
        $this->lines = new InMemoryLedger();
        $this->ledger = new ReadBackLedger($this->lines);
        $this->waits = new HeldPushWaits($this->ledger);
    }

    private function push(string $commit): HeldPush
    {
        return new HeldPush('alpha', 7, str_repeat($commit, 40));
    }
}
