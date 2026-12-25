<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\QueuedRound;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Watcher\Contract\ReplacedHeads;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\StoredReplacedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\StartedRounds;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// Marked by the watcher's own writers, so the test fails when one of them stops leaving the mark the answer reads.
#[Group('persistence')]
#[CoversClass(StoredReplacedHeads::class)]
#[UsesClass(StartedRounds::class)]
#[UsesClass(StartedRound::class)]
final class StoredReplacedHeadsTest extends KernelTestCase
{
    private const string FIX = 'https://github.com/acme/widget/pull/5445';

    private StartedRounds $rounds;

    public function testTheRoundOfAMovedHeadIsReplaced(): void
    {
        $this->startAt('a', 'round-1');

        $this->rounds->markStaleOnce($this->roundAt('a'), static function (): void {});

        self::assertTrue($this->replacedHeads()->wasReplaced('round-1'));
    }

    public function testARoundOnTheCurrentHeadIsNotReplaced(): void
    {
        $this->startAt('a', 'round-1');

        self::assertFalse($this->replacedHeads()->wasReplaced('round-1'));
    }

    public function testARoundWithdrawnForAFailedCheckIsNotReplaced(): void
    {
        $this->startAt('a', 'round-1');

        $this->rounds->oweWithdrawalOnce($this->roundAt('a'), WithdrawalCause::FailedCheck, static function (): void {});

        self::assertFalse($this->replacedHeads()->wasReplaced('round-1'));
    }

    public function testAMovedRoundWithdrawnSinceIsNoProofOfAReplacement(): void
    {
        $this->startAt('a', 'round-1');
        $this->rounds->markStaleOnce($this->roundAt('a'), static function (): void {});

        $this->rounds->oweWithdrawalOnce($this->roundAt('a'), WithdrawalCause::CiCancelled, static function (): void {});

        self::assertFalse($this->replacedHeads()->wasReplaced('round-1'));
    }

    public function testTheRoundOfANewerHeadAloneReplacesNothing(): void
    {
        $this->startAt('a', 'round-1');

        $this->startAt('b', 'round-2');

        self::assertSame([false, false], array_map($this->replacedHeads()->wasReplaced(...), ['round-1', 'round-2']));
    }

    public function testARoundTheWatcherDidNotStartIsNotReplaced(): void
    {
        self::assertFalse($this->replacedHeads()->wasReplaced('round-of-a-local-branch'));
    }

    public function testNeitherRoundOfAReturnedHeadIsReplaced(): void
    {
        $this->startAt('a', 'round-1');
        $this->rounds->recordOnce($this->roundAt('a'), static function (): void {});
        $this->rounds->markStaleOnce($this->roundAt('a'), static function (): void {});

        $this->startAt('a', 'round-2');

        self::assertSame([false, false], array_map($this->replacedHeads()->wasReplaced(...), ['round-1', 'round-2']));
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->rounds = self::getContainer()->get(StartedRounds::class);
    }

    private function startAt(string $head, string $round): void
    {
        $this->rounds->startOnce('alpha', $this->open($head), static fn (): QueuedRound => new QueuedRound($round, '/nowhere'));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function roundAt(string $head): StartedRound
    {
        return $this->rounds->roundAt('alpha', $this->open($head)) ?? self::fail('No round was started on the head.');
    }

    private function open(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::FIX), new CommitId(str_repeat($head, 40)), new DateTimeImmutable('2026-12-22T00:00:00Z'));
    }

    // The application's own, so the contract's alias is proven too.
    private function replacedHeads(): ReplacedHeads
    {
        return self::getContainer()->get(ReplacedHeads::class);
    }
}
