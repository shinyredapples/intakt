<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Infrastructure\StoredCompletedLandings;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\StoredBudgetMerges;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Review\UseCase\ReviewChange\DeferringVerdictStep;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\DiffRead;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

// Scripted verdicts, the real landing job and the real page on one database, so each test reads what the owner would.
#[Group('persistence')]
#[CoversClass(StoredBudgetMerges::class)]
#[CoversClass(StoredCompletedLandings::class)]
final class BudgetMergesPageTest extends WebTestCase
{
    // Spelled as a forge may list it, because a round stores the address in lower case and the listing must still match it.
    private const string PULL = 'https://github.com/Acme/Widgets/pull/7';

    private const string SECOND_PULL = 'https://github.com/Acme/Widgets/pull/8';

    private const string THIRD_PULL = 'https://github.com/Acme/Widgets/pull/9';

    private KernelBrowser $browser;

    private LandingRig $rig;

    private RoundFixture $review;

    public function testOfTheThreeReviewOutcomesOnlyTheBudgetMergeIsListed(): void
    {
        $this->approvedOnASplitVote(self::PULL);
        $this->rejectedAtTheBudget(self::SECOND_PULL);
        $this->handedToTheMaintainer(self::THIRD_PULL);

        $this->land(self::PULL, LandingRig::SECOND);
        $this->deliverTheHandOffs();
        $this->rig->runQueuedJobs();

        self::assertSame(['alpha '.self::PULL.' 222222222222', 'alpha '.self::SECOND_PULL.' 333333333333'], $this->landedChanges());
        self::assertSame(['alpha '.self::SECOND_PULL.' 333333333333'], $this->listed());
        self::assertTrue($this->review->escalationsOfChange()->handedOverAtReviewBudget('alpha', self::THIRD_PULL, str_repeat('5', 40)));
    }

    public function testAHeadMergedAtTheBudgetIsListedOnceItHasLanded(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->deliverTheHandOffs();

        $beforeItLands = $this->listed();
        $this->rig->runQueuedJobs();

        self::assertSame([[], ['alpha '.self::PULL.' 333333333333']], [$beforeItLands, $this->listed()]);
    }

    public function testAHeadThatLandsAsItsMergeOfMainIsListedByTheCommitTheReviewersSaw(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->rig->world->preparing = static fn (BranchMerge $merge): PreparedMerge => new PreparedMerge($merge->project, $merge->branch, $merge->head, str_repeat('4', 40));
        $this->deliverTheHandOffs();
        $job = $this->rig->queued[0];
        self::assertNotNull($this->rig->deliver($job));
        $this->rig->world->mergedCi = [CiRunState::Succeeded];

        self::assertNull($this->rig->deliver($job));

        self::assertSame([str_repeat('4', 40), ['alpha '.self::PULL.' 333333333333']], [$this->rig->world->moved[0]->head, $this->listed()]);
    }

    public function testARefusedLandingIsNotListed(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->rig->world->ci = [CiRunState::Failed];
        $this->deliverTheHandOffs();

        $this->rig->runQueuedJobs();

        self::assertSame([[], []], [$this->rig->world->moved, $this->listed()]);
    }

    public function testTheNewestLandingComesFirst(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->rejectedAtTheBudget(self::SECOND_PULL);

        $this->land(self::SECOND_PULL, LandingRig::THIRD);
        $this->rig->clock->modify('+1 hour');
        $this->land(self::PULL, LandingRig::THIRD);

        self::assertSame(['alpha '.self::PULL.' 333333333333', 'alpha '.self::SECOND_PULL.' 333333333333'], $this->listed());
    }

    public function testALaterApprovingRoundOnTheSameHeadKeepsTheLandingOffTheList(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->judgedRoundAt(self::PULL, 3);

        $this->land(self::PULL, LandingRig::THIRD);

        self::assertSame([1, []], [count($this->landedChanges()), $this->listed()]);
    }

    public function testABudgetDecisionOnAnEarlierHeadDoesNotListTheHeadThatLanded(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->judgedRoundAt(self::PULL, 4);

        $this->land(self::PULL, str_repeat('4', 40));

        self::assertSame([1, []], [count($this->landedChanges()), $this->listed()]);
    }

    public function testAChangeTheBudgetMergedOnTwoHeadsIsListedOnceForTheHeadThatLanded(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->judgedRoundAt(self::PULL, 4, $this->finding(4, Severity::P1, 'Part 4 loses the order.'));

        $this->land(self::PULL, str_repeat('4', 40));

        self::assertSame(['alpha '.self::PULL.' 444444444444'], $this->listed());
    }

    public function testEachListedMergeSaysItsProjectChangeReviewedCommitAndLandingTime(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->land(self::PULL, LandingRig::THIRD);

        $row = $this->reviewsPage()->filter('#budget-merges tbody tr');

        self::assertSame('alpha', $row->attr('data-project'));
        self::assertSame(['alpha', self::PULL, '333333333333', '2026-12-19 10:00:00 UTC'], $row->filter('td')->each(static fn (Crawler $cell): string => $cell->text()));
    }

    // Four of the seventeen exist because the budget merged something: the changes it merged, then the project's landings, merges of main and judged rounds, once each however many merges it has.
    public function testMoreMergesAtTheBudgetRunNoMoreQueriesAndLoadNoDiff(): void
    {
        $this->rejectedAtTheBudget(self::PULL);
        $this->land(self::PULL, LandingRig::THIRD);
        $ofOneMerge = $this->queriesOfTheReviewsPage();

        foreach ([self::SECOND_PULL, self::THIRD_PULL] as $change) {
            $this->rejectedAtTheBudget($change);
            $this->land($change, LandingRig::THIRD);
        }
        $ofThreeMerges = $this->queriesOfTheReviewsPage();

        self::assertSame([17, 17, 3], [count($ofOneMerge), count($ofThreeMerges), count($this->listed())]);
        self::assertSame([], array_values(array_filter($ofThreeMerges, DiffRead::isMadeBy(...))));
    }

    protected function setUp(): void
    {
        $this->browser = self::createClient(server: ['HTTP_HOST' => 'localhost:7780']);
        $this->browser->disableReboot();
        $this->rig = new LandingRig(self::getContainer());
        $this->review = new RoundFixture(self::getContainer());
    }

    private function approvedOnASplitVote(string $change): void
    {
        $this->judgedRoundAt($change, 1, $this->finding(1, Severity::P2, 'The total ignores the discount.'));
        $this->judgedRoundAt($change, 2, $this->finding(2, Severity::P2, 'The total rounds the discount down.'));
    }

    private function rejectedAtTheBudget(string $change): void
    {
        foreach ([1, 2, 3] as $head) {
            $this->judgedRoundAt($change, $head, $this->finding($head, Severity::P1, sprintf('Part %d loses the order.', $head)));
        }
        // As the watcher and the forge would, because the hand-over takes only the head they list.
        $this->review->list($change, LandingRig::THIRD);
        $this->rig->world->pullHeads[$change] = LandingRig::THIRD;
        // Not after that listing, because the head is ready as of it and a later change refuses the landing.
        $this->rig->world->pullUpdatedAt = $this->rig->world->taskUpdatedAt = $this->review->clock->now();
    }

    // Tagged and with its failing probe, because only such a P1 goes to the Maintainer instead of merging.
    private function handedToTheMaintainer(string $change): void
    {
        foreach ([1, 2, 3, 4, 5] as $head) {
            $this->judgedRoundAt($change, $head, new Finding('S-'.$head, Severity::P1, sprintf('src/Part%d.php', $head), 3, null, sprintf('Part %d leaks.', $head), FixableBy::Developer, false, 'The task asks for it.', new Evidence('tests/LeakProbeTest.php', 'FAILURES!'), tags: [FindingTag::Security]));
        }
    }

    // In a place of its own on each head, so no P1 recurs.
    private function finding(int $head, Severity $severity, string $text): Finding
    {
        return new Finding($severity->value.'-'.$head, $severity, sprintf('src/Part%d.php', $head), 3, null, $text, FixableBy::Developer, false, 'The task asks for it.', null);
    }

    // The second reviewer rejects with a proven read, because a blind rejection counts as blocked; with no findings both approve.
    private function judgedRoundAt(string $change, int $head, Finding ...$findings): void
    {
        $rejects = [] === $findings ? [] : ['Look at part 2.' => new Verdict(Decision::Changes, array_values($findings), [], [])->provedBy(ApprovalProof::CheckoutRead)];
        $vendor = new VerdictPerRole($rejects);
        $sent = count($this->review->bus->messages);
        $judged = count($this->review->judgings());
        $this->review->startAtHead($change, str_repeat((string) $head, 40));
        foreach (array_slice($this->review->bus->messages, $sent) as $message) {
            $this->review->deliver($message, $vendor);
        }
        foreach (array_slice($this->review->judgings(), $judged) as $judging) {
            $this->review->judge(new DeferringVerdictStep($vendor))($judging);
        }
    }

    private function land(string $change, string $head): void
    {
        $this->rig->hand('alpha', $change, $head);
        $this->rig->runQueuedJobs();
    }

    private function deliverTheHandOffs(): void
    {
        foreach ($this->review->queuedHandOffs() as $handOff) {
            $this->review->handOff($handOff, $this->rig->queue());
        }
    }

    /**
     * @return list<string>
     */
    private function landedChanges(): array
    {
        $landed = array_filter($this->rig->dispatched, static fn (object $message): bool => $message instanceof ChangeLanded);

        return array_values(array_map(static fn (ChangeLanded $change): string => sprintf('%s %s %s', $change->project, $change->change, substr($change->reviewedHead, 0, 12)), $landed));
    }

    /**
     * @return list<string>
     */
    private function listed(): array
    {
        return $this->reviewsPage()->filter('#budget-merges tbody tr')->each(static fn (Crawler $row): string => implode(' ', array_slice($row->filter('td')->each(static fn (Crawler $cell): string => $cell->text()), 0, 3)));
    }

    /**
     * @return list<string>
     */
    private function queriesOfTheReviewsPage(): array
    {
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $queries);
        // Cleared, because each page load of an install starts without the rounds this process judged.
        $this->review->entities->clear();
        $queries->reset();
        $this->reviewsPage();

        return array_values(array_map(static fn (array $query): string => is_string($query['sql']) ? $query['sql'] : '', array_merge(...array_values($queries->getData()))));
    }

    private function reviewsPage(): Crawler
    {
        $page = $this->browser->request('GET', '/reviews');
        self::assertResponseIsSuccessful();

        return $page;
    }
}
