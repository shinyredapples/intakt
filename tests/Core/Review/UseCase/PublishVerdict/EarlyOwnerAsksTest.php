<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\ApprovalFloor;
use Intakt\Core\Git\Contract\FloorDecision;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\DecisionReadings;
use Intakt\Core\Review\UseCase\PublishVerdict\EarlyOwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskNotRecorded;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskText;
use Intakt\Core\Review\UseCase\PublishVerdict\ShownDecision;
use Intakt\Core\Review\UseCase\PublishVerdict\UnreadHeads;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Domain\DecisionAnswers;
use Intakt\Core\Watcher\Domain\DecisionLines;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// The passes that go wrong half-way, because each one must neither repeat its reads nor lose the owner's answer.
#[CoversClass(EarlyOwnerAsks::class)]
#[CoversClass(DecisionReadings::class)]
#[CoversClass(ShownDecision::class)]
#[CoversClass(UnreadHeads::class)]
#[CoversClass(WatchedHeads::class)]
#[CoversClass(DecisionLines::class)]
#[CoversClass(DecisionAnswers::class)]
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

    private ShownLandingBoard $landing;

    private ChangePublications $publications;

    private ArrayAdapter $unread;

    private MockClock $clock;

    public function testQuestionsTheForgeRefusesAreAskedLaterFromTheOneReadingOfTheHead(): void
    {
        $this->refusedPassesAt(self::HEAD_A, self::HEAD_A, self::HEAD_A);
        $refused = [$this->world->contentReads, $this->linesOf(LedgerEventKind::OwnerDecisionsShown), $this->linesOf(LedgerEventKind::OwnerAsked)];

        $this->passAt(self::HEAD_A);
        $this->passAt(self::HEAD_A);

        self::assertSame([1, 1, 0], $refused);
        self::assertSame([1, 1, 2], [$this->world->contentReads, $this->linesOf(LedgerEventKind::OwnerDecisionsShown), $this->linesOf(LedgerEventKind::OwnerAsked)]);
        [$first, , , $again, $dependency] = $this->world->texts;
        self::assertSame($first, $again);
        self::assertStringContainsString('- <code>bin/check</code>', $again);
        self::assertStringContainsString('- <code>acme/tool</code>: is not from a trusted vendor', $dependency);
    }

    // Because the type and the key are the pull request's own words, and the owner would approve a shortened reason unseen.
    #[TestWith(['has the package type "a: b", which is not allowed', 'has the package type &#34;a: b&#34;, which is not allowed'])]
    #[TestWith(['has the key "a: <!--", which the policy does not judge', 'has the key &#34;a: &#60;&#33;--&#34;, which the policy does not judge'])]
    public function testAReasonThatHoldsAColonIsShownWholeAndEscaped(string $reason, string $shown): void
    {
        $this->world->reason = $reason;

        $this->passAt(self::HEAD_A);

        self::assertStringEndsWith('- <code>acme/tool</code>: '.$shown, $this->world->texts[1]);
    }

    // Because no ledger line is ever removed, and the forge would refuse a question that spells the credential.
    public function testACredentialInANameOrAReasonReachesNeitherTheLedgerNorTheQuestions(): void
    {
        $token = 'ghp_'.str_repeat('a1B2c3', 6);
        [$this->world->path, $this->world->subject, $this->world->reason] = ['bin/'.$token, 'acme/'.$token, 'has the type "'.$token.'"'];

        $this->passAt(self::HEAD_A);

        $lines = array_map(static fn (RecordedEvent $line): string => $line->event->payload, iterator_to_array($this->ledger->readOfKinds(LedgerEventKind::OwnerDecisionsShown, LedgerEventKind::OwnerAsked), false));
        $texts = array_map(html_entity_decode(...), $this->world->texts);
        self::assertCount(3, $lines);
        self::assertStringNotContainsString($token, implode("\n", [...$lines, ...$texts]));
        self::assertStringContainsString('<code>bin/[redacted]</code>', $texts[0]);
        self::assertStringContainsString('<code>acme/[redacted]</code>: has the type "[redacted]"', $texts[1]);
    }

    /**
     * @return iterable<string, array{string, bool, list<list<bool>>}>
     */
    public static function namesAndTheirMarks(): iterable
    {
        $token = 'bin/ghp_'.str_repeat('a1B2c3', 6);

        yield 'a name with a credential' => [$token, false, [[true, false]]];
        yield 'a name that is not UTF-8' => ["bin/\xff", false, [[true, false]]];
        yield 'an ordinary name' => ['bin/check', false, [[false, false]]];
        // Twice, because a dependency bot's head is recorded again from the line that no longer spells the name.
        yield 'a name with a credential on the head of a dependency bot' => [$token, true, [[true, false], [true, false]]];
    }

    /**
     * @param list<list<bool>> $marked
     */
    #[DataProvider('namesAndTheirMarks')]
    public function testTheReadingMarksADecisionWhoseNamesTheLedgerDoesNotSpellAsGitDoes(string $path, bool $byDependencyBot, array $marked): void
    {
        [$this->world->path, $this->world->byDependencyBot] = [$path, $byDependencyBot];

        $this->passAt(self::HEAD_A);

        $readings = array_map(static fn (RecordedEvent $line): array => array_map(static fn (PayloadFields $decision): bool => $decision->has('hidden'), PayloadFields::of($line)->each('decisions')), iterator_to_array($this->ledger->readOfKinds(LedgerEventKind::OwnerDecisionsShown), false));
        self::assertSame($marked, $readings);
    }

    // Asked again from the ledger, because only the line of the first pass still tells the two names apart.
    public function testTwoFloorPathsThatRedactAlikeEachKeepTheirOwnFloorsInTheQuestion(): void
    {
        [$first, $second] = ['ghp_'.str_repeat('a1B2c3', 6), 'ghp_'.str_repeat('d4E5f6', 6)];
        $this->world->floor = new FloorDecision('floors', [new FloorHit('keys/'.$first, [ApprovalFloor::ApprovalSystem]), new FloorHit('keys/'.$second, [ApprovalFloor::ApprovalSystem, ApprovalFloor::Permissions])]);
        $this->refusedPassesAt(self::HEAD_A);

        $this->passAt(self::HEAD_A);

        self::assertSame([1, $this->world->texts[0]], [$this->world->contentReads, $this->world->texts[1]]);
        self::assertStringEndsWith("Floor paths:\n- approval system floor: <code>keys/&#91;redacted&#93;</code>\n- approval system floor and secrets and permissions floor: <code>keys/&#91;redacted&#93;</code>", $this->world->texts[1]);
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
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::HEAD_A);
        $this->passAt(self::HEAD_A);

        $this->passAt(self::HEAD_B);

        self::assertSame([self::HEAD_A, self::HEAD_A], array_values(array_map(static fn (CommitId $head): string => $head->hash, $this->world->posted)));
        self::assertSame(ProtectedAskState::Approved, $this->stateAt(self::HEAD_B));
    }

    public function testAnApprovalGivenBeforeAnyQuestionCoversThatHeadAlone(): void
    {
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::HEAD_A);
        $this->passAt(self::HEAD_A);

        $this->passAt(self::HEAD_B);

        self::assertSame(ProtectedAskState::Open, $this->stateAt(self::HEAD_B));
    }

    // The branch is back on a head first read before the question when the owner sends it back, because that head is not among those whose approval carries.
    #[TestWith(['11:00', ProtectedAskState::Open], 'after the approval')]
    #[TestWith(['09:00', ProtectedAskState::Approved], 'before the approval')]
    public function testASendBackOfAHeadReadBeforeTheQuestionCountsOverAnOlderApproval(string $sentBackAt, ProtectedAskState $state): void
    {
        $this->refusedPassesAt(self::HEAD_A);
        $this->passAt(self::HEAD_B);
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::HEAD_B);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD_A, $sentBackAt);

        $this->passAt(self::HEAD_C);

        self::assertSame($state, $this->stateAt(self::HEAD_C));
    }

    // Must stop it, because nobody knows whether the head the branch left unread kept the decision.
    public function testASendBackOfAHeadThatWasNeverReadStopsAnOlderApproval(): void
    {
        $this->passAt(self::HEAD_A);
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::HEAD_A);
        $this->world->isReadable = false;
        $this->passAt(self::HEAD_B);
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD_B, '11:00');
        $this->world->isReadable = true;

        $this->passAt(self::HEAD_C);

        self::assertSame([ProtectedAskState::Open, true], [$this->stateAt(self::HEAD_C), $this->isSentBackAt(self::HEAD_C)]);
    }

    public function testAnApprovalBetweenAFailedPostAndTheQuestionCoversThatHeadAlone(): void
    {
        $this->refusedPassesAt(self::HEAD_A, self::HEAD_B);
        $this->decided(LedgerEventKind::OwnerApprovedHead, self::HEAD_B);
        // On the first head again, because its question is posted only now.
        $this->passAt(self::HEAD_A);

        $this->passAt(self::HEAD_C);

        self::assertSame(ProtectedAskState::Open, $this->stateAt(self::HEAD_C));
    }

    #[TestWith([LedgerEventKind::OwnerSentBackHead, true], 'the questioned head sent back')]
    #[TestWith([LedgerEventKind::OwnerApprovedHead, false], 'the questioned head approved')]
    public function testOnlyASendBackAfterTheQuestionOpensItAgain(LedgerEventKind $answer, bool $isSentBack): void
    {
        $this->passAt(self::HEAD_A);
        $unanswered = $this->isSentBackAt(self::HEAD_A);
        $this->decided($answer, self::HEAD_A);

        $this->passAt(self::HEAD_B);

        self::assertSame([false, $isSentBack], [$unanswered, $this->isSentBackAt(self::HEAD_B)]);
    }

    public function testASendBackBeforeTheQuestionLeavesTheQuestionOpen(): void
    {
        $this->decided(LedgerEventKind::OwnerSentBackHead, self::HEAD_A);
        $this->passAt(self::HEAD_A);

        $this->passAt(self::HEAD_B);

        self::assertFalse($this->isSentBackAt(self::HEAD_B));
    }

    // Read once the turn ended without landing it, because it is then a head like any other.
    public function testLandingsOwnMergeOfMainIsNeitherReadNorAskedAboutDuringItsTurn(): void
    {
        $this->landing->board = new LandingBoard(new LandingHead(new ChangeId(self::PULL), new CommitId(self::HEAD_A), new DateTimeImmutable('2026-12-20T10:00:00+00:00'), merge: new CommitId(self::HEAD_B)), []);
        $this->passAt(self::HEAD_B);
        $during = [$this->world->contentReads, $this->linesOf(LedgerEventKind::OwnerDecisionsShown), $this->world->posted];
        $this->landing->board = null;

        $this->passAt(self::HEAD_B);

        self::assertSame([[0, 0, []], 1, 2], [$during, $this->world->contentReads, count($this->world->posted)]);
    }

    public function testAHeadAskedAboutAtTheEndWhileItWasUnreadableGetsNoQuestionOnceItIsReadable(): void
    {
        $this->world->isReadable = false;
        $this->passAt(self::HEAD_A);
        $this->append(LedgerEventKind::OwnerAsked, self::HEAD_A, ['round' => 'round-1']);
        $this->world->isReadable = true;
        $this->clock->sleep(UnreadHeads::SECONDS);

        $this->passAt(self::HEAD_A);
        $this->passAt(self::HEAD_A);

        self::assertSame([[], 1, 2], [$this->world->posted, $this->linesOf(LedgerEventKind::OwnerAsked), $this->world->contentReads]);
    }

    // Because one reading can take 30 seconds of tag lookups while every other pull request waits, and an update too large for them never gets further.
    public function testAHeadThatStaysUnreadIsNotReadAgainOnTheNextPass(): void
    {
        $this->world->isReadable = false;
        $reads = [];
        foreach ([0, 60, UnreadHeads::SECONDS - 61, 1] as $seconds) {
            $this->clock->sleep($seconds);
            $this->passAt(self::HEAD_A);
            $reads[] = $this->world->contentReads;
        }
        $this->passAt(self::HEAD_B);

        self::assertSame([[1, 1, 1, 2], 3, []], [$reads, $this->world->contentReads, $this->world->posted]);
    }

    public function testTheWaitOfAnUnreadHeadDoesNotHoldThePublicationOfItsReview(): void
    {
        $this->world->isReadable = false;
        $this->passAt(self::HEAD_A);
        $this->world->isReadable = true;

        $this->asks()->askAbout(new ListedHead('alpha', self::PULL, self::HEAD_A));

        self::assertSame([2, 2], [$this->world->contentReads, count($this->world->posted)]);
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
        $this->landing = new ShownLandingBoard();
        $this->clock = new MockClock('2026-12-20T10:00:00+00:00');
        $this->unread = new ArrayAdapter(clock: $this->clock);
        $this->append(LedgerEventKind::ChangeHandedToIntakt, self::HEAD_A);
    }

    private function refusedPassesAt(string ...$heads): void
    {
        $this->world->takesPosts = false;
        foreach ($heads as $head) {
            try {
                $this->passAt($head);
                self::fail('A refused question must fail the pass.');
            } catch (ForgeWriteFailed) {
            }
        }
        $this->world->takesPosts = true;
    }

    private function linesOf(LedgerEventKind $kind): int
    {
        return count(iterator_to_array($this->ledger->readOfKinds($kind), false));
    }

    private function decided(LedgerEventKind $kind, string $head, string $at = '10:00'): void
    {
        $this->append($kind, $head, ['decided_at' => '2026-12-20T'.$at.':00+00:00']);
    }

    private function stateAt(string $head): ?ProtectedAskState
    {
        return $this->heads()->protectedAskStateAt('alpha', self::PULL, $head);
    }

    private function isSentBackAt(string $head): bool
    {
        return $this->heads()->isSentBackSinceTheQuestion(new ListedHead('alpha', self::PULL, $head));
    }

    private function passAt(string $head): void
    {
        $this->asks()->recoverFor('alpha', new OpenChange(new ChangeId(self::PULL), new CommitId($head), new DateTimeImmutable('2026-12-20T10:00:00+00:00')));
    }

    private function asks(): EarlyOwnerAsks
    {
        return new EarlyOwnerAsks(new HandedOverChanges($this->ledger), $this->heads(), new DecisionReadings($this->heads(), $this->world, $this->world, $this->landing, $this->ledger, new UnreadHeads($this->unread, $this->clock)), $this->world, $this->publications, new OwnerAskText(new HeldCredentialRedactor(new Redaction(), new HeldCredentials([]))), $this->world, $this->world);
    }

    private function heads(): WatchedHeads
    {
        return new WatchedHeads($this->ledger);
    }

    /**
     * @param array<string, string> $fields
     */
    private function append(LedgerEventKind $kind, string $head, array $fields = []): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode(['project' => 'alpha', 'change' => self::PULL, 'head' => $head, ...$fields], JSON_THROW_ON_ERROR)))->succeeded());
    }
}
