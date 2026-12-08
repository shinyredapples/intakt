<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\AdmittedHead;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewLaneChoice;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneChoice::class)]
#[UsesClass(LookedHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(AdmittedHead::class)]
final class ReviewLaneHeadsChosenPendingOverlapTest extends KernelTestCase
{
    public function testAnOverlappingTurnLeavesPreviouslyChosenHeadsDue(): void
    {
        $store = new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $commit = new CommitId(str_repeat('a', 40));
        foreach (['first', 'second'] as $project) {
            $store->queue(new PushedHead($project, $change, $commit), $clock->now());
            $head = $store->queued($project, $change) ?? throw new LogicException('The head was queued.');
            $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
            $clock->sleep(1);
        }

        $clock->sleep(1800);
        [$first, $second] = $store->due($clock->now());
        [$olderFirst, $olderSecond] = $store->due($clock->now());
        $wide = new ReviewLaneChoice([new LookedHead($first, HeadLook::Pending), new LookedHead($second, HeadLook::Pending)], [], []);
        $narrow = new ReviewLaneChoice([new LookedHead($olderFirst, HeadLook::Pending)], [new LookedHead($olderSecond, HeadLook::Pending)], [$olderSecond]);
        $later = $clock->now()->modify('+60 seconds');

        self::assertSame([$first, $second], $this->headsOf($store->chooseAllForReview($wide, $later)));
        $store->chooseAllForReview($narrow, $later);
        self::assertContains('second', array_column($store->due($clock->now()), 'project'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAChosenPendingHeadRemainsDueWhenATurnThatReadItEarlierPostponesIt(bool $pendingRerun): void
    {
        $store = new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $store->queue(new PushedHead('example', $change, new CommitId(str_repeat('a', 40))), $clock->now());
        $head = $store->queued('example', $change) ?? throw new LogicException('The head was queued.');
        $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
        if ($pendingRerun) {
            $store->recordFinished($head, $clock->now(), (int) $store->startLook($head));
            $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
        }

        $clock->sleep(1800);
        [$read] = $store->due($clock->now());
        $later = $clock->now()->modify('+60 seconds');

        self::assertSame([$read], $this->headsOf($store->chooseAllForReview(new ReviewLaneChoice([new LookedHead($read, HeadLook::Pending)], [], []), $later)));
        $store->lookAgainAtWhileUnmarked($read, $later);

        self::assertCount(1, $store->due($clock->now()));
    }

    public function testAChoiceFromAReadThatAPostponementAlreadyMovedIsRefused(): void
    {
        $store = new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $store->queue(new PushedHead('example', $change, new CommitId(str_repeat('a', 40))), $clock->now());
        $head = $store->queued('example', $change) ?? throw new LogicException('The head was queued.');
        $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
        $clock->sleep(1800);
        [$read] = $store->due($clock->now());
        $later = $clock->now()->modify('+60 seconds');

        $store->lookAgainAtWhileUnmarked($read, $later);

        self::assertSame([], $store->chooseAllForReview(new ReviewLaneChoice([new LookedHead($read, HeadLook::Pending)], [], []), $later));
    }

    #[TestWith([HeadLook::Pending], 'pending')]
    #[TestWith([HeadLook::Finished], 'finished')]
    public function testASecondChoiceFromAnOldReadIsRefused(HeadLook $look): void
    {
        $store = new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $store->queue(new PushedHead('example', $change, new CommitId(str_repeat('a', 40))), $clock->now());
        $head = $store->queued('example', $change) ?? throw new LogicException('The head was queued.');
        $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
        $clock->sleep(1800);
        [$readByFirstTurn] = $store->due($clock->now());
        [$readBySecondTurn] = $store->due($clock->now());
        [$readByThirdTurn] = $store->due($clock->now());
        if (HeadLook::Finished === $look) {
            $store->recordFinished($readByFirstTurn, $clock->now(), (int) $store->startLook($readByFirstTurn));
            [$readByFirstTurn] = $store->due($clock->now());
            [$readBySecondTurn] = $store->due($clock->now());
            [$readByThirdTurn] = $store->due($clock->now());
        }

        $later = $clock->now()->modify('+60 seconds');

        self::assertSame([$readByFirstTurn], $this->headsOf($store->chooseAllForReview(new ReviewLaneChoice([new LookedHead($readByFirstTurn, $look)], [], []), $later)));
        self::assertSame([], $store->chooseAllForReview(new ReviewLaneChoice([new LookedHead($readBySecondTurn, $look)], [], []), $later));
        $store->lookAgainAtWhileUnmarked($readByThirdTurn, $later);

        self::assertCount(1, $store->due($clock->now()));
    }

    public function testATurnThatReadTheHeadAfterTheChoiceStillPostponesAnUnchosenPendingHead(): void
    {
        $store = new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $store->queue(new PushedHead('example', $change, new CommitId(str_repeat('a', 40))), $clock->now());
        $head = $store->queued('example', $change) ?? throw new LogicException('The head was queued.');
        $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
        $clock->sleep(1800);
        [$read] = $store->due($clock->now());
        $later = $clock->now()->modify('+60 seconds');

        $store->chooseAllForReview(new ReviewLaneChoice([new LookedHead($read, HeadLook::Pending)], [], []), $later);
        [$readAfterTheChoice] = $store->due($clock->now());
        $store->chooseAllForReview(new ReviewLaneChoice([], [], [$readAfterTheChoice]), $later);

        self::assertSame([], $store->due($clock->now()));
    }

    public function testACiLookStartedBeforeTheChoiceStillRecordsItsResult(): void
    {
        $store = new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $store->queue(new PushedHead('example', $change, new CommitId(str_repeat('a', 40))), $clock->now());
        $head = $store->queued('example', $change) ?? throw new LogicException('The head was queued.');
        $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
        $clock->sleep(1800);
        [$read] = $store->due($clock->now());
        $choice = new ReviewLaneChoice([new LookedHead($read, HeadLook::Pending)], [], []);

        $inFlightLook = $store->startLook($read) ?? throw new LogicException('The look started.');
        self::assertSame([$read], $this->headsOf($store->chooseAllForReview($choice, $clock->now()->modify('+60 seconds'))));
        $store->recordFinished($read, $clock->now(), $inFlightLook);

        self::assertNotNull($store->queued('example', $change)?->ciFinishedAt);
    }

    public function testAPendingChoiceIsRefusedOnceANewerLookRecordedRedCi(): void
    {
        $store = new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
        $clock = new MockClock('2026-12-06 10:00:00 UTC');
        $change = new ChangeId('7');
        $store->queue(new PushedHead('example', $change, new CommitId(str_repeat('a', 40))), $clock->now());
        $head = $store->queued('example', $change) ?? throw new LogicException('The head was queued.');
        $store->recordPending($head, $clock->now(), (int) $store->startLook($head));
        $clock->sleep(1800);
        [$read] = $store->due($clock->now());
        $store->recordFailed($read, (int) $store->startLook($read));

        self::assertSame([], $store->chooseAllForReview(new ReviewLaneChoice([new LookedHead($read, HeadLook::Pending)], [], []), $clock->now()));
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
    }

    /**
     * @param list<AdmittedHead> $admitted
     *
     * @return list<ReviewLaneHead>
     */
    private function headsOf(array $admitted): array
    {
        return array_map(static fn (AdmittedHead $head): ReviewLaneHead => $head->head, $admitted);
    }
}
