<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Watcher\Contract\LastRead;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\UseCase\FindChangedPullRequests\SeenListings;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[Group('persistence')]
#[CoversClass(ListedHeads::class)]
#[CoversClass(LastRead::class)]
#[CoversClass(SeenListings::class)]
#[CoversClass(SeenChange::class)]
#[UsesClass(ListedHead::class)]
final class ListedHeadsTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/Acme/Widgets/pull/7';

    private EntityManagerInterface $entities;

    private SeenListings $seen;

    public function testTheLastReadNamesThePullRequestAsTheForgeListsItWhateverSpellingIsAsked(): void
    {
        $listed = $this->openAt('+250 milliseconds');
        $this->seen->record('alpha', [$listed], null);

        $read = $this->lastRead(strtolower(self::PULL));

        self::assertEquals([$listed, new ListedHead('alpha', self::PULL, $listed->head->hash)], [$read->change, $read->head()]);
        self::assertNull(new ListedHeads($this->entities)->lastReadOf('beta', self::PULL));
    }

    public function testAListedPullRequestNobodyReadTheCommentsOfDoesNotCoverTheOwnersDecision(): void
    {
        $this->seen->record('alpha', [$this->openAt('+0 seconds')], null);

        self::assertFalse($this->lastRead()->coversTheOwnersDecision());
    }

    public function testAReadCoversTheOwnersDecisionUntilAListingShowsALaterUpdate(): void
    {
        $this->seen->record('alpha', [$this->openAt('+0 seconds')], null);
        $this->seen->markOwnerRead('alpha', $this->openAt('+0 seconds'));
        $covered = [$this->lastRead()->coversTheOwnersDecision()];

        $this->seen->record('alpha', [$this->openAt('+1 second')], null);
        $covered[] = $this->lastRead()->coversTheOwnersDecision();

        self::assertSame([true, false], $covered);
    }

    // Forced, because a pass can end after another worker's newer listing, and then it read less than the row shows.
    public function testAReadOfAnOlderUpdateThatEndsAfterTheNextListingCoversNothing(): void
    {
        $this->seen->record('alpha', [$this->openAt('+1 second')], null);

        $this->seen->markOwnerRead('alpha', $this->openAt('+0 seconds'));

        self::assertFalse($this->lastRead()->coversTheOwnersDecision());
    }

    // Forced, because the older of two overlapping passes can end last, and its write must not undo what the newer one read.
    public function testAReadOfAnOlderUpdateThatEndsAfterTheNewerReadLeavesTheNewerReadStanding(): void
    {
        $this->seen->record('alpha', [$this->openAt('+0 seconds')], null);
        $this->seen->record('alpha', [$this->openAt('+1 second')], null);
        $this->seen->markOwnerRead('alpha', $this->openAt('+1 second'));

        $this->seen->markOwnerRead('alpha', $this->openAt('+0 seconds'));

        self::assertTrue($this->lastRead()->coversTheOwnersDecision());
    }

    // An update time holds whole seconds on GitHub, so a push can share it with a comment on the head before.
    public function testAReadOfOneHeadNeverCountsForAnotherHeadWithTheSameUpdateTime(): void
    {
        $this->seen->record('alpha', [$this->openAt('+0 seconds')], null);
        $this->seen->markOwnerRead('alpha', $this->openAt('+0 seconds'));

        $this->seen->record('alpha', [$this->openAt('+0 seconds', 'b')], null);
        $covered = [$this->lastRead()->coversTheOwnersDecision()];
        $this->seen->markOwnerRead('alpha', $this->openAt('+0 seconds'));
        $covered[] = $this->lastRead()->coversTheOwnersDecision();

        self::assertSame([false, false], $covered);
    }

    public function testAReadBeganAtOrAfterAMomentOnlyWhenItsListingDid(): void
    {
        $this->seen->record('alpha', [$this->openAt('+0 seconds')], null);
        $never = $this->lastRead();
        $this->seen->markListed('alpha', new DateTimeImmutable('2026-11-01T10:05:00+00:00'));

        $read = $this->lastRead();

        self::assertSame([false, true, false], [
            $never->beganAtOrAfter(new DateTimeImmutable('2026-11-01T10:00:00+00:00')),
            $read->beganAtOrAfter(new DateTimeImmutable('2026-11-01T10:05:00+00:00')),
            $read->beganAtOrAfter(new DateTimeImmutable('2026-11-01T10:05:01+00:00')),
        ]);
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->entities = self::getContainer()->get(EntityManagerInterface::class);
        $this->seen = new SeenListings($this->entities, new LockFactory(new InMemoryStore()));
    }

    private function openAt(string $later, string $head = 'a'): OpenChange
    {
        return new OpenChange(new ChangeId(self::PULL), new CommitId(str_repeat($head, 40)), new DateTimeImmutable('2026-11-01T10:00:00+00:00')->modify($later));
    }

    private function lastRead(string $change = self::PULL): LastRead
    {
        return new ListedHeads($this->entities)->lastReadOf('alpha', $change) ?? self::fail('The pull request is listed.');
    }
}
