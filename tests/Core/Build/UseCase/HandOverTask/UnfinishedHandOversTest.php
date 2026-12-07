<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\UseCase\HandOverTask\CurrentHandOver;
use Intakt\Core\Build\UseCase\HandOverTask\HandedOverTask;
use Intakt\Core\Build\UseCase\HandOverTask\UnfinishedHandOvers;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(UnfinishedHandOvers::class)]
#[UsesClass(CurrentHandOver::class)]
#[UsesClass(HandedOverTask::class)]
#[UsesClass(OutcomeCause::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(ChangeAddress::class)]
final class UnfinishedHandOversTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/9';

    private InMemoryLedger $ledger;

    public function testAnItemWithoutItsCompletionIsUnfinished(): void
    {
        $this->itemOf($this->task());

        self::assertEquals([$this->task()], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    public function testAnItemWithItsCompletionIsFinished(): void
    {
        $this->itemOf($this->task());
        $this->recorded(new LedgerEvent(LedgerEventKind::HandOverCompleted, '{}', $this->task()->key()));

        self::assertSame([], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    public function testTwoItemsOfOneHandOverAreOneUnfinishedHandOver(): void
    {
        $this->itemOf($this->task());
        $this->itemOf($this->task());

        self::assertCount(1, $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    public function testAnItemOfAnotherPullRequestOrProjectIsNotThisRequests(): void
    {
        $this->itemOf($this->task());

        self::assertSame([], $this->unfinished()->ofPullRequest('acme/widgets', 90));
        self::assertSame([], $this->unfinished()->ofPullRequest('acme', 9));
    }

    public function testAnItemWhoseFieldsDoNotMakeItsSubjectIsSkipped(): void
    {
        $this->itemOf($this->task(), 'task-hand-over-other');

        self::assertSame([], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    public function testAnItemWithoutAnIssueNumberIsSkipped(): void
    {
        $payload = json_encode(['project' => 'acme/widgets', 'task' => 'seven', 'cause' => 'review_cycles', 'change' => self::PULL, 'head' => 'a1'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->recorded(new LedgerEvent(LedgerEventKind::TaskHandedOver, $payload, $this->task()->key()));

        self::assertSame([], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    public function testAnUnfinishedHandOverIsRebuiltWithTheBuildStepItsItemNamed(): void
    {
        $task = new HandedOverTask('acme/widgets', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', 'step-9');
        $this->itemOf($task);

        self::assertSame(['step-9'], array_map(static fn (HandedOverTask $unfinished): ?string => $unfinished->buildStep, $this->unfinished()->ofPullRequest('acme/widgets', 9)));
    }

    // The reviewers' probe, because a row written under the head-based key before items named their build step must still be finished.
    public function testAnItemWrittenBeforeItemsNamedTheirBuildStepIsUnfinishedUnderItsOldKey(): void
    {
        $old = new HandedOverTask('acme/widgets', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', null);
        $payload = json_encode(['project' => 'acme/widgets', 'task' => '7', 'cause' => 'review_cycles', 'change' => self::PULL, 'head' => 'a1'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->recorded(new LedgerEvent(LedgerEventKind::TaskHandedOver, $payload, $old->key()));

        self::assertEquals([$old], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    // Because the build step took its item away, and finishing it would label an issue Intakt builds again.
    public function testAnItemFollowedByABuildStepOfItsTaskIsNoLongerUnfinished(): void
    {
        $this->itemOf($this->task());
        $this->recorded(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"acme/widgets","task":"7","step":"push"}'));

        self::assertSame([], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    public function testASecondItemOfTheTaskWithoutABuildStepBetweenIsNotItsCurrentHandOver(): void
    {
        $this->itemOf($this->task());
        $this->recorded(new LedgerEvent(LedgerEventKind::HandOverCompleted, '{}', $this->task()->key()));
        $this->itemOf(new HandedOverTask('acme/widgets', 7, OutcomeCause::ReviewCycles, self::PULL, 'b2', 'step-2'));

        self::assertSame([], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    // The reviewers' probe (F2), because the later row of the same build completed, so the hand-over is finished whatever the earlier row lacks.
    public function testALegacyItemIsFinishedWhenALaterItemOfTheSameBuildCompleted(): void
    {
        $this->recorded(new LedgerEvent(LedgerEventKind::BuildStepEnded, '{"project":"acme/widgets","task":"7","step":"push"}'));
        $this->itemOf(new HandedOverTask('acme/widgets', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', null));
        $b2 = new HandedOverTask('acme/widgets', 7, OutcomeCause::ReviewCycles, self::PULL, 'b2', null);
        $this->itemOf($b2);
        $this->recorded(new LedgerEvent(LedgerEventKind::HandOverCompleted, '{}', $b2->key()));

        self::assertSame([], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    public function testAnItemWithAnUnknownCauseIsSkipped(): void
    {
        $payload = json_encode(['project' => 'acme/widgets', 'task' => '7', 'cause' => 'tired', 'change' => self::PULL, 'head' => 'a1'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->recorded(new LedgerEvent(LedgerEventKind::TaskHandedOver, $payload, $this->task()->key()));

        self::assertSame([], $this->unfinished()->ofPullRequest('acme/widgets', 9));
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
    }

    private function task(): HandedOverTask
    {
        return new HandedOverTask('acme/widgets', 7, OutcomeCause::ReviewCycles, self::PULL, 'a1', 'step-1');
    }

    // Shaped as HandOverTask writes the item, with a project holding a slash, because the read must find it under the same encoding.
    private function itemOf(HandedOverTask $task, ?string $subject = null): void
    {
        $payload = json_encode(['project' => $task->project, 'task' => (string) $task->task, 'cause' => $task->cause->value, 'change' => $task->change, 'head' => $task->head, 'build_step' => $task->buildStep], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->recorded(new LedgerEvent(LedgerEventKind::TaskHandedOver, $payload, $subject ?? $task->key()));
    }

    private function recorded(LedgerEvent $event): void
    {
        self::assertTrue($this->ledger->append($event)->succeeded());
    }

    private function unfinished(): UnfinishedHandOvers
    {
        return new UnfinishedHandOvers($this->ledger, new CurrentHandOver($this->ledger));
    }
}
