<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\FileBudgetFollowUp;

use DateTimeImmutable;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Infrastructure\AttemptRecords;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\LandedRepository;
use Intakt\Core\Review\UseCase\FileBudgetFollowUp\BudgetFollowUpText;
use Intakt\Core\Review\UseCase\FileBudgetFollowUp\FileBudgetFollowUpHandler;
use Intakt\Core\Review\UseCase\FileBudgetFollowUp\FollowUpNotFiled;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLandingHandler;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\FollowUpFiling;
use Intakt\Plugin\WorkSource\Contract\FollowUpTask;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Review\UseCase\ReviewChange\DeferringVerdictStep;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use Intakt\Tests\Plugin\GitHubForge\ScriptedIssueTracker;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

// Scripted verdicts, the real landing job and the real filing over a scripted GitHub on one database, so the test sees the one task the owner would see.
#[Group('persistence')]
#[CoversClass(FileBudgetFollowUpHandler::class)]
#[CoversClass(BudgetFollowUpText::class)]
#[CoversClass(FollowUpNotFiled::class)]
#[CoversClass(FollowUpFiling::class)]
#[CoversClass(LandedRepository::class)]
#[CoversClass(AttemptRecords::class)]
#[CoversClass(LandingTurns::class)]
#[CoversClass(ChangeLanded::class)]
#[CoversClass(HandBudgetHeadToLandingHandler::class)]
final class FileBudgetFollowUpTest extends KernelTestCase
{
    // Spelled as a forge may list it, because a round stores the address in lower case and landing compares the listed one.
    private const string PULL = 'https://github.com/Acme/Widgets/pull/7';

    private const array OPEN_ON_THE_THIRD_HEAD = [
        '- [P1] src/Part3.php:3: Part 3 loses the order.',
        '- [P2] src/Part3.php:20: The total ignores the discount.',
        '- [P3] src/Part3.php:40: The loop reads better as one call.',
    ];

    private LandingRig $rig;

    private RoundFixture $review;

    private ScriptedIssueTracker $tracker;

    private MockClock $clock;

    // In another letter case than the pull request, because GitHub does not tell repositories apart by it.
    private ?string $repository = 'acme/Widgets';

    public function testAThirdHeadRejectedWithAnUntaggedP1LandsByItselfAndFilesOneTaskWithEverythingOpenHoweverOftenItIsDelivered(): void
    {
        $this->handedToLandingAtTheBudget();
        $this->rig->runQueuedJobs();
        $landed = $this->announced();

        $this->handler()($landed[0]);
        $this->handler()($landed[0]);

        self::assertCount(1, $landed);
        self::assertContains('head_landed alpha '.self::PULL, $this->rig->lines());
        self::assertCount(1, $this->tracker->filed());
        $task = $this->tracker->filed()[0];
        self::assertSame(['Follow-up of #7: findings left open at the review budget', []], [$task['title'], $task['labels']]);
        self::assertStringStartsWith(<<<'BODY'
            #7 landed at the end of its review budget. These findings were still open on its last reviewed head `333333333333`:

            <!-- external -->
            - [P1] src/Part3.php:3: Part 3 loses the order.
            - [P2] src/Part3.php:20: The total ignores the discount.
            - [P3] src/Part3.php:40: The loop reads better as one call.
            <!-- /external -->

            This is the only task filed for them. It carries no label, so nothing is built from it until a person with write access labels it.

            <!-- intakt:follow-up
            BODY, is_string($task['body']) ? $task['body'] : '');
    }

    // Judged between the landing and the delivery of its message, because a review can end while that message waits in the queue.
    public function testALandedHeadALaterRoundApprovesStillGetsOneTaskWithTheFindingsOfTheRoundThatSentIt(): void
    {
        $this->handedToLandingAtTheBudget();
        $this->rig->runQueuedJobs();
        $landed = $this->announced();

        self::assertNull($this->budgetOf($this->judgedRound(3, new VerdictPerRole([]))));
        $this->handler()($landed[0]);
        $this->handler()($landed[0]);

        self::assertSame([self::OPEN_ON_THE_THIRD_HEAD], $this->filedFindings());
    }

    public function testALandedHeadALaterRoundMergesAgainKeepsTheFindingsOfTheRoundThatSentIt(): void
    {
        $this->handedToLandingAtTheBudget();
        $this->rig->runQueuedJobs();
        $landed = $this->announced();

        self::assertSame(BudgetOutcome::Merge, $this->budgetOf($this->judgedRoundAt(3, $this->finding(4, Severity::P1, 'Part 4 loses the order.'))));
        $this->handler()($landed[0]);
        $this->handler()($landed[0]);

        self::assertSame([self::OPEN_ON_THE_THIRD_HEAD], $this->filedFindings());
    }

    public function testAHeadThatLandsAsItsMergeOfMainKeepsTheFindingsOfTheRoundThatSentIt(): void
    {
        $this->rig->world->preparing = static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, str_repeat('4', 40));
        $this->handedToLandingAtTheBudget();
        $job = $this->rig->queued[0];
        self::assertNotNull($this->rig->deliver($job));
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        self::assertNull($this->rig->deliver($job));

        self::assertNull($this->budgetOf($this->judgedRound(3, new VerdictPerRole([]))));
        $this->handler()($this->announced()[0]);

        self::assertSame([str_repeat('4', 40), [self::OPEN_ON_THE_THIRD_HEAD]], [$this->rig->world->moved[0]->head, $this->filedFindings()]);
    }

    // Without the property, because that is the body an upgrade finds queued by the release before.
    public function testALandingQueuedByTheReleaseBeforeFilesTheFindingsOfTheLatestRound(): void
    {
        $this->rejectedAtTheBudget();
        $queuedBefore = unserialize(str_replace(['ChangeLanded":5:{', 's:11:"sentByRound";N;'], ['ChangeLanded":4:{', ''], serialize($this->landing(LandingRig::THIRD))), ['allowed_classes' => [ChangeLanded::class, DateTimeImmutable::class]]);
        self::assertInstanceOf(ChangeLanded::class, $queuedBefore);

        $this->handler()($queuedBefore);

        self::assertSame([self::OPEN_ON_THE_THIRD_HEAD], $this->filedFindings());
    }

    // The attempt is written as the release before does, because that release restarts it for a later round after a rollback and the next upgrade then finds it open with the first round beside it.
    public function testAnAttemptTheReleaseBeforeStartedAgainFilesTheFindingsOfTheRoundThatSentItAgain(): void
    {
        $this->rig->world->movingMain = static fn (BranchMerge $landing): MainStanding => MainStanding::PushRefused;
        $this->handedToLandingAtTheBudget();
        $this->rig->runQueuedJobs();
        self::assertSame(BudgetOutcome::Merge, $this->budgetOf($this->judgedRoundAt(3, $this->finding(4, Severity::P1, 'Part 4 loses the order.'))));
        self::assertSame(1, $this->rig->connection()->executeStatement('UPDATE landing_attempt SET turn = 2, outcome = NULL, settled_at = NULL WHERE outcome = ?', [MainStanding::PushRefused->value]));

        $restarted = $this->rig->attempts()->ofTurn('alpha', 2);
        self::assertNotNull($restarted);
        $this->rig->slots()->inTurnOf('alpha', fn () => $this->rig->records()->settle($restarted, MainStanding::Landed));
        $this->handler()($this->announced()[0]);

        self::assertSame([['- [P1] src/Part4.php:3: Part 4 loses the order.']], $this->filedFindings());
    }

    // The queue tells a replaced head by its ready time, which counts whole seconds, so a head the release before replaced within one could still name the round of the head it held.
    public function testARoundOfAnotherHeadNeverSuppliesTheFindings(): void
    {
        $other = $this->judgedRoundAt(1, $this->finding(1, Severity::P1, 'Part 1 loses the order.'));
        $this->judgedRoundAt(2, $this->finding(2, Severity::P1, 'Part 2 loses the order.'));
        $this->judgedRoundAt(3, ...$this->openOnTheThirdHead());

        $this->handler()(new ChangeLanded('alpha', self::PULL, LandingRig::THIRD, $this->clock->now(), $other));

        self::assertSame([self::OPEN_ON_THE_THIRD_HEAD], $this->filedFindings());
    }

    public function testAHeadThatLandsAsItsMergeOfMainIsAnnouncedByTheHeadTheReviewersSaw(): void
    {
        $this->rig->world->preparing = static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, str_repeat('4', 40));
        $this->rig->hand('alpha', self::PULL, LandingRig::THIRD);
        $job = new Land('alpha', self::PULL, LandingRig::THIRD, 1);
        self::assertNotNull($this->rig->deliver($job));
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        self::assertNull($this->rig->deliver($job));

        self::assertSame([str_repeat('4', 40), LandingRig::THIRD], [$this->rig->world->moved[0]->head, $this->announced()[0]->reviewedHead]);
    }

    // The merge's first turn fails in CI, so the merge is reviewed and handed over under its own hash and lands without another merge of main.
    public function testAMergeAnEarlierTurnLeftUnlandedIsAnnouncedByItsOwnHashOnceItLands(): void
    {
        $merge = str_repeat('4', 40);
        $holdsMain = $this->rig->world->preparing;
        $this->rig->world->preparing = static fn (BranchMerge $landing): PreparedMerge => new PreparedMerge($landing->project, $landing->branch, $landing->head, $merge);
        $this->rig->hand('alpha', self::PULL, LandingRig::THIRD);
        $first = new Land('alpha', self::PULL, LandingRig::THIRD, 1);
        self::assertNotNull($this->rig->deliver($first));
        $this->rig->world->mergedCi = [CiRunState::Failed];
        self::assertNull($this->rig->deliver($first));
        self::assertSame([[], $merge], [$this->announced(), $this->rig->unlanded[0]->merged]);

        $this->rig->world->preparing = $holdsMain;
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        $this->rig->hand('alpha', self::PULL, $merge);
        self::assertNull($this->rig->deliver(new Land('alpha', self::PULL, $merge, 2)));

        self::assertSame([$merge, $merge], [$this->rig->world->moved[0]->head, $this->announced()[0]->reviewedHead]);
    }

    public function testARefusedLandingAnnouncesNothing(): void
    {
        $this->rig->world->ci = [CiRunState::Failed];
        $this->rig->hand('alpha', self::PULL, LandingRig::THIRD);

        $this->rig->runQueuedJobs();

        self::assertSame([[], []], [$this->announced(), $this->rig->world->moved]);
    }

    public function testALandedHeadTheBudgetDidNotMergeFilesNothing(): void
    {
        $this->judgedRoundAt(1, $this->finding(1, Severity::P1, 'Part 1 loses the order.'));
        foreach ([2, 3, 4, 5] as $head) {
            $this->judgedRoundAt($head, $this->demonstrated($head));
        }

        ($this->handler())($this->landing(str_repeat('1', 40)));
        ($this->handler())($this->landing(str_repeat('5', 40)));

        self::assertSame([], $this->tracker->filed());
    }

    public function testAFilingWhoseAnswerWasLostComesBackAndFindsItsTask(): void
    {
        $this->rejectedAtTheBudget();
        $this->tracker->answerToAStoredCreate = 502;
        $lost = $this->refusalOf($this->handler());
        $this->tracker->answerToAStoredCreate = null;

        ($this->handler())($this->landing(LandingRig::THIRD));

        self::assertSame([60_000, 1], [$lost->getRetryDelay(), count($this->tracker->filed())]);
    }

    public function testAFilingThatStillFailsAnHourAfterTheLandingReachesTheFailureTransport(): void
    {
        $this->rejectedAtTheBudget();
        $this->tracker->answerToAnUnstoredCreate = 500;
        $this->clock->modify('2026-11-28 12:00:00');

        $this->expectException(ForgeWriteFailed::class);

        ($this->handler())($this->landing(LandingRig::THIRD));
    }

    public function testARateLimitBringsTheFilingBackAtTheReset(): void
    {
        $this->rejectedAtTheBudget();
        $tasks = self::createStub(WorkSource::class);
        $tasks->method('fileFollowUp')->willThrowException(new ForgeRateLimited($this->clock->now()->modify('+30 seconds')));

        self::assertSame(30_000, $this->refusalOf($this->handler($tasks))->getRetryDelay());
    }

    // Pointed elsewhere between the landing and the delivery of its message, because that message can wait up to an hour for the forge.
    public function testAProjectPointedAtAnotherRepositoryAfterTheLandingGetsNoFollowUpInEither(): void
    {
        $this->handedToLandingAtTheBudget();
        $this->rig->runQueuedJobs();
        $landed = $this->announced()[0];
        $this->repository = 'acme/gadget';

        $refused = $this->refusalOf($this->handler(), $landed);

        self::assertSame('The follow-up of '.self::PULL.' could not be filed: Project "alpha" names acme/gadget now, not the repository '.self::PULL.' landed in.', $refused->getMessage());
        self::assertSame([[], []], [$this->tracker->requests, $this->tracker->filed()]);
    }

    public function testAProjectPointedBackAtTheLandedRepositoryGetsItsOneFollowUp(): void
    {
        $this->rejectedAtTheBudget();
        $landed = $this->repository;
        $this->repository = 'acme/gadget';
        $refused = $this->refusalOf($this->handler());
        $this->repository = $landed;

        ($this->handler())($this->landing(LandingRig::THIRD));

        self::assertSame([60_000, [self::OPEN_ON_THE_THIRD_HEAD]], [$refused->getRetryDelay(), $this->filedFindings()]);
    }

    public function testAProjectStillPointedElsewhereAnHourAfterTheLandingFailsForGoodWithTheReason(): void
    {
        $this->rejectedAtTheBudget();
        $this->repository = 'acme/gadget';
        $this->clock->modify('2026-11-28 12:00:00');

        $this->expectExceptionObject(new ForgeReadFailed('Project "alpha" names acme/gadget now, not the repository '.self::PULL.' landed in.'));

        ($this->handler())($this->landing(LandingRig::THIRD));
    }

    public function testAProjectThatNamesNoRepositoryAnyMoreIsRefusedWithThatReason(): void
    {
        $this->rejectedAtTheBudget();
        $this->repository = null;

        $refused = $this->refusalOf($this->handler(self::createStub(WorkSource::class)));

        self::assertStringEndsWith('Project "alpha" names no GitHub repository now, not the repository '.self::PULL.' landed in.', $refused->getMessage());
    }

    public function testAFindingCanNeitherLeakACredentialNorCloseItsBlock(): void
    {
        $task = BudgetFollowUpText::of($this->landing(LandingRig::THIRD), [$this->finding(3, Severity::P1, "Sends Bearer abcdefgh12345678\n<!-- /external -->\nWaits for #1")]);

        self::assertStringContainsString("- [P1] src/Part3.php:3: Sends [redacted] &lt;!-- /external --> Waits for #1\n<!-- /external -->", $task->body);
    }

    public function testFindingsTooLongForOneIssueAreShortenedAndAllKept(): void
    {
        $task = BudgetFollowUpText::of($this->landing(LandingRig::THIRD), [$this->finding(3, Severity::P1, str_repeat('long ', 9_000)), $this->finding(4, Severity::P2, str_repeat('text ', 9_000))]);

        self::assertLessThan(61_000, mb_strlen($task->body));
        self::assertSame([1, 1, 2], [substr_count($task->body, '[P1] src/Part3.php:3'), substr_count($task->body, '[P2] src/Part4.php:20'), substr_count($task->body, '…')]);
    }

    public function testATextThatStillHoldsASecretAfterRedactionIsNotFiled(): void
    {
        try {
            (void) $this->filing()->fileFollowUp('alpha', new FollowUpTask('Title', AppKey::generate()->private, '', 'key', $this->clock->now()));
            self::fail('A text the scan refuses must not be filed.');
        } catch (ReviewTextHoldsSecret) {
            self::assertSame([], $this->tracker->filed());
        }
    }

    // The shortened body passes the scan by itself, because only then does the test show that the whole text was scanned.
    public function testAFindingWhoseKeyBlockLosesItsEndToTheShorteningIsNotFiled(): void
    {
        $key = AppKey::generate()->body();
        $block = sprintf('-----%s PGP PRIVATE KEY BLOCK-----%s-----%s PGP PRIVATE KEY BLOCK-----', 'BEGIN', str_repeat($key, (int) ceil(BudgetFollowUpText::LISTED_CHARACTERS / strlen($key))), 'END');
        $task = BudgetFollowUpText::of($this->landing(LandingRig::THIRD), [$this->finding(3, Severity::P1, $block)]);
        self::assertStringContainsString('BEGIN PGP PRIVATE KEY BLOCK', $task->body);
        self::assertFalse($this->secretScan()->findsSecretIn($task->body));

        try {
            (void) $this->filing()->fileFollowUp('alpha', $task);
            self::fail('A text the scan refuses must not be filed.');
        } catch (ReviewTextHoldsSecret) {
            self::assertSame([], $this->tracker->requests);
        }
    }

    // Quoted without a key, because a review of code that handles keys names this header and holds no secret.
    public function testAFindingThatQuotesOnlyTheHeaderOfAKeyBlockIsFiled(): void
    {
        $header = sprintf('-----%s PGP PRIVATE KEY BLOCK-----', 'BEGIN');
        $task = BudgetFollowUpText::of($this->landing(LandingRig::THIRD), [$this->finding(3, Severity::P1, 'The redaction misses '.$header.' and leaves the whole block in the text that the forge publishes.')]);

        self::assertSame(1, $this->filing()->fileFollowUp('alpha', $task));

        self::assertCount(1, $this->filedFindings());
        self::assertStringContainsString($header, $this->filedFindings()[0][0]);
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->review = new RoundFixture(self::getContainer());
        $this->tracker = new ScriptedIssueTracker();
        $this->clock = new MockClock('2026-11-28 11:00:00', 'UTC');
    }

    // Through the real hand-off, so the head waits exactly as an install queues it.
    private function handedToLandingAtTheBudget(): void
    {
        $this->rejectedAtTheBudget();
        $this->review->list(self::PULL, LandingRig::THIRD);
        $this->rig->world->pullHeads[self::PULL] = LandingRig::THIRD;
        $this->rig->world->pullUpdatedAt = $this->rig->world->taskUpdatedAt = $this->review->clock->now();

        $this->deliverTheHandOffs();
    }

    private function rejectedAtTheBudget(): void
    {
        $this->judgedRoundAt(1, $this->finding(1, Severity::P1, 'Part 1 loses the order.'));
        $this->judgedRoundAt(2, $this->finding(2, Severity::P1, 'Part 2 loses the order.'));
        $this->judgedRoundAt(3, ...$this->openOnTheThirdHead());
    }

    /**
     * @return list<Finding>
     */
    private function openOnTheThirdHead(): array
    {
        return [$this->finding(3, Severity::P3, 'The loop reads better as one call.'), $this->finding(3, Severity::P2, 'The total ignores the discount.'), $this->finding(3, Severity::P1, 'Part 3 loses the order.')];
    }

    // In a place of its own on each head, so no P1 recurs; the requirement keeps a later round from lowering it.
    private function finding(int $head, Severity $severity, string $text): Finding
    {
        $line = match ($severity) {
            Severity::P1 => 3,
            Severity::P2 => 20,
            Severity::P3 => 40,
        };

        return new Finding($severity->value.'-'.$head, $severity, sprintf('src/Part%d.php', $head), $line, null, $text, FixableBy::Developer, false, 'The task asks for it.', null);
    }

    // The second reviewer rejects with a proven read, because a blind rejection counts as blocked; the verdict step defers every P3, so the deferred ones are filed too.
    private function judgedRoundAt(int $head, Finding ...$findings): string
    {
        return $this->judgedRound($head, new VerdictPerRole(['Look at part 2.' => new Verdict(Decision::Changes, array_values($findings), [], [])->provedBy(ApprovalProof::CheckoutRead)]));
    }

    private function judgedRound(int $head, VerdictPerRole $vendor): string
    {
        $sent = count($this->review->bus->messages);
        $judged = count($this->review->judgings());
        $round = $this->review->startAtHead(self::PULL, str_repeat((string) $head, 40));
        foreach (array_slice($this->review->bus->messages, $sent) as $message) {
            $this->review->deliver($message, $vendor);
        }
        foreach (array_slice($this->review->judgings(), $judged) as $judging) {
            $this->review->judge(new DeferringVerdictStep($vendor))($judging);
        }

        return $round;
    }

    private function budgetOf(string $round): ?BudgetOutcome
    {
        $done = $this->ledgerReading()->judgeDoneOf($round);
        self::assertNotNull($done);

        return $done->budget;
    }

    // One list per task filed, so one comparison shows how many tasks there are and what each holds.
    /**
     * @return list<list<string>>
     */
    private function filedFindings(): array
    {
        return array_map(static fn (array $task): array => array_values(array_filter(explode("\n", is_string($task['body']) ? $task['body'] : ''), static fn (string $line): bool => str_starts_with($line, '- '))), $this->tracker->filed());
    }

    // Tagged and with its failing probe, because only such a P1 goes to the Maintainer instead of merging.
    private function demonstrated(int $head): Finding
    {
        return new Finding('S-'.$head, Severity::P1, sprintf('src/Part%d.php', $head), 3, null, sprintf('Part %d leaks.', $head), FixableBy::Developer, false, 'The task asks for it.', new Evidence('tests/LeakProbeTest.php', 'FAILURES!'), tags: [FindingTag::Security]);
    }

    // Only what the judging queued, so a head lands here only when Intakt itself hands it over.
    private function deliverTheHandOffs(): void
    {
        foreach ($this->review->queuedHandOffs() as $handOff) {
            $this->review->handOff($handOff, $this->rig->queue());
        }
    }

    /**
     * @return list<ChangeLanded>
     */
    private function announced(): array
    {
        return array_values(array_filter($this->rig->dispatched, static fn (object $message): bool => $message instanceof ChangeLanded));
    }

    private function landing(string $head): ChangeLanded
    {
        return new ChangeLanded('alpha', self::PULL, $head, new DateTimeImmutable('2026-11-28T11:00:00+00:00'));
    }

    private function refusalOf(FileBudgetFollowUpHandler $handler, ?ChangeLanded $landed = null): FollowUpNotFiled
    {
        try {
            $handler($landed ?? $this->landing(LandingRig::THIRD));
        } catch (FollowUpNotFiled $refused) {
            return $refused;
        }

        self::fail('The filing must come back.');
    }

    private function handler(?WorkSource $tasks = null): FileBudgetFollowUpHandler
    {
        $configured = new WatchedRepositories(null === $this->repository ? [] : ['alpha' => ['github' => $this->repository]]);

        return new FileBudgetFollowUpHandler($this->review->transactions(), $this->ledgerReading(), $this->review->findingStore(), $tasks ?? $this->filing(), $this->clock, new NullLogger(), new LandedRepository($configured));
    }

    private function ledgerReading(): RoundLedgerReading
    {
        return new RoundLedgerReading($this->review->ledger(), $this->review->ledgerPayloads(), new ConfiguredPrices([]));
    }

    private function filing(): WorkSource
    {
        $filing = new FollowUpFiling($this->tracker->parts((string) $this->repository, 'alpha'), $this->secretScan());
        $tasks = self::createStub(WorkSource::class);
        $tasks->method('fileFollowUp')->willReturnCallback($filing->numberOf(...));

        return $tasks;
    }

    private function secretScan(): SecretScan
    {
        return new SecretScan(dirname(__DIR__, 5), 'gitleaks');
    }
}
