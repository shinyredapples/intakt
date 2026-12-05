<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Domain\ReworkRefusal;
use Intakt\Core\Build\UseCase\ReworkPullRequest\DecideRework;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkDecision;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkPullRequestCommand;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRequest;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkRuns;
use Intakt\Core\Build\UseCase\ReworkPullRequest\SentBackHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Build\RecordedSentBackPullRequests;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

// On the container and its SQLite ledger, with the recorded pull requests the install's test environment serves, so the wiring an install runs decides and counts.
#[CoversClass(ReworkPullRequestCommand::class)]
#[CoversClass(DecideRework::class)]
#[UsesClass(SentBackHead::class)]
#[UsesClass(ReworkRuns::class)]
#[UsesClass(ReworkRequest::class)]
#[UsesClass(ReworkDecision::class)]
#[UsesClass(ReworkRefusal::class)]
#[UsesClass(StoredChangeRequests::class)]
#[UsesClass(RecordedSentBackPullRequests::class)]
final class ReworkOnTheContainerTest extends KernelTestCase
{
    private const string VARIABLE = 'REWORK_RECORDING';

    private mixed $saved = null;

    public function testARecordedPullRequestOfAnotherAuthorIsRefusedWithItsReason(): void
    {
        $tester = $this->rework(8);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework refused (not_opened_by_intakt): this install did not open pull request 8\n", $tester->getDisplay());
    }

    public function testARecordedHeadWithGreenCiAndNoReviewAskingForChangesIsRefusedWithItsReason(): void
    {
        $tester = $this->rework(9);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("rework refused (nothing_to_rework): the current head of pull request 9 has no red CI run and no review asking for changes\n", $tester->getDisplay());
    }

    public function testTheFourthRunOfARecordedRedHeadIsRefusedAndTheTaskNeedsAPersonOnce(): void
    {
        $displays = array_map(fn (int $attempt): string => $this->rework(7)->getDisplay(), range(1, 5));

        self::assertSame([
            "rework accepted: run 1 of 3\n",
            "rework accepted: run 2 of 3\n",
            "rework accepted: run 3 of 3\n",
            "rework refused (run_limit_reached): pull request 7 had its 3 rework runs, so the task needs a person\n",
            "rework refused (run_limit_reached): pull request 7 had its 3 rework runs, so the task needs a person\n",
        ], $displays);
        self::assertCount(1, [...$this->ledger()->readOfKind(LedgerEventKind::TaskNeedsPerson)]);
    }

    protected function setUp(): void
    {
        $this->saved = $_SERVER[self::VARIABLE] ?? null;
        $_SERVER[self::VARIABLE] = $_ENV[self::VARIABLE] = dirname(__DIR__, 2).'/Fixtures/sent-back-pull-requests.json';
        self::bootKernel();
        EmptyDatabase::rowsIn(self::getContainer());
    }

    protected function tearDown(): void
    {
        unset($_SERVER[self::VARIABLE], $_ENV[self::VARIABLE]);

        if (null !== $this->saved) {
            $_SERVER[self::VARIABLE] = $this->saved;
        }

        parent::tearDown();
    }

    private function rework(int $number): CommandTester
    {
        $kernel = self::$kernel ?? self::bootKernel();
        $tester = new CommandTester(new Application($kernel)->find('intakt:build:rework'));
        $tester->execute(['project' => 'acme', 'number' => (string) $number]);

        return $tester;
    }

    private function ledger(): Ledger
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);

        return $ledger;
    }
}
