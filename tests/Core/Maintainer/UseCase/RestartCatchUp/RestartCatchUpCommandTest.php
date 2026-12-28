<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Maintainer\UseCase\RestartCatchUp;

use DateTimeImmutable;
use Fiber;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Maintainer\UseCase\RestartCatchUp\RestartCatchUpCommand;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\CatchUpRunNotRequested;
use Intakt\Core\Review\Contract\CatchUpRunRequested;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\FailedCatchUp;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpHandOvers;
use Intakt\Core\Review\UseCase\RunCatchUp\CatchUpHistory;
use Intakt\Core\Review\UseCase\RunCatchUp\DueCatchUps;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Core\Dashboard\Infrastructure\FiberWaitingLockStore;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\BeforeFirstAppendOf;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\ConsoleDisplay;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Stored rows instead of real reviews, because the command reads and writes nothing else; SubstitutedRoundLandsTest runs the reviews around it.
#[Group('persistence')]
#[CoversClass(RestartCatchUpCommand::class)]
#[CoversClass(CatchUpHandOvers::class)]
#[CoversClass(CatchUpHistory::class)]
#[CoversClass(DueCatchUps::class)]
#[CoversClass(CatchUpRunNotRequested::class)]
#[CoversClass(CatchUpRunRequested::class)]
#[CoversClass(FailedCatchUp::class)]
final class RestartCatchUpCommandTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/7';
    private const string ROUND = '0193d3a4-0000-7000-8000-000000000007';
    private const string REVIEWER = '0193d3a4-0000-7000-8000-000000000071';
    private const string FIRST_RUN = '0193d3a4-0000-7000-8000-000000000001';
    private const string RETRY = '0193d3a4-0000-7000-8000-000000000002';

    private RoundFixture $fixture;

    public function testWithNothingHandedOverItSaysSo(): void
    {
        $this->endedRuns(self::FIRST_RUN);

        $tester = $this->catchUps();

        $tester->assertCommandIsSuccessful();
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('No catch-up review is handed over.'));
    }

    public function testAHandedOverCatchUpIsListedAsFailedWithItsPullRequestReviewerRunAndReason(): void
    {
        $this->endedRuns(self::FIRST_RUN, self::RETRY);

        $display = $this->catchUps()->getDisplay();

        self::assertMatchesRegularExpression('~alpha +'.preg_quote(self::PULL, '~').' +security +failed +'.self::RETRY.' +the review job <ran> out of time~', $display);
        self::assertStringNotContainsString(self::FIRST_RUN, $display);
    }

    public function testAReviewerThatSaidItWasBlockedWithoutAReasonIsListedInWords(): void
    {
        $this->endedRuns(self::FIRST_RUN);
        $this->fixture->recordingLedger()->catchUpEnded(new CatchUpEnded(self::ROUND, self::REVIEWER, self::RETRY, Decision::Blocked));

        self::assertStringContainsString('the reviewer said it was blocked', $this->catchUps()->getDisplay());
    }

    public function testARequestIsRecordedOnceForTheFailedRetryAndASecondOneIsRefused(): void
    {
        $this->endedRuns(self::FIRST_RUN, self::RETRY);

        $this->catchUps(self::RETRY)->assertCommandIsSuccessful();
        $again = $this->catchUps(self::RETRY);

        self::assertSame(Command::FAILURE, $again->getStatusCode());
        self::assertThat($again->getDisplay(), ConsoleDisplay::shows('No catch-up review is handed over with the failed run '.self::RETRY.': another run was asked for already'));
        self::assertSame(['{"round":"'.self::ROUND.'","reviewer":"'.self::REVIEWER.'","failed_run":"'.self::RETRY.'"}'], $this->requests());
        self::assertThat($this->catchUps()->getDisplay(), ConsoleDisplay::shows('No catch-up review is handed over.'));
    }

    public function testASecondRequestThatArrivesWhileTheFirstIsBeingRecordedWaitsAndIsRefused(): void
    {
        $this->endedRuns(self::FIRST_RUN, self::RETRY);
        // Two instances over one store, because two Maintainer processes share nothing but the lock and the ledger.
        $locks = new LockFactory(new FiberWaitingLockStore());
        $handOvers = fn (Ledger $ledger): CatchUpHandOvers => new CatchUpHandOvers(new DueCatchUps($ledger, $this->fixture->ledgerPayloads()), $this->fixture->recordingLedger($ledger), $locks);
        $second = new Fiber(fn (): bool => $handOvers($this->fixture->ledger())->requestRunAfter(self::RETRY));
        $first = $handOvers(new BeforeFirstAppendOf($this->fixture->ledger(), LedgerEventKind::CatchUpRunRequested, static function () use ($second): void {
            $second->start();
        }));

        self::assertTrue($first->requestRunAfter(self::RETRY));
        self::assertTrue($second->isSuspended());
        $second->resume();

        self::assertFalse($second->getReturn());
        self::assertCount(1, $this->requests());
    }

    public function testARequestForARunThatIsNotTheFailedRetryIsRefusedAndRecordsNothing(): void
    {
        $this->endedRuns(self::FIRST_RUN, self::RETRY);

        self::assertSame(Command::FAILURE, $this->catchUps(self::FIRST_RUN)->getStatusCode());
        self::assertSame(Command::FAILURE, $this->catchUps('')->getStatusCode());
        self::assertSame([], $this->requests());
    }

    public function testARequestTheLedgerRefusesFailsWithTheReasonAndLeavesTheHandOverStanding(): void
    {
        $this->endedRuns(self::FIRST_RUN, self::RETRY);
        $refusing = new KindRefusingLedger($this->fixture->ledger());
        $refusing->refused = LedgerEventKind::CatchUpRunRequested;
        $handOvers = new CatchUpHandOvers(new DueCatchUps($refusing, $this->fixture->ledgerPayloads()), $this->fixture->recordingLedger($refusing), new LockFactory(new InMemoryStore()));

        $tester = new CommandTester(new RestartCatchUpCommand($handOvers));
        $tester->execute(['run' => self::RETRY]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('The run was not asked for, and the catch-up review stays with the Maintainer: The ledger did not store the catch_up_run_requested event: the ledger is down'));
        self::assertCount(1, $handOvers->handedOver());
        $refusing->refused = null;
        self::assertTrue($handOvers->requestRunAfter(self::RETRY));
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function endedRuns(string ...$runs): void
    {
        $commit = str_repeat('a', 40);
        $due = new CatchUpDue(self::ROUND, self::REVIEWER, 'security', Tier::Strong, 'alpha', self::PULL, $commit, $commit, $commit, new DateTimeImmutable('2026-10-28T10:00:00+00:00'), false);
        $this->fixture->recordingLedger()->catchUpDue($due);
        foreach ($runs as $run) {
            // A tag in the reason, because the console would otherwise read it as a style and drop it.
            $this->fixture->recordingLedger()->catchUpEnded(CatchUpEnded::withoutVerdict($due, $run, 'the review job <ran> out of time'));
        }
    }

    private function catchUps(?string $failedRun = null): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel ?? self::fail('The kernel is booted in setUp().'))->find('intakt:maintainer:catch-ups'));
        $tester->execute(null === $failedRun ? [] : ['run' => $failedRun]);

        return $tester;
    }

    /**
     * @return list<string>
     */
    private function requests(): array
    {
        $requests = [];
        foreach ($this->fixture->ledger()->readOfKind(LedgerEventKind::CatchUpRunRequested) as $recorded) {
            $requests[] = $recorded->event->payload;
        }

        return $requests;
    }
}
