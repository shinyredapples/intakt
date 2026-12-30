<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\DrainNotice;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Budget\Contract\OwnerNoticesOfTheDay;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OutageNoticeRecord;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Domain\OwnerHoldRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineOwnerNotices;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(DoctrineOwnerNotices::class)]
#[CoversClass(DrainNotice::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(OwnerHolds::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(OwnerHoldEnd::class)]
#[UsesClass(OwnerHoldRecord::class)]
#[UsesClass(OutageNotice::class)]
#[UsesClass(OutageNoticeRecord::class)]
#[UsesClass(OwnerNoticesOfTheDay::class)]
#[UsesClass(Account::class)]
final class LongDrainNoticeTest extends KernelTestCase
{
    private MockClock $clock;
    private EntityManagerInterface $entities;

    /**
     * @return iterable<string, array{string}>
     */
    public static function holdStores(): iterable
    {
        yield 'a placed drain' => ['placed'];
        yield 'the owner\'s drain' => ['owner'];
    }

    #[DataProvider('holdStores')]
    public function testADrainOfExactlyTwoHoursIsNoNoticeYet(string $store): void
    {
        $this->drainFor($store, '+6 hours');

        $this->clock->sleep(2 * 3600 - 1);
        $aSecondBefore = $this->notices()->stillRunningOldestFirst();
        $this->clock->sleep(1);

        self::assertSame([[], []], [$aSecondBefore, $this->notices()->stillRunningOldestFirst()]);
    }

    #[DataProvider('holdStores')]
    public function testADrainOlderThanTwoHoursIsAnOwnerNoticeInBothReads(string $store): void
    {
        $this->drainFor($store, '+6 hours');

        $this->clock->sleep(2 * 3600 + 1);

        $expected = [['2026-11-02 08:00:00', '2026-11-02 14:00:00', '2026-11-02 10:00:00']];
        self::assertSame($expected, $this->drainsIn($this->notices()->stillRunningOldestFirst()));
        self::assertSame($expected, $this->drainsIn($this->notices()->waitingAndEndedOnTheDayOf($this->clock->now())->waitingOldestFirst));
    }

    public function testALongDrainThatNeverEndsByItselfIsANoticeWithoutAnEnd(): void
    {
        $this->ownerHolds()->place(SharedHold::Drain, OwnerHoldEnd::last());

        $this->clock->sleep(2 * 3600 + 1);

        self::assertSame([['2026-11-02 08:00:00', null, '2026-11-02 10:00:00']], $this->drainsIn($this->notices()->stillRunningOldestFirst()));
    }

    #[DataProvider('holdStores')]
    public function testALongDrainLeavesTheNoticesAtItsEnd(string $store): void
    {
        $this->drainFor($store, '+3 hours');

        $this->clock->sleep(3 * 3600 - 1);
        self::assertCount(1, $this->notices()->stillRunningOldestFirst());
        $this->clock->sleep(1);
        self::assertSame([], $this->notices()->stillRunningOldestFirst());
    }

    public function testALiftedOwnerDrainLeavesTheNoticesOnTheNextRead(): void
    {
        $this->drainFor('owner', '+6 hours');
        $this->clock->sleep(3 * 3600);
        self::assertCount(1, $this->notices()->stillRunningOldestFirst());

        self::assertTrue($this->ownerHolds()->lift(SharedHold::Drain));

        self::assertSame([], $this->notices()->stillRunningOldestFirst());
    }

    public function testOverlappingDrainsInBothStoresGiveOneNoticeFromTheEarliestStartToTheLatestEnd(): void
    {
        $this->drainFor('owner', '+6 hours');
        $this->clock->sleep(1800);
        $this->drainFor('placed', '+6 hours');
        $this->drainFor('placed', '+8 hours');

        $this->clock->sleep(3 * 3600);

        self::assertSame([['2026-11-02 08:00:00', '2026-11-02 16:30:00', '2026-11-02 10:00:00']], $this->drainsIn($this->notices()->stillRunningOldestFirst()));
    }

    public function testAnEndedOldDrainDoesNotAgeANewerOne(): void
    {
        $this->drainFor('placed', '+1 hour');
        $this->clock->sleep(3600);
        $this->drainFor('placed', '+6 hours');

        $this->clock->sleep(2 * 3600);
        self::assertSame([], $this->notices()->stillRunningOldestFirst());
        $this->clock->sleep(1);
        self::assertSame([['2026-11-02 09:00:00', '2026-11-02 15:00:00', '2026-11-02 11:00:00']], $this->drainsIn($this->notices()->stillRunningOldestFirst()));
    }

    public function testANoticeStaysWhenTheOldestDrainEndsWhileANewerOneItOverlappedHoldsOn(): void
    {
        $this->drainFor('owner', '+3 hours');
        $this->clock->sleep(7500);
        $this->drainFor('placed', '+4 hours');
        $whileBothHold = $this->drainsIn($this->notices()->stillRunningOldestFirst());

        $this->clock->sleep(3300);

        $drain = [['2026-11-02 08:00:00', '2026-11-02 14:05:00', '2026-11-02 10:00:00']];
        self::assertSame([$drain, $drain], [$whileBothHold, $this->drainsIn($this->notices()->stillRunningOldestFirst())]);
    }

    public function testADrainAgesFromTheStartOfAChainOfOverlappingDrainsThatAllEndedButTheLast(): void
    {
        $this->drainFor('placed', '+1 hour');
        $this->clock->sleep(1800);
        $this->drainFor('owner', '+1 hour');
        $this->clock->sleep(1800);
        $this->drainFor('placed', '+3 hours');

        $this->clock->sleep(3600 + 1);

        self::assertSame([['2026-11-02 08:00:00', '2026-11-02 12:00:00', '2026-11-02 10:00:00']], $this->drainsIn($this->notices()->stillRunningOldestFirst()));
    }

    public function testADrainPlacedWithinASecondIsNoNoticeAtExactlyTwoHoursAfterIt(): void
    {
        $this->clock = new MockClock('2026-11-02 08:00:00.600000 UTC');
        $this->drainFor('placed', '+6 hours');

        $this->clock->sleep(2 * 3600);
        $atTwoHours = $this->notices()->stillRunningOldestFirst();
        $this->clock->sleep(0.4);

        self::assertSame([[], [['2026-11-02 08:00:00', '2026-11-02 14:00:00', '2026-11-02 10:00:00']]], [$atTwoHours, $this->drainsIn($this->notices()->stillRunningOldestFirst())]);
    }

    public function testALongPauseIsNoOwnerNotice(): void
    {
        $this->ownerHolds()->place(SharedHold::Pause, $this->clock->now()->modify('+6 hours'));
        new DoctrineHolds($this->entities, $this->clock)->hold(SharedHold::Pause, $this->clock->now()->modify('+6 hours'));

        $this->clock->sleep(3 * 3600);

        self::assertSame([], $this->notices()->stillRunningOldestFirst());
    }

    public function testTheDrainNoticeTakesItsPlaceAmongTheOutagesByWhenItBecameANotice(): void
    {
        $this->drainFor('placed', '+6 hours');
        $this->outageNoticedAt('earlier', new DateTimeImmutable('2026-11-02T09:00:00+00:00'));
        $this->outageNoticedAt('later', new DateTimeImmutable('2026-11-02T11:00:00+00:00'));

        $this->clock->sleep(3 * 3600);

        self::assertSame(['earlier', 'drain', 'later'], $this->kindsIn($this->notices()->stillRunningOldestFirst()));
        self::assertSame(['earlier', 'drain', 'later'], $this->kindsIn($this->notices()->waitingAndEndedOnTheDayOf($this->clock->now())->waitingOldestFirst));
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->entities = $entities;
        $this->clock = new MockClock('2026-11-02 08:00:00 UTC');
    }

    private function drainFor(string $store, string $modifier): void
    {
        $until = $this->clock->now()->modify($modifier);
        if ('owner' === $store) {
            $this->ownerHolds()->place(SharedHold::Drain, $until);

            return;
        }

        new DoctrineHolds($this->entities, $this->clock)->hold(SharedHold::Drain, $until);
    }

    private function ownerHolds(): OwnerHolds
    {
        return new OwnerHolds($this->entities->getConnection(), $this->clock);
    }

    private function outageNoticedAt(string $account, DateTimeImmutable $noticedAt): void
    {
        $this->entities->persist(new OutageNoticeRecord(new Account(Provider::ClaudeCode, $account), new DateTimeImmutable('2026-11-02T07:00:00+00:00'), $noticedAt));
        $this->entities->flush();
    }

    private function notices(): DoctrineOwnerNotices
    {
        $this->entities->clear();

        return new DoctrineOwnerNotices($this->entities, $this->clock);
    }

    /**
     * @param list<OutageNotice|DrainNotice> $notices
     *
     * @return list<array{string, ?string, string}>
     */
    private function drainsIn(array $notices): array
    {
        $drains = array_values(array_filter($notices, static fn (OutageNotice|DrainNotice $notice): bool => $notice instanceof DrainNotice));

        return array_map(static fn (DrainNotice $notice): array => [$notice->placedAt->format('Y-m-d H:i:s'), $notice->until?->format('Y-m-d H:i:s'), $notice->noticedAt->format('Y-m-d H:i:s')], $drains);
    }

    /**
     * @param list<OutageNotice|DrainNotice> $notices
     *
     * @return list<string>
     */
    private function kindsIn(array $notices): array
    {
        return array_map(static fn (OutageNotice|DrainNotice $notice): string => $notice instanceof OutageNotice ? $notice->account->name : 'drain', $notices);
    }
}
