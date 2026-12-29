<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Contract\HeadWait;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewCap;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\ReviewCapAdmission;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\SendBackRedCi;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

// The newer look runs whole between the older look's read and its write, because that is the order in which an older red read could erase a newer green mark; the clock never moves, so only the look's own order can tell the two reads apart.
#[Group('persistence')]
#[CoversClass(LookAtQueuedHead::class)]
#[UsesClass(SendBackRedCi::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(CiState::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(HeadWait::class)]
#[UsesClass(ReviewCapAdmission::class)]
#[UsesClass(ReviewCap::class)]
#[UsesClass(HandleMissedCiStart::class)]
final class ReviewMarkOrderTest extends KernelTestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';

    private MockClock $clock;

    public function testAnOlderRedReadOfTheFirstAttemptWrittenAfterTheGreenReRunKeepsTheHeadHoldingTheReviewCap(): void
    {
        $created = $this->clock->now()->modify('-1 minute');
        $origin = new CiRunOrigin('tests', 'pull_request', new ChangeId('7'));
        $read = $this->queued();
        $newer = $this->lookWith($this->answering([new CiRun($origin, CiRunState::Succeeded, $created, 12)]));

        $this->lookWith($this->answeringAfter(static fn () => $newer($read), [new CiRun($origin, CiRunState::Failed, $created, 12)]))($read);

        self::assertSame([HeadWait::ForReviewer], $this->heads()->waits());
    }

    #[TestWith([false, false], 'later run start')]
    #[TestWith([true, false], 'rerun keeps its creation time')]
    #[TestWith([false, true], 'both reads include a later check')]
    public function testAnOlderRedReadWrittenLastCannotReopenAFullReviewCap(bool $sameStart, bool $laterCheck): void
    {
        $change = new ChangeId('7');
        $origin = new CiRunOrigin('checks', 'pull_request', $change);
        $red = new CiRun($origin, CiRunState::Failed, $this->clock->now()->modify('-2 seconds'));
        $green = new CiRun($origin, CiRunState::Succeeded, $sameStart ? $red->startedAt : $this->clock->now()->modify('-1 second'));
        $extra = $laterCheck ? [new CiRun(new CiRunOrigin('other', 'pull_request', $change), CiRunState::Succeeded, $this->clock->now())] : [];
        $read = $this->queued();
        $admission = new ReviewCapAdmission($this->heads(), 1, new NullLogger());
        $newer = $this->lookWith($this->answering([$green, ...$extra]));
        $refusedBetween = null;
        $older = $this->lookWith($this->answeringAfter(static function () use ($newer, $read, $admission, &$refusedBetween): void {
            $newer($read);
            $refusedBetween = !$admission->isWithinTheCap();
        }, [$red, ...$extra]));

        $older($read);

        self::assertSame([true, false], [$refusedBetween, $admission->isWithinTheCap()]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
        $this->heads()->queue(new PushedHead('alpha', new ChangeId('7'), new CommitId(self::HEAD)), $this->clock->now());
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads()->queued('alpha', new ChangeId('7'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    /**
     * @param list<CiRun> $runs
     */
    private function answering(array $runs): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturn(new CiState(new CommitId(self::HEAD), $runs));

        return $forge;
    }

    private function lookWith(HeadChecks $forge): LookAtQueuedHead
    {
        return new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->heads(), self::createStub(Ledger::class), new NullLogger()), new SendBackRedCi(new UncountedFailedJobs(), $this->heads(), self::createStub(Ledger::class), self::createStub(ChangeRequests::class), self::createStub(PublicationHolds::class), StoredSerializerFactory::create(), new NullLogger(), NoTransientRetries::create($this->manager()), NoMainToHold::create()), self::createStub(ChangeHeads::class), NoBlockerDetection::create(), NoBlockerDetection::holding(), NoMainConflicts::create($this->heads()));
    }

    // Runs the newer look inside the older look's forge read, because that is after the older look took its number and before it writes, the order the mark has to survive.
    /**
     * @param callable(): mixed $meanwhile
     * @param list<CiRun>       $runs
     */
    private function answeringAfter(callable $meanwhile, array $runs): HeadChecks
    {
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(static function () use ($meanwhile, $runs): CiState {
            $meanwhile();

            return new CiState(new CommitId(self::HEAD), $runs);
        });

        return $forge;
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads($this->manager());
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
