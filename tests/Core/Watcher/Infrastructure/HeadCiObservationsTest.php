<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Watcher\Contract\GreenHead;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Core\Watcher\Infrastructure\HeadCiObservations;
use Intakt\Core\Watcher\Infrastructure\StoredGreenHeads;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(HeadCiObservations::class)]
#[CoversClass(StoredGreenHeads::class)]
#[CoversClass(ListedHeads::class)]
#[UsesClass(ListedHead::class)]
#[CoversClass(SeenChange::class)]
#[CoversClass(SeenListings::class)]
#[UsesClass(GreenHead::class)]
#[UsesClass(StartedRound::class)]
#[UsesClass(HeadDecision::class)]
final class HeadCiObservationsTest extends KernelTestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string NEXT_HEAD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private EntityManagerInterface $entities;
    private MockClock $clock;
    private HeadCiObservations $observations;

    public function testAGreenReadRecordsTheMomentAndALaterGreenReadKeepsTheFirst(): void
    {
        $this->seen('1', self::HEAD);

        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));
        $this->clock->modify('+90 seconds');
        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));

        self::assertSame('2026-11-02 10:00:00.000000', $this->greenSince('1'));
    }

    public function testAPendingRedOrCancelledReadEndsTheGreenInterval(): void
    {
        foreach ([HeadAdmission::Pending, HeadAdmission::Red, HeadAdmission::CiCancelled] as $change => $admission) {
            $change = (string) $change;
            $this->seen($change, self::HEAD);
            $this->observations->observe('alpha', $this->decision($change, self::HEAD, HeadAdmission::Green));

            $this->observations->observe('alpha', $this->decision($change, self::HEAD, $admission));

            self::assertNull($this->greenSince($change), $admission->value);
        }
    }

    public function testAReadOfAnotherHeadThanTheListedOneMarksNothing(): void
    {
        $this->seen('1', self::NEXT_HEAD);

        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));

        self::assertNull($this->greenSince('1'));
    }

    public function testANewHeadInTheListingDropsTheMomentOfTheOldOne(): void
    {
        $this->seen('1', self::HEAD);
        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));
        $this->entities->clear();

        $seen = $this->entities->find(SeenChange::class, ['project' => 'alpha', 'change' => '1']);
        self::assertInstanceOf(SeenChange::class, $seen);
        $seen->see($this->open('1', self::NEXT_HEAD));
        $this->entities->flush();

        self::assertNull($this->greenSince('1'));
    }

    // The order is forced, because a database that does not serialize the two workers lets the old head's observation land after the listing read the row.
    public function testAnObservationTheListingNeverReadIsNotKeptOnTheNewHead(): void
    {
        $this->seen('1', self::HEAD);
        $this->entities->getConnection()->executeStatement('UPDATE watcher_seen_change SET green_since = ?, green_head = head', ['2026-11-02 10:00:00.000000']);

        new SeenListings($this->entities, new LockFactory(new InMemoryStore()))->record('alpha', [$this->open('1', self::NEXT_HEAD)], null);

        self::assertNull($this->greenSince('1'));
    }

    public function testAHeadTheReleaseBeforeReplacedIsNotListedWithTheMomentOfTheOldOne(): void
    {
        $this->greenHeadReplacedByTheReleaseBefore();

        self::assertSame([], new StoredGreenHeads($this->entities)->since($this->clock->now()));
    }

    public function testTheOwnerQueueCannotUseTheGreenReadOfTheHeadBeforeAReplacement(): void
    {
        $this->greenHeadReplacedByTheReleaseBefore();
        $listed = new ListedHeads($this->entities);

        self::assertFalse($listed->wasReadGreen(new ListedHead('alpha', '1', self::NEXT_HEAD)));
        self::assertFalse($listed->wasReadGreen(new ListedHead('alpha', '1', self::HEAD)));
    }

    public function testTheGreenReadBelongsOnlyToTheListedPullRequestOfThatProject(): void
    {
        $this->seen('1', self::HEAD);
        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));
        $listed = new ListedHeads($this->entities);

        self::assertFalse($listed->wasReadGreen(new ListedHead('beta', '1', self::HEAD)));
        self::assertFalse($listed->wasReadGreen(new ListedHead('alpha', '2', self::HEAD)));
        self::assertFalse($listed->wasReadGreen(new ListedHead('alpha', '1', self::NEXT_HEAD)));
        self::assertTrue($listed->wasReadGreen(new ListedHead('alpha', '1', self::HEAD)));
    }

    public function testTheFirstGreenReadOfAHeadTheReleaseBeforeReplacedStartsItsOwnMomentAndTheNextKeepsIt(): void
    {
        $this->greenHeadReplacedByTheReleaseBefore();

        $this->observations->observe('alpha', $this->decision('1', self::NEXT_HEAD, HeadAdmission::Green));
        $this->clock->modify('+5 minutes');
        $this->observations->observe('alpha', $this->decision('1', self::NEXT_HEAD, HeadAdmission::Green));

        self::assertSame('2026-11-02 10:30:00.000000', $this->greenSince('1'));
        self::assertSame([], new StoredGreenHeads($this->entities)->since($this->clock->now()->modify('-20 minutes')));
    }

    public function testAListingOfTheSameHeadKeepsItsGreenMoment(): void
    {
        $this->seen('1', self::HEAD);
        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));

        new SeenListings($this->entities, new LockFactory(new InMemoryStore()))->record('alpha', [$this->open('1', self::HEAD)], null);

        self::assertSame('2026-11-02 10:00:00.000000', $this->greenSince('1'));
    }

    public function testTheHeadsGreenForTheWholeWaitAreListedWithTheirLiveRound(): void
    {
        $this->seen('1', self::HEAD);
        $this->seen('2', self::HEAD);
        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));
        $this->observations->observe('alpha', $this->decision('2', self::HEAD, HeadAdmission::Green));
        $this->entities->persist(new StartedRound('alpha', $this->open('1', self::HEAD), '11111111-1111-4111-8111-111111111111'));
        $this->entities->flush();

        $heads = new StoredGreenHeads($this->entities)->since($this->clock->now());

        self::assertSame(['1', '2'], array_map(static fn (GreenHead $head): string => $head->change, $heads));
        self::assertSame(['11111111-1111-4111-8111-111111111111', null], array_map(static fn (GreenHead $head): ?string => $head->roundId, $heads));
    }

    public function testAHeadGreenOneSecondAfterTheMomentIsNotListed(): void
    {
        $this->seen('1', self::HEAD);
        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));

        $heads = new StoredGreenHeads($this->entities)->since($this->clock->now()->modify('-1 second'));

        self::assertSame([], $heads);
    }

    public function testAStaleRoundIsNotTheRoundOfTheHead(): void
    {
        $this->seen('1', self::HEAD);
        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));
        $this->entities->persist(new StartedRound('alpha', $this->open('1', self::HEAD), '11111111-1111-4111-8111-111111111111'));
        $this->entities->flush();
        $this->entities->getConnection()->executeStatement('UPDATE watcher_started_round SET stale = true');

        $heads = new StoredGreenHeads($this->entities)->since($this->clock->now());

        self::assertNull($heads[0]->roundId);
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $this->entities = $entities;
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock = new MockClock('2026-11-02T10:00:00+00:00');
        $this->observations = new HeadCiObservations($entities, $this->clock);
    }

    // Written as the release before writes it, because a rollback swaps the image and keeps the database, and that watcher replaces a head without knowing the green columns.
    private function greenHeadReplacedByTheReleaseBefore(): void
    {
        $this->seen('1', self::HEAD);
        $this->observations->observe('alpha', $this->decision('1', self::HEAD, HeadAdmission::Green));
        $this->clock->modify('+30 minutes');
        $this->entities->getConnection()->executeStatement('UPDATE watcher_seen_change SET head = ?, updated_at = ?, queued_head = NULL', [self::NEXT_HEAD, HeadCiObservations::textOf($this->clock->now())]);
        $this->entities->clear();
    }

    private function seen(string $change, string $head): void
    {
        $this->entities->persist(new SeenChange('alpha', $change, $this->open($change, $head)));
        $this->entities->flush();
    }

    private function open(string $change, string $head): OpenChange
    {
        return new OpenChange(new ChangeId($change), new CommitId($head), new DateTimeImmutable('2026-11-02T09:00:00+00:00'));
    }

    private function decision(string $change, string $head, HeadAdmission $admission): HeadDecision
    {
        return new HeadDecision($this->open($change, $head), $admission);
    }

    private function greenSince(string $change): ?string
    {
        /** @var string|false $moment */
        $moment = $this->entities->getConnection()->fetchOne('SELECT green_since FROM watcher_seen_change WHERE project = ? AND change_ref = ?', ['alpha', $change]);

        return false === $moment ? null : $moment;
    }
}
