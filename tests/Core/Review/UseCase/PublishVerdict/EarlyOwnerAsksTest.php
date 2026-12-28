<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\EarlyOwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskNotRecorded;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskText;
use Intakt\Core\Review\UseCase\PublishVerdict\ShownDecision;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\DecisionLines;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// The passes that go wrong half-way, because each one must neither repeat its reads nor lose the owner's answer.
#[CoversClass(EarlyOwnerAsks::class)]
#[CoversClass(ShownDecision::class)]
#[CoversClass(WatchedHeads::class)]
#[CoversClass(DecisionLines::class)]
#[UsesClass(OwnerAskText::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ListedHead::class)]
final class EarlyOwnerAsksTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/4';
    private const string HEAD_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string HEAD_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string HEAD_C = 'cccccccccccccccccccccccccccccccccccccccc';

    private DashboardLedger $ledger;

    private QuestionWorld $world;

    private ChangePublications $publications;

    public function testQuestionsTheForgeRefusesAreAskedLaterFromTheOneReadingOfTheHead(): void
    {
        $this->world->takesPosts = false;
        foreach ([1, 2, 3] as $ignored) {
            try {
                $this->passAt(self::HEAD_A);
                self::fail('A refused question must fail the pass.');
            } catch (ForgeWriteFailed) {
            }
        }
        $refused = [$this->world->contentReads, $this->linesOf(LedgerEventKind::OwnerDecisionsShown), $this->linesOf(LedgerEventKind::OwnerAsked)];

        $this->world->takesPosts = true;
        $this->passAt(self::HEAD_A);
        $this->passAt(self::HEAD_A);

        self::assertSame([1, 1, 0], $refused);
        self::assertSame([1, 1, 2], [$this->world->contentReads, $this->linesOf(LedgerEventKind::OwnerDecisionsShown), $this->linesOf(LedgerEventKind::OwnerAsked)]);
        [$first, , , $again, $dependency] = $this->world->texts;
        self::assertSame($first, $again);
        self::assertStringContainsString('- <code>bin/check</code>', $again);
        self::assertStringContainsString('- <code>acme/tool</code>: is not from a trusted vendor', $dependency);
    }

    public function testAnAuthorTheForgeDoesNotNameRepeatsNoReadingOfTheHead(): void
    {
        $this->world->namesTheAuthor = false;
        foreach ([1, 2] as $ignored) {
            try {
                $this->passAt(self::HEAD_A);
                self::fail('An unread author must fail the pass.');
            } catch (ForgeReadFailed) {
            }
        }

        self::assertSame([1, 2, 1, []], [$this->world->contentReads, $this->world->authorReads, $this->linesOf(LedgerEventKind::OwnerDecisionsShown), $this->world->posted]);
    }

    public function testADependencyBotsHeadIsReadOnceAndKeepsItsRequestAtTheEnd(): void
    {
        $this->world->byDependencyBot = true;

        foreach ([1, 2, 3] as $ignored) {
            $this->passAt(self::HEAD_A);
        }

        self::assertSame([1, 1, []], [$this->world->contentReads, $this->world->authorReads, $this->world->posted]);
        self::assertNull($this->heads()->protectedAskAt('alpha', self::PULL, self::HEAD_A));
    }

    public function testAnApprovalOfAQuestionWhoseRecordFailedCarriesToTheReworkThatKeepsTheDecision(): void
    {
        $this->world->afterThePost = $this->ledger->failNextAppend(...);
        try {
            $this->passAt(self::HEAD_A);
            self::fail('A refused ledger line must fail the pass.');
        } catch (OwnerAskNotRecorded) {
        }
        $this->world->afterThePost = null;
        // As if the second question's record had failed the same way, so the approval answers both.
        $this->world->posted['dependency_change:change'] = new CommitId(self::HEAD_A);
        $this->append(LedgerEventKind::OwnerApprovedHead, self::HEAD_A, ['decided_at' => '2026-12-20T10:00:00+00:00']);
        $this->passAt(self::HEAD_A);

        $this->passAt(self::HEAD_B);

        self::assertSame([self::HEAD_A, self::HEAD_A], array_values(array_map(static fn (CommitId $head): string => $head->hash, $this->world->posted)));
        self::assertSame(ProtectedAskState::Approved, $this->heads()->protectedAskStateAt('alpha', self::PULL, self::HEAD_B));
    }

    public function testAnApprovalGivenBeforeAnyQuestionCoversThatHeadAlone(): void
    {
        $this->append(LedgerEventKind::OwnerApprovedHead, self::HEAD_A, ['decided_at' => '2026-12-20T10:00:00+00:00']);
        $this->passAt(self::HEAD_A);

        $this->passAt(self::HEAD_B);

        self::assertSame(ProtectedAskState::Open, $this->heads()->protectedAskStateAt('alpha', self::PULL, self::HEAD_B));
    }

    // The branch is back on a head first read before the question when the owner sends it back, because that head is not among those whose approval carries.
    #[TestWith(['2026-12-20T11:00:00+00:00', ProtectedAskState::Open], 'after the approval')]
    #[TestWith(['2026-12-20T09:00:00+00:00', ProtectedAskState::Approved], 'before the approval')]
    public function testASendBackOfAHeadReadBeforeTheQuestionCountsOverAnOlderApproval(string $sentBackAt, ProtectedAskState $state): void
    {
        $this->world->takesPosts = false;
        try {
            $this->passAt(self::HEAD_A);
            self::fail('A refused question must fail the pass.');
        } catch (ForgeWriteFailed) {
        }
        $this->world->takesPosts = true;
        $this->passAt(self::HEAD_B);
        $this->append(LedgerEventKind::OwnerApprovedHead, self::HEAD_B, ['decided_at' => '2026-12-20T10:00:00+00:00']);
        $this->append(LedgerEventKind::OwnerSentBackHead, self::HEAD_A, ['decided_at' => $sentBackAt]);

        $this->passAt(self::HEAD_C);

        self::assertSame($state, $this->heads()->protectedAskStateAt('alpha', self::PULL, self::HEAD_C));
    }

    public function testAHeadAskedAboutAtTheEndWhileItWasUnreadableGetsNoQuestionOnceItIsReadable(): void
    {
        $this->world->isReadable = false;
        $this->passAt(self::HEAD_A);
        $this->append(LedgerEventKind::OwnerAsked, self::HEAD_A, ['round' => 'round-1']);
        $this->world->isReadable = true;

        $this->passAt(self::HEAD_A);
        $this->passAt(self::HEAD_A);

        self::assertSame([[], 1, 2], [$this->world->posted, $this->linesOf(LedgerEventKind::OwnerAsked), $this->world->contentReads]);
    }

    public function testAPassThatFindsTheChangesPublicationRunningLeavesTheHeadToTheNextOne(): void
    {
        $publication = $this->publications->tryToHold('alpha', self::PULL);
        $this->passAt(self::HEAD_A);
        $whileHeld = $this->world->contentReads;
        $publication?->release();

        $this->passAt(self::HEAD_A);

        self::assertSame([0, 1, 2], [$whileHeld, $this->world->contentReads, count($this->world->posted)]);
    }

    protected function setUp(): void
    {
        $this->publications = new ChangePublications(new LockFactory(new InMemoryStore()));
        $this->ledger = new DashboardLedger();
        $this->world = new QuestionWorld();
        $this->append(LedgerEventKind::ChangeHandedToIntakt, self::HEAD_A);
    }

    private function passAt(string $head): void
    {
        $asks = new EarlyOwnerAsks(new HandedOverChanges($this->ledger), $this->heads(), $this->world, $this->world, $this->publications, new OwnerAskText(), $this->world, $this->world, $this->ledger);
        $asks->recoverFor('alpha', new OpenChange(new ChangeId(self::PULL), new CommitId($head), new DateTimeImmutable('2026-12-20T10:00:00+00:00')));
    }

    private function heads(): WatchedHeads
    {
        return new WatchedHeads($this->ledger);
    }

    private function linesOf(LedgerEventKind $kind): int
    {
        return count(iterator_to_array($this->ledger->readOfKinds($kind), false));
    }

    /**
     * @param array<string, string> $fields
     */
    private function append(LedgerEventKind $kind, string $head, array $fields = []): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => $head, ...$fields], JSON_THROW_ON_ERROR)))->succeeded());
    }
}
