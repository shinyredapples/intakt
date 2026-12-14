<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\HandleMissedCiStart\HandleMissedCiStart;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\LookAtQueuedHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MarkConfirmedBlocker;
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
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

// The newer look runs whole between the older look's read and its write, because only the stored row, not the head the older look read, can tell which look first found the head green.
#[CoversClass(LookAtQueuedHead::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(MarkConfirmedBlocker::class)]
#[UsesClass(SendBackRedCi::class)]
#[UsesClass(HandleMissedCiStart::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(CiState::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
final class BlockerDetectionOrderTest extends KernelTestCase
{
    private const string HEAD = '4871cccccccccccccccccccccccccccccccccccc';

    private MockClock $clock;

    private int $asked = 0;

    public function testAnOlderGreenLookThatANewerRedLookOutranAsksForNoBlocker(): void
    {
        $read = $this->queued();
        $newer = $this->lookWith($this->answering(CiRunState::Failed));

        $this->lookWith($this->answeringAfter(static fn () => $newer($read), CiRunState::Succeeded))($read);

        self::assertSame(0, $this->asked);
    }

    public function testOfTwoOverlappingGreenLooksOnlyTheOneWrittenFirstAsksForABlocker(): void
    {
        $read = $this->queued();
        $newer = $this->lookWith($this->answering(CiRunState::Succeeded));

        $this->lookWith($this->answeringAfter(static fn () => $newer($read), CiRunState::Succeeded))($read);

        self::assertSame(1, $this->asked);
    }

    public function testAGreenLookAfterARedLookAsksForABlockerAgain(): void
    {
        $this->lookWith($this->answering(CiRunState::Succeeded))($this->queued());
        $this->lookWith($this->answering(CiRunState::Failed))($this->queued());

        $this->lookWith($this->answering(CiRunState::Succeeded))($this->queued());

        self::assertSame(2, $this->asked);
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        new SchemaTool($this->manager())->createSchema($this->manager()->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-11 10:00:00 UTC');
        $this->asked = 0;
        $this->heads()->queue(new PushedHead('widget', new ChangeId('4871'), new CommitId(self::HEAD)), $this->clock->now());
    }

    private function queued(): ReviewLaneHead
    {
        $queued = $this->heads()->queued('widget', new ChangeId('4871'));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);

        return $queued;
    }

    private function answering(CiRunState $state): HeadChecks
    {
        return $this->answeringAfter(static fn (): null => null, $state);
    }

    // Runs the newer look inside the older look's forge read, because that is after the older look took its number and before it writes.
    /**
     * @param callable(): mixed $meanwhile
     */
    private function answeringAfter(callable $meanwhile, CiRunState $state): HeadChecks
    {
        $run = new CiRun(new CiRunOrigin('checks', 'pull_request', new ChangeId('4871')), $state, $this->clock->now()->modify('-1 minute'), 12);
        $forge = self::createStub(HeadChecks::class);
        $forge->method('ciStateOf')->willReturnCallback(static function () use ($meanwhile, $run): CiState {
            $meanwhile();

            return new CiState(new CommitId(self::HEAD), [$run]);
        });

        return $forge;
    }

    private function lookWith(HeadChecks $forge): LookAtQueuedHead
    {
        return new LookAtQueuedHead($forge, $this->heads(), $this->clock, new NullLogger(), new HandleMissedCiStart(self::createStub(CiStartNudges::class), $this->heads(), self::createStub(Ledger::class), new NullLogger()), new SendBackRedCi(new UncountedFailedJobs(), $this->heads(), self::createStub(Ledger::class), self::createStub(ChangeRequests::class), self::createStub(PublicationHolds::class), StoredSerializerFactory::create(), new NullLogger()), self::createStub(ChangeHeads::class), NoBlockerDetection::asking($this->countingIssues()));
    }

    // Answers no issue, so detection stops after counting that a look asked.
    private function countingIssues(): IssueOfChange
    {
        $asked = &$this->asked;

        return new class($asked) implements IssueOfChange {
            public function __construct(private int &$asked)
            {
            }

            public function issueOf(string $project, ChangeId $change): ?int
            {
                ++$this->asked;

                return null;
            }
        };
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
