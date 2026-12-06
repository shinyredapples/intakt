<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(LookAtQueuedHead::class)]
#[CoversClass(HeadLook::class)]
#[UsesClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
final class LookAtQueuedHeadTest extends KernelTestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private MockClock $clock;

    public function testAPendingHeadGoesBackToItsQueueWithALookAgainTimeAndHoldsNothing(): void
    {
        $this->queue();

        $look = $this->lookWith($this->answering(CiRunState::Unfinished))($this->queued());

        $queued = $this->queued();
        self::assertSame([HeadLook::Pending, '10:00:30', '10:00:00'], [$look, $queued->lookAgainAt->format('H:i:s'), $queued->pendingSince?->format('H:i:s')]);
        self::assertSame([0, 0], [$this->rowsIn('build_slot'), $this->rowsIn('lane_task')], 'A pending head takes no slot and starts no lane task.');
        self::assertTrue($this->heads()->takeForReview($queued), 'The pending head is still queued, not taken.');
    }

    public function testAQueuedRunCountsAsPending(): void
    {
        $this->queue();

        self::assertSame(HeadLook::Pending, $this->lookWith($this->answering(CiRunState::Queued))($this->queued()));
    }

    public function testAHeadWithoutRunsGetsALookAgainTimeAndNoPendingSinceAlsoThirtyMinutesLater(): void
    {
        $this->queue();
        $look = $this->lookWith($this->answering())($this->queued());
        $this->clock->sleep(30 * 60);

        $later = $this->lookWith($this->answering())($this->queued());

        $queued = $this->queued();
        self::assertSame([HeadLook::NoRuns, HeadLook::NoRuns, '10:30:30', null], [$look, $later, $queued->lookAgainAt->format('H:i:s'), $queued->pendingSince]);
    }

    // Both turns read the row before either wrote, because that is the order in which a failed read could clear the other turn's pending read.
    public function testAFailedCiReadKeepsThePendingSinceAnotherTurnRecorded(): void
    {
        $this->queue();
        $readByA = $this->queued();
        $readByB = $this->queued();
        $this->lookWith($this->answering(CiRunState::Unfinished))($readByA);
        $this->clock->sleep(60);

        $look = $this->lookWith($this->failing())($readByB);

        $queued = $this->queued();
        self::assertSame([HeadLook::Unread, '10:00:00', '10:01:30'], [$look, $queued->pendingSince?->format('H:i:s'), $queued->lookAgainAt->format('H:i:s')]);
    }

    public function testAFailedCiReadOfAFreshHeadLeavesPendingSinceEmpty(): void
    {
        $this->queue();

        $this->lookWith($this->failing())($this->queued());

        self::assertSame(['10:00:30', null], [$this->queued()->lookAgainAt->format('H:i:s'), $this->queued()->pendingSince]);
    }

    public function testAnAnswerAboutAnotherHeadCountsAsNoRead(): void
    {
        $this->queue();
        $other = new CiState(new CommitId('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'), [$this->ciRun(CiRunState::Unfinished)]);
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturn($other);

        $look = $this->lookWith($forge)($this->queued());

        self::assertSame([HeadLook::Unread, null], [$look, $this->queued()->pendingSince]);
    }

    public function testAHeadWithFinishedCiKeepsItsTimes(): void
    {
        $this->queue();

        $look = $this->lookWith($this->answering(CiRunState::Succeeded))($this->queued());

        self::assertSame([HeadLook::Finished, '10:00:00', null], [$look, $this->queued()->lookAgainAt->format('H:i:s'), $this->queued()->pendingSince]);
    }

    public function testAFailedRunFinishesTheHeadWhileAnotherStillRuns(): void
    {
        $this->queue();

        self::assertSame(HeadLook::Finished, $this->lookWith($this->answering(CiRunState::Failed, CiRunState::Unfinished))($this->queued()));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
    }

    private function queue(): void
    {
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId(self::HEAD)), $this->clock->now());
    }

    private function answering(CiRunState ...$states): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturn(new CiState(new CommitId(self::HEAD), array_values(array_map($this->ciRun(...), $states))));

        return $forge;
    }

    private function ciRun(CiRunState $state): CiRun
    {
        $startedAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', '2026-12-06 09:59', new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $startedAt);

        return new CiRun(new CiRunOrigin('tests', 'pull_request', new ChangeId('7')), $state, $startedAt);
    }

    private function lookWith(HeadChecks $forge): LookAtQueuedHead
    {
        return new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger());
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function rowsIn(string $table): int
    {
        $rows = $this->manager()->getConnection()->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $table));
        self::assertIsNumeric($rows);

        return (int) $rows;
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function failing(): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willThrowException(new ForgeReadFailed('The forge did not answer.'));

        return $forge;
    }
}
