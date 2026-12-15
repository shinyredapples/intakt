<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\RunReviewRound\OwnerFindingsPublished;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Core\Watcher\Contract\ProtectedAsk;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerApprovedHeads;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\WatcherLedger;
use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Uid\Uuid;

// On SQLite through the stored rounds and the Doctrine ledger, because the order that decides is the ledger's append order between a round's publication and an approval.
#[CoversClass(OwnerApprovedHeads::class)]
#[CoversClass(WatchedHeads::class)]
#[CoversClass(ProtectedAsk::class)]
#[UsesClass(ProtectedAskState::class)]
#[CoversClass(RoundLedger::class)]
#[CoversClass(ReviewRounds::class)]
#[UsesClass(WatcherLedger::class)]
#[UsesClass(OwnerFindingsPublished::class)]
#[UsesClass(ChangePublications::class)]
final class OwnerApprovedHeadsOnSqliteTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private RoundFixture $fixture;

    private LockFactory $locks;

    /** @var Closure(AwaitedOwnerApproval): bool */
    private Closure $forge;

    /** @var list<string> */
    private array $roundsAsked = [];

    public function testAnApprovalAfterThePublicationSettlesTheRoundOnce(): void
    {
        $round = $this->publishedWithOpenOwnerFindings();
        $this->forge = static fn (): bool => true;

        $this->pass();
        $this->pass();

        self::assertNull($this->awaitedRound());
        self::assertSame([$round], $this->approvedRounds());
        self::assertSame([$round], $this->roundsAsked);
    }

    public function testAnApprovalOfAnEarlierPublicationLeavesANewRoundOnTheSameHeadOpen(): void
    {
        $first = $this->publishedWithOpenOwnerFindings();
        // Only for the first round, because the owner's comment follows that round's verdict comment and not the second's, as GitHubOwnerApprovals reads them.
        $this->forge = static fn (AwaitedOwnerApproval $awaited): bool => $first === $awaited->round->value;
        $this->pass();

        $second = $this->publishedWithOpenOwnerFindings();
        $this->pass();

        self::assertSame($second, $this->awaitedRound());
        self::assertSame([$first], $this->approvedRounds());
    }

    public function testAnApprovalReadBeforeANewPublicationOfTheSameHeadIsNotRecordedAfterIt(): void
    {
        $first = $this->publishedWithOpenOwnerFindings();
        $second = null;
        // Published inside the forge read, because that forces the order in which the first round's approval is read before the new round's publication and recorded after it.
        $this->forge = function () use (&$second): bool {
            $second = $this->publishedWithOpenOwnerFindings();

            return true;
        };

        $this->pass();

        self::assertNotSame($first, $second);
        self::assertSame($second, $this->awaitedRound());
        self::assertSame([], $this->approvedRounds());
    }

    public function testTwoOverlappingPassesRecordOneApproval(): void
    {
        $round = $this->publishedWithOpenOwnerFindings();
        $overlapped = false;
        // The second pass inside the first one's forge read, because that forces the overlap in which the second records before the first takes the lock.
        $this->forge = function () use (&$overlapped): bool {
            if (!$overlapped) {
                $overlapped = true;
                $this->pass();
            }

            return true;
        };

        $this->pass();

        self::assertSame([$round], $this->approvedRounds());
        self::assertSame([$round, $round], $this->roundsAsked);
    }

    public function testAnApprovalOfAProtectedAskIsRecordedOnceAndSettlesIt(): void
    {
        $round = $this->askedForProtectedHead();
        $this->forge = static fn (): bool => true;

        $this->pass();
        $this->pass();

        self::assertSame([ProtectedAskState::Approved], [$this->protectedAsk()?->state]);
        self::assertSame([$round], $this->approvedRounds());
        self::assertSame([$round], $this->roundsAsked);
    }

    public function testAProtectedAskTheOwnerHasNotApprovedStaysOpen(): void
    {
        $this->askedForProtectedHead();

        $this->pass();

        self::assertSame([ProtectedAskState::Open, []], [$this->protectedAsk()?->state, $this->approvedRounds()]);
    }

    public function testTwoOverlappingPassesRecordOneApprovalOfAProtectedAsk(): void
    {
        $round = $this->askedForProtectedHead();
        $overlapped = false;
        // The second pass inside the first one's forge read, because that forces the overlap in which the second records before the first takes the lock.
        $this->forge = function () use (&$overlapped): bool {
            if (!$overlapped) {
                $overlapped = true;
                $this->pass();
            }

            return true;
        };

        $this->pass();

        self::assertSame([$round], $this->approvedRounds());
    }

    public function testAnOpenOwnerFindingAndAProtectedAskOfTwoRoundsAreEachApprovedByTheirOwnRound(): void
    {
        $asked = $this->askedForProtectedHead();
        $found = $this->publishedWithOpenOwnerFindings();
        $this->forge = static fn (AwaitedOwnerApproval $awaited): bool => $found === $awaited->round->value;

        $this->pass();

        self::assertSame([$found], $this->approvedRounds());
        self::assertSame([ProtectedAskState::Open, null], [$this->protectedAsk()?->state, $this->awaitedRound()]);
        self::assertContains($asked, $this->roundsAsked);
    }

    public function testAFailedReadOfTheOwnerFindingsApprovalStillRecordsTheApprovalOfAProtectedAskOfAnotherRound(): void
    {
        $asked = $this->askedForProtectedHead();
        $this->publishedWithOpenOwnerFindings();
        $this->forge = static fn (AwaitedOwnerApproval $awaited): bool => $asked === $awaited->round->value ? true : throw new ForgeReadFailed('the forge did not answer');

        try {
            $this->pass();
            self::fail('The failed read was not reported.');
        } catch (ForgeReadFailed) {
        }

        self::assertSame([ProtectedAskState::Approved, [$asked]], [$this->protectedAsk()?->state, $this->approvedRounds()]);
    }

    public function testAPassThatFindsThePublicationLockHeldLeavesTheApprovalToTheNextPass(): void
    {
        $round = $this->publishedWithOpenOwnerFindings();
        $this->forge = static fn (): bool => true;
        $held = new ChangePublications($this->locks)->tryToHold('alpha', self::PULL);
        self::assertNotNull($held);

        $this->pass();
        self::assertSame([], $this->approvedRounds());

        $held->release();
        $this->pass();
        self::assertSame([$round], $this->approvedRounds());
    }

    public function testTheSamePublicationTakenAgainKeepsItsApproval(): void
    {
        $round = $this->publishedWithOpenOwnerFindings();
        $this->forge = static fn (): bool => true;
        $this->pass();

        $this->publish($round, OwnerFindings::Open);

        self::assertNull($this->awaitedRound());
    }

    public function testAWithdrawnPublicationAsksTheForgeNothing(): void
    {
        $round = $this->publishedWithOpenOwnerFindings();
        $this->publish($round, OwnerFindings::None);
        $this->forge = static fn (): bool => true;

        $this->pass();

        self::assertNull($this->awaitedRound());
        self::assertSame([], $this->roundsAsked);
    }

    public function testAPublicationWithoutOpenOwnerFindingsAwaitsNoApproval(): void
    {
        $this->publish($this->fixture->startAtHead(self::PULL, $this->head()), OwnerFindings::None);

        self::assertNull($this->awaitedRound());
    }

    public function testADeclinedApprovalRecordsNothing(): void
    {
        $round = $this->publishedWithOpenOwnerFindings();
        $this->forge = static fn (): bool => false;

        $this->pass();

        self::assertSame($round, $this->awaitedRound());
        self::assertSame([], $this->approvedRounds());
    }

    public function testOpenOwnerFindingsOfAnotherHeadAwaitNothingAtThisHead(): void
    {
        $this->publishedWithOpenOwnerFindings();

        self::assertNull(new WatchedHeads($this->fixture->ledger())->ownerFindingsOpenAt('alpha', self::PULL, str_repeat('d', 40)));
        self::assertNull(new WatchedHeads($this->fixture->ledger())->ownerFindingsOpenAt('beta', self::PULL, $this->head()));
    }

    public function testRecoveredOpenOwnerFindingsAwaitTheOwnersApproval(): void
    {
        $round = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($round, OwnerFindings::None);
        // Emptied, because a round published before migration Version20261213100000 holds them so.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_owner_findings = NULL, published_owner_findings_at = NULL');

        self::assertTrue($this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($round), OwnerFindings::Open));

        self::assertSame($round, $this->awaitedRound());
    }

    public function testRecoveringAnOlderRoundWithoutOwnerFindingsLeavesANewerRoundOnTheSameHeadOpen(): void
    {
        $older = $this->publishedBeforeOwnerFindingsWereKept();
        $newer = $this->publishedWithOpenOwnerFindings();

        self::assertTrue($this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($older), OwnerFindings::None));

        self::assertSame($newer, $this->awaitedRound());
    }

    public function testRecoveringAnOlderOpenRoundLeavesTheApprovalOfANewerRoundOnTheSameHead(): void
    {
        $older = $this->publishedBeforeOwnerFindingsWereKept();
        $newer = $this->publishedWithOpenOwnerFindings();
        $this->forge = static fn (AwaitedOwnerApproval $awaited): bool => $newer === $awaited->round->value;
        $this->pass();

        self::assertTrue($this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($older), OwnerFindings::Open));

        self::assertNull($this->awaitedRound());
        self::assertSame([$newer], $this->approvedRounds());
    }

    // The older round left under another spelling, as migration Version20261122100000 left some, because its own sequence holds no later round and only the canonical one does.
    public function testRecoveringARoundUnderAnOldSpellingLeavesTheNoneACanonicalRoundOfItsHeadPublished(): void
    {
        $older = $this->publishedBeforeOwnerFindingsWereKept();
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET change_ref = ? WHERE id = ?', [self::PULL.'#old', Uuid::fromString($older)->toBinary()]);
        $newer = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($newer, OwnerFindings::None);

        self::assertTrue($this->fixture->transactions()->recoverOwnerFindings(Uuid::fromString($older), OwnerFindings::Open));

        self::assertNull($this->awaitedRound());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->locks = new LockFactory(new InMemoryStore());
        $this->forge = static fn (): bool => false;
    }

    private function publishedWithOpenOwnerFindings(): string
    {
        $round = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($round, OwnerFindings::Open);

        return $round;
    }

    // Emptied, because a round published before migration Version20261213100000 holds its owner findings so.
    private function publishedBeforeOwnerFindingsWereKept(): string
    {
        $round = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($round, OwnerFindings::None);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE review_round SET published_owner_findings = NULL, published_owner_findings_at = NULL WHERE id = ?', [Uuid::fromString($round)->toBinary()]);

        return $round;
    }

    private function publish(string $round, OwnerFindings $ownerFindings): void
    {
        $rounds = $this->fixture->transactions();
        $rounds->recordPublication($rounds->stored($round), HeadStatus::Success, $ownerFindings);
    }

    private function pass(): void
    {
        $this->approvedHeads()->recordFor('alpha', new OpenChange(new ChangeId(self::PULL), new CommitId($this->head()), new DateTimeImmutable('2026-10-30 12:00:00')));
    }

    private function approvedHeads(): OwnerApprovedHeads
    {
        $ledger = $this->fixture->ledger();
        $approvals = new readonly class($this->askForge(...)) implements OwnerApprovals {
            /** @param Closure(AwaitedOwnerApproval): bool $ask */
            public function __construct(private Closure $ask)
            {
            }

            public function approvesHead(string $project, ChangeId $change, AwaitedOwnerApproval $awaited): bool
            {
                return ($this->ask)($awaited);
            }
        };

        return new OwnerApprovedHeads(new WatchedHeads($ledger), $approvals, new ChangePublications($this->locks), new WatcherLedger($ledger));
    }

    private function askForge(AwaitedOwnerApproval $awaited): bool
    {
        $this->roundsAsked[] = $awaited->round->value;

        return ($this->forge)($awaited);
    }

    // As the publisher writes it, because the status of a protected head reads the line.
    private function askedForProtectedHead(): string
    {
        $round = $this->fixture->startAtHead(self::PULL, $this->head());
        $this->publish($round, OwnerFindings::None);
        $payload = ['project' => 'alpha', 'change' => self::PULL, 'head' => $this->head(), 'round' => $round, 'paths' => ['bin/check'], 'unreadable' => null, 'cause' => 'protected_paths'];
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent(LedgerEventKind::OwnerAsked, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)))->succeeded());

        return $round;
    }

    private function protectedAsk(): ?ProtectedAsk
    {
        return new WatchedHeads($this->fixture->ledger())->protectedAskAt('alpha', self::PULL, $this->head());
    }

    private function awaitedRound(): ?string
    {
        return new WatchedHeads($this->fixture->ledger())->ownerFindingsOpenAt('alpha', self::PULL, $this->head());
    }

    /**
     * @return list<?string>
     */
    private function approvedRounds(): array
    {
        return array_map(static fn (RecordedEvent $line): ?string => PayloadFields::of($line)->text('round'), iterator_to_array($this->fixture->ledger()->readOfKind(LedgerEventKind::OwnerApprovedHead), false));
    }

    private function head(): string
    {
        return str_repeat('a', 40);
    }
}
