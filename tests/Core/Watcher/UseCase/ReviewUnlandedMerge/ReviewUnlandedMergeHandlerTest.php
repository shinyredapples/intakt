<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ReviewUnlandedMerge;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Merge\Contract\MergeLeftUnlanded;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\FindChangedPullRequests;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Core\Watcher\UseCase\ReviewUnlandedMerge\ReviewUnlandedMergeHandler;
use Intakt\Core\Watcher\UseCase\ReviewUnlandedMerge\UnlandedMergeWaits;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\PendingHeads;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Watcher\UseCase\FindChangedPullRequests\RecordedForge;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Change 7 starts listed at the merge, left to its landing turn and marked queued, because that is how a listing during that turn leaves it.
#[Group('persistence')]
#[CoversClass(ReviewUnlandedMergeHandler::class)]
#[CoversClass(UnlandedMergeWaits::class)]
#[CoversClass(FindChangedPullRequests::class)]
#[CoversClass(SeenListings::class)]
#[UsesClass(PendingHeads::class)]
#[UsesClass(SeenChange::class)]
#[UsesClass(MergeLeftUnlanded::class)]
final class ReviewUnlandedMergeHandlerTest extends KernelTestCase
{
    private RecordedForge $forge;

    private FindChangedPullRequests $find;

    private PendingHeads $pending;

    private OpenChange $merge;

    private ReviewUnlandedMergeHandler $handler;

    public function testAMergeSeenAsQueuedIsQueuedAndWaitedOnAgain(): void
    {
        ($this->handler)(new MergeLeftUnlanded('alpha', '7', $this->merge->head->hash));

        self::assertEquals([[$this->merge], [$this->merge]], [$this->find->unqueued('alpha'), $this->pending->dueFor('alpha')]);
    }

    public function testAMergeThatIsNoLongerThePullRequestsHeadIsLeftAlone(): void
    {
        ($this->handler)(new MergeLeftUnlanded('alpha', '7', str_repeat('b', 40)));
        ($this->handler)(new MergeLeftUnlanded('alpha', '8', $this->merge->head->hash));

        self::assertSame([[], []], [$this->find->unqueued('alpha'), $this->pending->dueFor('alpha')]);
    }

    // A full listing for another pull request's sake shows the merge as it was, so it makes nothing pending and the message is still the only one to name the merge.
    public function testAMergeListedAgainWithoutAChangeBeforeTheMessageIsStillSentBack(): void
    {
        $other = RecordedForge::change('8', 'b', '2026-12-19T10:01:00Z');
        $this->forge->opens('alpha', $this->merge, $other);
        self::assertEquals([$other], ($this->find)('alpha'));

        ($this->handler)(new MergeLeftUnlanded('alpha', '7', $this->merge->head->hash));

        self::assertEquals([$this->merge], $this->pending->dueFor('alpha'));
    }

    // The lane took the merge between the two deliveries, because a late second one must then leave its answer alone.
    public function testASecondDeliveryLeavesAMergeTheReviewLaneTookSinceAlone(): void
    {
        $message = new MergeLeftUnlanded('alpha', '7', $this->merge->head->hash);
        ($this->handler)($message);
        $this->find->markQueued('alpha', $this->merge);
        $this->pending->forget('alpha', $this->merge);

        ($this->handler)($message);

        self::assertSame([[], []], [$this->find->unqueued('alpha'), $this->pending->dueFor('alpha')]);
    }

    // Each merge that did not land is a head of its own, so an earlier one of the same pull request must not hold it back.
    public function testALaterMergeOfTheSamePullRequestIsSentBackToo(): void
    {
        ($this->handler)(new MergeLeftUnlanded('alpha', '7', $this->merge->head->hash));
        $later = RecordedForge::change('7', 'c', '2026-12-19T10:02:00Z');
        $this->forge->opens('alpha', $later);
        ($this->find)('alpha');
        $this->find->leaveToLanding('alpha', [$later]);
        $this->find->markQueued('alpha', $later);

        ($this->handler)(new MergeLeftUnlanded('alpha', '7', $later->head->hash));

        self::assertEquals([[$later], [$later]], [$this->find->unqueued('alpha'), $this->pending->dueFor('alpha')]);
    }

    public function testAMergeWaitsWhileAListingRuns(): void
    {
        $this->find->whileListing('alpha', function (): void {
            try {
                ($this->handler)(new MergeLeftUnlanded('alpha', '7', $this->merge->head->hash));
                self::fail('The running listing must hold the merge back.');
            } catch (UnlandedMergeWaits $waits) {
                self::assertSame(5_000, $waits->getRetryDelay());
            }
        });

        self::assertSame([], $this->pending->dueFor('alpha'));
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $entities = self::getContainer()->get(EntityManagerInterface::class);
        $this->forge = new RecordedForge();
        $this->merge = RecordedForge::change('7', 'a', '2026-12-19T10:00:00Z');
        $this->forge->opens('alpha', $this->merge);
        $this->find = new FindChangedPullRequests($this->forge, new SeenListings($entities, new LockFactory(new InMemoryStore())), new NullLogger());
        $this->pending = new PendingHeads($entities, new MockClock('2026-12-19 10:05:00', 'UTC'));
        $this->handler = new ReviewUnlandedMergeHandler($this->find, $this->pending, $entities->getConnection());
        ($this->find)('alpha');
        $this->find->leaveToLanding('alpha', [$this->merge]);
        $this->find->markQueued('alpha', $this->merge);
    }
}
