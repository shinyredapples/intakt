<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\LimitOwnerWaits;

use Closure;
use Intakt\Core\Build\UseCase\ReworkPullRequest\TaskOfChange;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Review\Domain\OwnerWaitLines;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\BuildsBeforeTheOwner;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\PrioritizedTasks;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Always about the next build of task 7 of alpha, with a held push of another project in the last place.
#[Group('persistence')]
#[CoversClass(BuildsBeforeTheOwner::class)]
#[CoversClass(OwnerPlaces::class)]
#[CoversClass(OwnerWaitLines::class)]
#[CoversClass(TaskOfChange::class)]
final class BuildsBeforeTheOwnerOnSqliteTest extends KernelTestCase
{
    private RoundFixture $fixture;

    private PrioritizedTasks $tasks;

    private HeldPushWaits $waits;

    private int $cap = 1;

    /**
     * @return iterable<string, array{Closure(self): void, ?string}>
     */
    public static function records(): iterable
    {
        yield 'its pull request was asked about' => [static function (self $test): void {
            $test->opened(4, 7);
            $test->askedAt(4, 'a');
        }, 'a'];
        yield 'its pull request showed a decision, before the question went out' => [static function (self $test): void {
            $test->opened(4, 7);
            $test->shownAt(4, 'a', ['protected_paths:x']);
        }, 'a'];
        yield 'its pull request was asked about under another spelling of its address' => [static function (self $test): void {
            $test->opened(4, 7);
            $test->line(LedgerEventKind::OwnerAsked, ['project' => 'alpha', 'change' => 'https://github.com/Acme/Widgets/pull/4/', 'head' => self::commit('a')]);
        }, 'a'];
        yield 'its push waits for the owner' => [static fn (self $test) => $test->waits->begin(self::push('c')), 'c'];
        yield 'its push stands in the owner\'s queue' => [static fn (self $test): bool => $test->places()->take(self::push('c')), 'c'];
        yield 'its push was replaced by a revised one' => [static function (self $test): void {
            $test->waits->begin(self::push('c'));
            $test->waits->begin(self::push('d'));
            $test->pushEnded('c');
        }, 'd'];
        yield 'nothing' => [static fn (): null => null, null];
        yield 'a later head of its pull request needs the owner no more' => [static function (self $test): void {
            $test->opened(4, 7);
            $test->shownAt(4, 'a', ['protected_paths:x']);
            $test->askedAt(4, 'a');
            $test->shownAt(4, 'b', []);
        }, null];
        yield 'the owner answered its push, so its next build is the rework' => [static function (self $test): void {
            $test->waits->begin(self::push('c'));
            $test->waits->end(self::push('c'));
        }, null];
        yield 'the owner answered the push that followed a closed pull request' => [static function (self $test): void {
            $test->opened(4, 7);
            $test->askedAt(4, 'a');
            $test->waits->begin(self::push('c'));
            $test->waits->end(self::push('c'));
        }, null];
        yield 'its push left the queue' => [static function (self $test): void {
            $test->places()->take(self::push('c'));
            $test->places()->leaveQueue(self::push('c'));
        }, null];
        yield 'the pull request of another task was asked about' => [static function (self $test): void {
            $test->opened(4, 8);
            $test->askedAt(4, 'a');
        }, null];
        yield 'a task of the same number in another project needs the owner' => [static function (self $test): void {
            $test->opened(4, 7, 'beta');
            $test->askedAt(4, 'a', 'beta');
            $test->waits->begin(new HeldPush('beta', 7, self::commit('c')));
        }, null];
        yield 'its pull request step failed and the pull request is another task\'s' => [static function (self $test): void {
            $test->opened(4, 7, outcome: 'failed');
            $test->askedAt(4, 'a');
        }, null];
    }

    /**
     * @param Closure(self): void $record
     */
    #[DataProvider('records')]
    public function testAtTheCapOnlyATaskWhoseNewestRecordNeedsTheOwnerIsDeferred(Closure $record, ?string $commit): void
    {
        $this->waitsElsewhere(90);
        $record($this);

        self::assertSame(null === $commit ? null : self::commit($commit), $this->builds()->commitThatDefers('alpha', 7));
    }

    public function testATaskThatNeedsTheOwnerIsDeferredFromTheConfiguredCapOnAndReservesNothing(): void
    {
        $this->cap = 2;
        $this->opened(4, 7);
        $this->askedAt(4, 'a');
        $this->waitsElsewhere(90);
        $below = $this->builds()->commitThatDefers('alpha', 7);
        $this->waitsElsewhere(91);
        $lines = $this->countOfPlaceLines();

        self::assertSame([null, self::commit('a')], [$below, $this->builds()->commitThatDefers('alpha', 7)]);
        self::assertSame($lines, $this->countOfPlaceLines());
    }

    public function testADeferredTaskMayBeBuiltOnceAPlaceFreesThatNoQueuedRequestWaitsFor(): void
    {
        $this->opened(4, 7);
        $this->askedAt(4, 'a');
        $first = $this->waitsElsewhere(90);
        $queued = new HeldPush('beta', 91, self::commit('e'));
        $answers = [$this->places()->take($queued), $this->builds()->commitThatDefers('alpha', 7)];

        $this->waits->end($first);
        $answers[] = $this->builds()->commitThatDefers('alpha', 7);
        $this->places()->leaveQueue($queued);
        $answers[] = $this->builds()->commitThatDefers('alpha', 7);

        self::assertSame([false, self::commit('a'), self::commit('a'), null], $answers);
    }

    // No request comes to clear it away, because the deferred build is the only work left.
    public function testAPlaceAndAQueuedTurnOfEndedTasksHoldNoBuildBack(): void
    {
        $this->opened(4, 7);
        $this->askedAt(4, 'a');
        $this->waitsElsewhere(90);
        self::assertFalse($this->places()->take(new HeldPush('beta', 91, self::commit('e'))));
        $this->tasks->ended = ['beta 90', 'beta 91'];

        self::assertNull($this->builds()->commitThatDefers('alpha', 7));
    }

    public function testATaskStaysDeferredWhileTheLedgerRefusesToEndTheWaitOfAnEndedTask(): void
    {
        $this->opened(4, 7);
        $this->askedAt(4, 'a');
        $this->waitsElsewhere(90);
        $this->tasks->ended = ['beta 90'];
        $ledger = new KindRefusingLedger($this->fixture->ledger());
        $ledger->refused = LedgerEventKind::PushApprovalEnded;

        self::assertSame([self::commit('a'), null], [$this->builds($ledger)->commitThatDefers('alpha', 7), $this->builds()->commitThatDefers('alpha', 7)]);
    }

    public function testAnEarlyQuestionAloneTakesNoPlaceFromABuild(): void
    {
        $this->opened(4, 7);
        $this->shownAt(4, 'a', ['protected_paths:x']);
        $this->line(LedgerEventKind::OwnerAsked, ['project' => 'alpha', 'change' => self::address(4), 'head' => self::commit('a'), 'decision' => 'protected_paths:x']);

        self::assertNull($this->builds()->commitThatDefers('alpha', 7));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]));
        $this->tasks = new PrioritizedTasks();
        $this->waits = new HeldPushWaits($this->fixture->ledger());
    }

    private function builds(?Ledger $ledger = null): BuildsBeforeTheOwner
    {
        return new BuildsBeforeTheOwner($this->fixture->ledger(), new TaskOfChange($this->fixture->ledger(), self::createStub(IssueReads::class)), $this->places($ledger));
    }

    private function places(?Ledger $ledger = null): OwnerPlaces
    {
        return new OwnerPlaces($ledger ?? $this->fixture->ledger(), new LockFactory(new InMemoryStore()), $this->fixture->headsBeforeTheOwner(), $this->fixture->pushesBeforeTheOwner($this->tasks, $ledger), $this->tasks, $this->tasks, $this->cap);
    }

    private function waitsElsewhere(int $issue): HeldPush
    {
        $push = new HeldPush('beta', $issue, self::commit('f'));
        $this->waits->begin($push);

        return $push;
    }

    private function opened(int $number, int $task, string $project = 'alpha', string $outcome = 'passed'): void
    {
        $this->line(LedgerEventKind::BuildStepEnded, ['project' => $project, 'task' => (string) $task, 'step' => 'pull_request', 'outcome' => $outcome, 'change' => self::address($number)]);
    }

    private function askedAt(int $number, string $commit, string $project = 'alpha'): void
    {
        $this->line(LedgerEventKind::OwnerAsked, ['project' => $project, 'change' => self::address($number), 'head' => self::commit($commit), 'round' => 'round-1', 'cause' => 'protected_paths']);
    }

    /**
     * @param list<string> $decisions
     */
    private function shownAt(int $number, string $commit, array $decisions): void
    {
        $this->line(LedgerEventKind::OwnerDecisionsShown, ['project' => 'alpha', 'change' => self::address($number), 'head' => self::commit($commit), 'decisions' => array_map(static fn (string $decision): array => ['decision' => $decision], $decisions)]);
    }

    private function pushEnded(string $commit): void
    {
        $this->line(LedgerEventKind::PushApprovalEnded, ['project' => 'alpha', 'issue' => 7, 'head' => self::commit($commit)]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function line(LedgerEventKind $kind, array $fields): void
    {
        self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)))->succeeded());
    }

    private function countOfPlaceLines(): int
    {
        return iterator_count($this->fixture->ledger()->readOfKinds(...OwnerWaitLines::KINDS));
    }

    private static function push(string $commit): HeldPush
    {
        return new HeldPush('alpha', 7, self::commit($commit));
    }

    private static function address(int $number): string
    {
        return 'https://github.com/acme/widgets/pull/'.$number;
    }

    private static function commit(string $letter): string
    {
        return str_repeat($letter, 40);
    }
}
