<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\HandOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\KeyedHandOver;
use Intakt\Core\Build\UseCase\HandOverTask\TaskNotHandedOver;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Dashboard\Domain\WaitingItem;
use Intakt\Core\Dashboard\Infrastructure\LedgerHandedOverTasks;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\UseCase\HandOverTask\PostedTaskLabels;
use Intakt\Tests\Core\Build\UseCase\SizeTask\PostedTaskComments;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(LedgerHandedOverTasks::class)]
#[CoversClass(HandOverItem::class)]
#[UsesClass(OutcomeCause::class)]
#[UsesClass(WaitingItem::class)]
#[UsesClass(HandOverTask::class)]
#[UsesClass(HandedOverTask::class)]
#[UsesClass(KeyedHandOver::class)]
#[UsesClass(TaskNotHandedOver::class)]
#[UsesClass(KeyedComment::class)]
final class LedgerHandedOverTasksTest extends TestCase
{
    private DashboardLedger $ledger;

    public function testAHandedOverTaskWaitsWithItsProjectNumberAndCause(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertSame([['alpha', 7, OutcomeCause::ReviewCycles]], $this->waiting());
    }

    public function testAHandOverWhoseLabelWriteFailedShowsACardSayingTheHandOverIsNotFinished(): void
    {
        $ledger = new ReadBackLedger(new InMemoryLedger());
        $labels = new PostedTaskLabels();
        $labels->failing = true;

        try {
            new HandOverTask($ledger, $labels, new PostedTaskComments(), new LockFactory(new InMemoryStore()))->handOver(new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, 'https://github.com/acme/widgets/pull/9', 'a1'));
            self::fail('The label write failed, so the hand-over must stop.');
        } catch (TaskNotHandedOver) {
        }

        $card = WaitingItem::ofHandOver(new LedgerHandedOverTasks($ledger)->stillWaiting()[0]);

        self::assertStringContainsString('the hand-over is not finished: the label or the comment is not written on the issue yet', $card->consequence);
        self::assertStringNotContainsString('labelled the issue', $card->consequence);
    }

    public function testACompletedHandOverShowsACardSayingTheIssueWasLabelledAndCommentedOn(): void
    {
        $ledger = new ReadBackLedger(new InMemoryLedger());

        new HandOverTask($ledger, new PostedTaskLabels(), new PostedTaskComments(), new LockFactory(new InMemoryStore()))->handOver(new HandedOverTask('alpha', 7, OutcomeCause::ReviewCycles, 'https://github.com/acme/widgets/pull/9', 'a1'));
        $card = WaitingItem::ofHandOver(new LedgerHandedOverTasks($ledger)->stillWaiting()[0]);

        self::assertStringContainsString('labelled the issue and commented once why', $card->consequence);
    }

    public function testTwoRowsOfOneHandOverWaitAsOneItem(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertCount(1, $this->waiting());
    }

    public function testABuildStepOfTheTaskAfterItsHandOverEndsTheWait(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '7', 'build_job');

        self::assertSame([], $this->waiting());
    }

    public function testABuildStepBeforeTheHandOverLeavesItWaiting(): void
    {
        $this->ledger->passBuildStep('alpha', '7', 'pull_request');
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertCount(1, $this->waiting());
    }

    public function testABuildStepOfAnotherProjectOrTaskLeavesItWaiting(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('beta', '7', 'build_job');
        $this->ledger->passBuildStep('alpha', '77', 'build_job');

        self::assertCount(1, $this->waiting());
    }

    public function testASecondHandOverAfterTheTaskWasBuiltAgainWaitsAgain(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '7', 'build_job');
        $this->ledger->handOverTaskAgain(7, 'review_cycles');

        self::assertCount(1, $this->waiting());
    }

    public function testARowOfAnEarlierHandOverAfterItEndedDoesNotBringItBack(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '7', 'build_job');
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        self::assertSame([], $this->waiting());
    }

    public function testARowWithAnUnknownCauseOrNoIssueNumberIsSkipped(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'tired');
        $this->ledger->handOverTaskAgain(-1, 'review_cycles');

        self::assertSame([], $this->waiting());
    }

    public function testTheStatusReadsTheSameItemsFromItsOwnRead(): void
    {
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '8', 'build_job');

        self::assertEquals(new LedgerHandedOverTasks($this->ledger)->stillWaiting(), new LedgerHandedOverTasks($this->ledger)->in($this->ledger->readInOrder()));
    }

    protected function setUp(): void
    {
        $this->ledger = new DashboardLedger();
    }

    /**
     * @return list<array{string, int, OutcomeCause}>
     */
    private function waiting(): array
    {
        return array_map(static fn (HandOverItem $item): array => [$item->project, $item->task, $item->cause], new LedgerHandedOverTasks($this->ledger)->stillWaiting());
    }
}
