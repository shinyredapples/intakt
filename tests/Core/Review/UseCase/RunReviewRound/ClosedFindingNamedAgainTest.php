<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\FindingLedger;
use Intakt\Core\Review\Domain\FindingStatus;
use Intakt\Core\Review\Domain\GoalpostRule;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\TrackedFinding;
use Intakt\Core\Review\Infrastructure\LiveProgress;
use Intakt\Core\Review\Infrastructure\OpenFindingIds;
use Intakt\Core\Review\Infrastructure\ReReviewMessages;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
use Intakt\Core\Review\Infrastructure\ReviewerRuns;
use Intakt\Core\Review\Infrastructure\ReviewerStopping;
use Intakt\Core\Review\Infrastructure\ReviewerToolboxFactory;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\Infrastructure\StreamingFallbacks;
use Intakt\Core\Review\UseCase\DecideRound\DecidedRounds;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ScopedReReviews;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\Test\MockPlatformFactory;

// Issue #6279: one reviewer missed the round in which the other one closed F1, so it is shown its own older verdict and names F1 again. The last round goes through the real reviewer agent, because the agent's id check is what refused the verdict.
#[Group('persistence')]
#[CoversClass(OpenFindingIds::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ScopedReReviews::class)]
#[CoversClass(DecidedRounds::class)]
#[CoversClass(RoundLedgerReading::class)]
#[CoversClass(StoredFindings::class)]
#[UsesClass(ReviewerAgent::class)]
#[UsesClass(ReReviewMessages::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ScopedReReview::class)]
#[UsesClass(FindingLedger::class)]
#[UsesClass(GoalpostRule::class)]
final class ClosedFindingNamedAgainTest extends KernelTestCase
{
    private const string MISSED_A_ROUND = 'Look at part 1.';

    private const string CLOSED_THE_FINDING = 'Look at part 2.';

    private const string APPROVE = '{"verdict":"approve","findings":[],"resolved":[],"follow_ups":[]}';

    private const string APPROVE_RESOLVING_F1 = '{"verdict":"approve","findings":[],"resolved":["F1"],"follow_ups":[]}';

    private TemporaryRepository $repository;

    private RoundFixture $fixture;

    private string $base;

    /** @var array<string, string> */
    private array $prompts = [];

    public function testAnApprovalThatResolvesAFindingAnotherReviewerClosedCompletesTheRoundWithBothVerdicts(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();

        $round = $this->reviewedAt($head, $this->answering(self::APPROVE_RESOLVING_F1, self::APPROVE));

        self::assertSame([self::MISSED_A_ROUND => null, self::CLOSED_THE_FINDING => null], $this->failuresOf($round));
        self::assertSame([Decision::Approve, Decision::Approve], array_column($this->verdictsOf($round), 'verdict'));
        self::assertSame(['F1' => FindingStatus::Resolved], $this->ledger());
    }

    public function testTheStoredVerdictDoesNotClaimTheFindingTheOtherReviewerClosed(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();

        $round = $this->reviewedAt($head, $this->answering(self::APPROVE_RESOLVING_F1, self::APPROVE));

        self::assertSame([], $this->verdictsOf($round)[self::MISSED_A_ROUND]->resolved);
        self::assertSame([], $this->fixture->findingStore()->resolvedIdsOf($round));
    }

    // VerdictPerRole hands back a verdict itself, so no reviewer agent checks its ids.
    public function testAVerdictAVendorAnswersItselfOnCodeDoesNotClaimTheClosedFinding(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();

        $round = $this->reviewedAt($head, new VerdictPerRole([self::MISSED_A_ROUND => new Verdict(Decision::Approve, [], [new ResolvedFinding('F1')], [])]));

        self::assertSame([], $this->verdictsOf($round)[self::MISSED_A_ROUND]->resolved);
    }

    public function testAVerdictAVendorAnswersItselfOnCodeMayNotNameAnIdNeverIssued(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();

        $round = $this->reviewedAt($head, new VerdictPerRole([self::MISSED_A_ROUND => new Verdict(Decision::Approve, [], [new ResolvedFinding('F9')], [])]));

        self::assertSame('the reviewer\'s answer could not be read as a verdict: the verdict names ids that were not open: F9.', $this->failuresOf($round)[self::MISSED_A_ROUND]);
    }

    public function testTheReviewerThatMissedTheRoundIsToldThatItsFindingIsClosedNow(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();

        $this->reviewedAt($head, $this->answering(self::APPROVE, self::APPROVE));

        self::assertStringContainsString('closed now: F1 [P1] src/Cart.php:2', $this->prompts[self::MISSED_A_ROUND]);
    }

    public function testARepeatOfAClosedFindingOpensItAgainAtItsSeverityAndTheRoundAsksForChanges(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();

        $round = $this->judged($this->reviewedAt($head, $this->answering($this->repeatingF1('The discount is still lost.'), self::APPROVE)));

        // The round first, because reading the ledger clears the entity manager that holds it.
        self::assertTrue($this->fixture->verdictsForTheLoop()->asksForChanges($round));
        self::assertSame(Severity::P1, $this->verdictsOf($round)[self::MISSED_A_ROUND]->findings[0]->severity);
        self::assertSame(['F1' => FindingStatus::Open], $this->ledger());
        self::assertSame(Severity::P1, $this->fixture->storedFindings(RoundFixture::CHANGE)[0]->latest->severity);
    }

    // The ledger keeps the words of only one of the two, so a vote matched by the words would leave the other one without a finding on the act list and count it as blocked.
    public function testEachReviewerThatRepeatsAClosedFindingInItsOwnWordsVotesForChanges(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();

        $round = $this->judged($this->reviewedAt($head, $this->answering($this->repeatingF1('The discount is still lost.'), $this->repeatingF1('It came back after all.'))));

        self::assertSame([Decision::Changes, Decision::Changes], array_values($this->reading()->votesOf($round->id()->toRfc4122())));
    }

    public function testAnIdNeverIssuedForTheChangeStillFailsTheReviewer(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();

        $round = $this->reviewedAt($head, $this->answering('{"verdict":"approve","findings":[],"resolved":["F1","F9"],"follow_ups":[]}', self::APPROVE));

        self::assertSame('the reviewer\'s answer could not be read as a verdict: the verdict names ids that were not open: F9.', $this->failuresOf($round)[self::MISSED_A_ROUND]);
    }

    // Both reviewers named their finding x1, so the reviewer's own id says nothing about which of the ledger's findings it is.
    public function testAnEarlierVerdictShowsItsFindingsUnderTheIdsOfTheLedger(): void
    {
        $this->reviewedAt($this->headWith('first'), new VerdictPerRole([
            self::MISSED_A_ROUND => $this->changes($this->finding('x1')),
            self::CLOSED_THE_FINDING => $this->changes($this->finding('x1')),
        ]));
        $vendor = new VerdictPerRole();

        $this->reviewedAt($this->headWith('first', 'second'), $vendor);

        self::assertSame([['F1'], ['F2']], [$this->shownIds($vendor->briefs[self::MISSED_A_ROUND]), $this->shownIds($vendor->briefs[self::CLOSED_THE_FINDING])]);
    }

    public function testAnEarlierVerdictTheLedgerDoesNotHoldYetGivesTheWholeDiffInstead(): void
    {
        $this->reviewedAt($this->headWith('first'), new VerdictPerRole([self::MISSED_A_ROUND => $this->changes($this->finding('x1'))]), 1);
        $head = $this->headWith('first', 'second');
        $vendor = new VerdictPerRole();

        $this->reviewedAt($head, $vendor);

        self::assertNull($vendor->briefs[self::MISSED_A_ROUND]->since);
        self::assertSame($this->repository->diff($this->base, $head), $vendor->briefs[self::MISSED_A_ROUND]->change->diff);
    }

    // The round before this one still runs when this one starts, and it opens F1 again between this one's two reviewers, so the ledger's state is no longer the one the round started with.
    #[DataProvider('answersThatNameF1')]
    public function testBothReviewersOfARoundMayNameAFindingAnOverlappingRoundOpensAgainBetweenThem(Verdict $answer): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();
        [$overlapping, $itsMessages] = $this->startedAt($head);
        [$round, $messages] = $this->startedAt($head);
        $vendor = new VerdictPerRole(otherwise: $answer);

        $this->fixture->deliver($messages[0], $vendor);
        $this->deliverAll($itsMessages, new VerdictPerRole([self::MISSED_A_ROUND => $this->changes($this->finding('F1', true)), self::CLOSED_THE_FINDING => $this->changes($this->finding('x1'))]));
        self::assertSame(['F1' => FindingStatus::Open, 'F2' => FindingStatus::Open], $this->ledger());
        $this->fixture->deliver($messages[1], $vendor);

        self::assertSame([null, null], array_values($this->failuresOf($this->fixture->round($overlapping))));
        self::assertSame([null, null], array_values($this->failuresOf($this->fixture->round($round))));
        // Without F2, because the overlapping round first recorded it after this round started.
        self::assertSame([['F1'], ['F1']], array_values(array_map(static fn (ReviewBrief $brief): array => array_column($brief->closed, 'id'), $vendor->briefs)));
        self::assertSame([[], []], array_values(array_map(static fn (ReviewBrief $brief): array => $brief->open, $vendor->briefs)));
        self::assertSame(['F1' => FindingStatus::Open, 'F2' => FindingStatus::Open], $this->ledger());
    }

    /**
     * @return iterable<string, array{Verdict}>
     */
    public static function answersThatNameF1(): iterable
    {
        yield 'repeated' => [new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, 'src/Cart.php', 2, null, 'The discount is still lost.', FixableBy::Developer, true, 'Storytelling', null)], [], [])];
        yield 'resolved' => [new Verdict(Decision::Approve, [], [new ResolvedFinding('F1')], [])];
    }

    // The ledger holds F1 closed at both moments, but on another file, so its state alone does not show that the finding is no longer the one the round started with.
    public function testBothReviewersOfARoundAreGivenAClosedFindingAsItWasWhenTheRoundStarted(): void
    {
        $head = $this->whereTheOtherReviewerClosedF1();
        [, $reopening] = $this->startedAt($head);
        [, $messages] = $this->startedAt($head);
        $vendor = new VerdictPerRole();
        $moved = new Finding('F1', Severity::P1, 'src/Shelf.php', 1, null, 'The discount is lost.', FixableBy::Developer, true, 'Storytelling', null);

        $this->fixture->deliver($messages[0], $vendor);
        $this->deliverAll($reopening, new VerdictPerRole([self::MISSED_A_ROUND => $this->changes($moved)]));
        $this->reviewedAt($head, new VerdictPerRole([self::CLOSED_THE_FINDING => new Verdict(Decision::Approve, [], [new ResolvedFinding('F1')], [])]));
        self::assertSame(['F1' => FindingStatus::Resolved], $this->ledger());
        self::assertSame('src/Shelf.php', $this->fixture->storedFindings(RoundFixture::CHANGE)[0]->latest->file);
        $this->fixture->deliver($messages[1], $vendor);

        self::assertSame([['src/Cart.php'], ['src/Cart.php']], array_values(array_map(static fn (ReviewBrief $brief): array => array_column($brief->closed, 'file'), $vendor->briefs)));
    }

    public function testARoundStoredBeforeItsClosedFindingsWereKeptGivesNone(): void
    {
        [, $messages] = $this->startedAt($this->whereTheOtherReviewerClosedF1());
        $this->fixture->entities->getConnection()->executeStatement('UPDATE review_round SET closed_findings = NULL');
        $vendor = new VerdictPerRole();

        $this->deliverAll($messages, $vendor);

        self::assertSame([[], []], array_values(array_map(static fn (ReviewBrief $brief): array => $brief->closed, $vendor->briefs)));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->base = $this->repository->commitFile('src/Cart.php', "cart\n");
        $this->repository->checkoutNewBranch('feature');
        $this->repository->commitFile('src/Shelf.php', "shelf\nwith a long first line that makes the whole diff longer than any delta\n");
        $this->fixture = new RoundFixture(self::getContainer(), checkoutRoot: $this->repository->path);
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
        parent::tearDown();
    }

    // Rounds 1 to 3 of the incident: both reviewers hold F1, then one fails in the round in which the other one closes it, so its last review still shows F1.
    private function whereTheOtherReviewerClosedF1(): string
    {
        $this->reviewedAt($this->headWith('first'), new VerdictPerRole([self::MISSED_A_ROUND => $this->changes($this->finding('x1'))]));
        $repeat = $this->changes($this->finding('F1', true));
        $this->reviewedAt($this->headWith('first', 'second'), new VerdictPerRole([self::MISSED_A_ROUND => $repeat, self::CLOSED_THE_FINDING => $repeat]));
        $head = $this->headWith('first', 'second', 'third');
        $this->reviewedAt($head, new VerdictPerRole(
            [self::CLOSED_THE_FINDING => new Verdict(Decision::Approve, [], [new ResolvedFinding('F1')], [])],
            failures: [self::MISSED_A_ROUND => new RuntimeException('The egress proxy was not ready.')],
        ));

        return $head;
    }

    private function headWith(string ...$lines): string
    {
        return $this->repository->commitFile('src/Cart.php', implode("\n", ['cart', ...$lines])."\n");
    }

    private function answering(string $missedARound, string $closedTheFinding): AgentVendor
    {
        $answers = [self::MISSED_A_ROUND => $missedARound, self::CLOSED_THE_FINDING => $closedTheFinding];
        $script = function (mixed $model, mixed $input) use ($answers): string {
            $prompt = stripslashes(json_encode($input, JSON_THROW_ON_ERROR));
            $role = array_find_key($answers, static fn (string $answer, string $role): bool => str_contains($prompt, $role));
            self::assertIsString($role);
            $this->prompts[$role] = $prompt;

            return $answers[$role];
        };
        $platform = MockPlatformFactory::createPlatform($script, eventDispatcher: ScriptedReviewer::in(self::getContainer())->dispatcher);
        $runs = new ReviewerRuns(new InMemoryMessageStore(), new StreamingFallbacks(new InMemoryLedger(), new NullLogger()), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests($this->fixture->ledger(), $this->fixture->ledgerPayloads())));

        return new AgentVendor(new ReviewerAgent(RemembersNothing::prompt(), new ReviewerToolboxFactory()->create(...), $runs), $platform);
    }

    private function reviewedAt(string $head, Vendor $vendor, ?int $reviewers = null): ReviewRound
    {
        [$round, $messages] = $this->startedAt($head);
        $this->deliverAll(array_slice($messages, 0, $reviewers), $vendor);

        return $this->fixture->round($round);
    }

    /**
     * @return array{string, list<ReviewWithReviewer>}
     */
    private function startedAt(string $head): array
    {
        $queued = count($this->fixture->bus->messages);
        $subject = new ReviewSubject('alpha', $this->repository->path, RoundFixture::TASK, $this->repository->diff($this->base, $head));
        $round = $this->fixture->startSubjectOnCommits($subject, new CommitRange(new CommitId($this->base), new CommitId($head)));

        return [$round, array_slice($this->fixture->bus->messages, $queued)];
    }

    /**
     * @param list<ReviewWithReviewer> $messages
     */
    private function deliverAll(array $messages, Vendor $vendor): void
    {
        foreach ($messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }
    }

    // A P3 without a requirement, because the ledger's severity must decide and not the one of the answer.
    private function repeatingF1(string $text): string
    {
        return json_encode(['verdict' => 'changes', 'findings' => [[
            'id' => 'F1', 'severity' => 'P3', 'file' => 'src/Cart.php', 'line' => 2, 'symbol' => null, 'text' => $text, 'fixable_by' => 'developer', 'repeat' => true, 'requirement' => null, 'evidence' => null,
            'regression' => false, 'gate_gap' => false, 'title' => 'The discount is lost', 'kind' => 'logic', 'tags' => [], 'search_target' => null,
        ]], 'resolved' => [], 'follow_ups' => []], JSON_THROW_ON_ERROR);
    }

    private function judged(ReviewRound $round): ReviewRound
    {
        $id = $round->id()->toRfc4122();
        $this->fixture->judge(new VerdictPerRole())(new DecideRound($id));

        return $this->fixture->round($id);
    }

    private function finding(string $id, bool $repeat = false): Finding
    {
        return new Finding($id, Severity::P1, 'src/Cart.php', 2, null, 'The discount is lost.', FixableBy::Developer, $repeat, 'Storytelling', null);
    }

    private function changes(Finding $finding): Verdict
    {
        return new Verdict(Decision::Changes, [$finding], [], []);
    }

    /**
     * @return array<string, ?string>
     */
    private function failuresOf(ReviewRound $round): array
    {
        return array_map(static fn (RoundReviewer $reviewer): ?string => $reviewer->failure(), $this->byRole($round));
    }

    /**
     * @return array<string, Verdict>
     */
    private function verdictsOf(ReviewRound $round): array
    {
        $stored = self::getContainer()->get('serializer.stored');

        return array_filter(array_map(static fn (RoundReviewer $reviewer): ?Verdict => new StoredVerdicts($stored)->ofReviewer($reviewer), $this->byRole($round)));
    }

    /**
     * @return array<string, RoundReviewer>
     */
    private function byRole(ReviewRound $round): array
    {
        $reviewers = array_column(array_map(static fn (RoundReviewer $reviewer): array => [$reviewer->rolePrompt(), $reviewer], $round->reviewers()), 1, 0);
        ksort($reviewers);

        return $reviewers;
    }

    /**
     * @return array<string, FindingStatus>
     */
    private function ledger(): array
    {
        return array_column(array_map(static fn (TrackedFinding $tracked): array => [$tracked->id, $tracked->status], $this->fixture->storedFindings(RoundFixture::CHANGE)), 1, 0);
    }

    /**
     * @return list<string>
     */
    private function shownIds(ReviewBrief $brief): array
    {
        return array_map(static fn (Finding $finding): string => $finding->id, $brief->since->earlier->findings ?? []);
    }

    private function reading(): RoundLedgerReading
    {
        return new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([]));
    }
}
