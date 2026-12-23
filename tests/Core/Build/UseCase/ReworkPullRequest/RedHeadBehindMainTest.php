<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Build\Contract\FailedCheck;
use Intakt\Core\Build\UseCase\ReworkPullRequest\MainHead;
use Intakt\Core\Build\UseCase\ReworkPullRequest\RedHeadBehindMain;
use Intakt\Core\Lanes\Contract\HoldsBaseAt;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[CoversClass(RedHeadBehindMain::class)]
#[CoversClass(MainHead::class)]
#[UsesClass(FailedCheck::class)]
#[UsesClass(HoldsBaseAt::class)]
final class RedHeadBehindMainTest extends TestCase
{
    private const string CHANGE = 'https://github.com/acme/widgets/pull/10';
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string OLDER_HEAD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string MAIN = 'cccccccccccccccccccccccccccccccccccccccc';

    private InMemoryLedger $ledger;

    private ?string $main = self::MAIN;

    private bool $mainRead = false;

    /** @var list<HoldsBaseAt> */
    private array $asked = [];

    public function testARedHeadWhoseOwnCheckPassedAndThatLacksCurrentMainMergesMain(): void
    {
        $this->pushedAfterAPassedCheck();

        self::assertTrue($this->mergesMain(holdsMain: false));
        self::assertEquals([new HoldsBaseAt(new ChangeSource('/clones/acme', 'main'), new ChangeId(self::CHANGE), new CommitId(self::HEAD), new CommitId(self::MAIN))], $this->asked);
    }

    public function testARedHeadThatHoldsCurrentMainDoesNotMergeMain(): void
    {
        $this->pushedAfterAPassedCheck();

        self::assertFalse($this->mergesMain(holdsMain: true));
    }

    public function testAHeadWithoutAFailedCheckDoesNotMergeMainAndMainIsNotRead(): void
    {
        $this->pushedAfterAPassedCheck();

        self::assertFalse($this->rule($this->answering(false))->mergesMainFirst('acme', $this->change(), []));
        self::assertFalse($this->mainRead);
    }

    /**
     * @param list<array<string, string>> $steps
     */
    #[DataProvider('stepsWithoutAPassedCheckOfTheHead')]
    public function testARedHeadWithoutItsOwnPassedCheckDoesNotMergeMainAndMainIsNotRead(array $steps): void
    {
        array_map($this->stepEnded(...), $steps);

        self::assertFalse($this->mergesMain(holdsMain: false));
        self::assertFalse($this->mainRead);
    }

    /**
     * @return iterable<string, array{list<array<string, string>>}>
     */
    public static function stepsWithoutAPassedCheckOfTheHead(): iterable
    {
        $check = ['project' => 'acme', 'run' => 'run-1', 'step' => 'pre_push_check', 'outcome' => 'passed'];
        $push = ['project' => 'acme', 'run' => 'run-1', 'step' => 'push', 'outcome' => 'passed', 'head' => self::HEAD];

        yield 'no build step at all' => [[]];
        yield 'a push of an older head' => [[$check, ['head' => self::OLDER_HEAD] + $push]];
        yield 'a push of another project' => [[['project' => 'other'] + $check, ['project' => 'other'] + $push]];
        yield 'a failed push' => [[$check, ['outcome' => 'failed'] + $push]];
        yield 'a push whose run recorded no check' => [[$push]];
        yield 'a push whose run failed its check' => [[['outcome' => 'failed'] + $check, $push]];
        yield 'a passed check of another run' => [[['run' => 'run-2'] + $check, $push]];
        yield 'a passed check of another project under the same run' => [[['project' => 'other'] + $check, $push]];
    }

    public function testAProjectWithoutAMainDoesNotMergeMain(): void
    {
        $this->pushedAfterAPassedCheck();
        $this->main = null;

        self::assertFalse($this->mergesMain(holdsMain: false));
        self::assertSame([], $this->asked);
    }

    public function testACloneThatCannotBeReadFailsWithItsReason(): void
    {
        $this->pushedAfterAPassedCheck();
        $failing = static fn (HoldsBaseAt $query): Envelope => throw new HandlerFailedException(new Envelope($query), [new ForgeReadFailed('The base could not be brought current.')]);

        $this->expectExceptionObject(new ForgeReadFailed('Whether the head holds current main could not be read: The base could not be brought current.'));

        $this->rule($failing)->mergesMainFirst('acme', $this->change(), [new FailedCheck('ci')]);
    }

    public function testAMissingAnswerFailsInsteadOfCountingAsBehind(): void
    {
        $this->pushedAfterAPassedCheck();

        $this->expectException(ForgeReadFailed::class);

        $this->rule(static fn (HoldsBaseAt $query): Envelope => new Envelope($query))->mergesMainFirst('acme', $this->change(), [new FailedCheck('ci')]);
    }

    public function testAProjectWithoutAWatchedCloneFailsInsteadOfCountingAsCurrent(): void
    {
        $this->pushedAfterAPassedCheck();

        $this->expectException(ForgeReadFailed::class);

        new RedHeadBehindMain($this->ledger, $this->mainHead(), $this->bus($this->answering(false)), [])->mergesMainFirst('acme', $this->change(), [new FailedCheck('ci')]);
    }

    protected function setUp(): void
    {
        $this->ledger = new InMemoryLedger();
    }

    // Shaped as BuildRun records the two steps of one run, because only that pair says the pushed head is the checked one.
    private function pushedAfterAPassedCheck(): void
    {
        $this->stepEnded(['project' => 'acme', 'run' => 'run-1', 'step' => 'pre_push_check', 'outcome' => 'passed']);
        $this->stepEnded(['project' => 'acme', 'run' => 'run-1', 'step' => 'push', 'outcome' => 'passed', 'head' => self::HEAD]);
    }

    /**
     * @param array<string, string> $step
     */
    private function stepEnded(array $step): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, json_encode($step, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function mergesMain(bool $holdsMain): bool
    {
        return $this->rule($this->answering($holdsMain))->mergesMainFirst('acme', $this->change(), [new FailedCheck('ci')]);
    }

    /**
     * @return Closure(HoldsBaseAt): Envelope
     */
    private function answering(bool $holdsMain): Closure
    {
        return function (HoldsBaseAt $query) use ($holdsMain): Envelope {
            $this->asked[] = $query;

            return new Envelope($query, [new HandledStamp($holdsMain, 'handler')]);
        };
    }

    /**
     * @param Closure(HoldsBaseAt): Envelope $answer
     */
    private function rule(Closure $answer): RedHeadBehindMain
    {
        return new RedHeadBehindMain($this->ledger, $this->mainHead(), $this->bus($answer), ['acme' => ['repository' => '/clones/acme', 'base' => 'release']]);
    }

    private function mainHead(): MainHead
    {
        $branches = self::createStub(ForgeBranches::class);
        $branches->method('branches')->willReturnCallback(function (): array {
            $this->mainRead = true;

            return null === $this->main ? [] : [new ForgeBranch('main', new CommitId($this->main), true, true, false)];
        });
        $forge = self::createStub(ProjectForgeBranches::class);
        $forge->method('of')->willReturn($branches);

        return new MainHead([$forge]);
    }

    /**
     * @param Closure(HoldsBaseAt): Envelope $answer
     */
    private function bus(Closure $answer): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback($answer);

        return $bus;
    }

    private function change(): OpenChange
    {
        return new OpenChange(new ChangeId(self::CHANGE), new CommitId(self::HEAD), new DateTimeImmutable('2026-12-01T10:00:00Z'));
    }
}
