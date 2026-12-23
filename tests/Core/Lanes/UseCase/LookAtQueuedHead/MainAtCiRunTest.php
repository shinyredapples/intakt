<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\HeldBaseWhen;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MainAtCiRun;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Uid\Uuid;

#[CoversClass(MainAtCiRun::class)]
#[CoversClass(HeldBaseWhen::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(ForgeBranch::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(ChangeSource::class)]
final class MainAtCiRunTest extends TestCase
{
    private const string CHANGE = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string MAIN = '2222222222222222222222222222222222222222';
    private const array CLONES = ['widgets' => ['repository' => '/clones/widgets', 'base' => 'release']];

    /** @var list<HeldBaseWhen> */
    private array $asked = [];

    /**
     * @return iterable<string, array{bool}>
     */
    public static function answers(): iterable
    {
        yield 'the head held main' => [true];
        yield 'the head was behind main' => [false];
    }

    #[DataProvider('answers')]
    public function testTheCloneIsAskedAboutTheForgesMainWhenTheFirstFailedRunStarted(bool $held): void
    {
        $main = new MainAtCiRun([$this->forge()], $this->bus($this->answering($held)), self::CLONES);

        self::assertSame($held, $main->wasHeldBy($this->red(), $this->failedCi()));
        self::assertEquals([new HeldBaseWhen(new ChangeSource('/clones/widgets', 'main'), new ChangeId(self::CHANGE), new CommitId(self::HEAD), new CommitId(self::MAIN), new DateTimeImmutable('2026-12-01T09:10:00Z'))], $this->asked);
    }

    public function testAProjectWithoutAMainAsksNoCloneAndItsHeadCountsAsHoldingIt(): void
    {
        self::assertTrue(NoMainToHold::create()->wasHeldBy($this->red(), $this->failedCi()));
    }

    public function testACloneThatCannotBeReadFailsTheReadWithItsReason(): void
    {
        $failing = static fn (HeldBaseWhen $query): Envelope => throw new HandlerFailedException(new Envelope($query), [new ForgeReadFailed('The base could not be brought current.')]);

        $this->expectExceptionObject(new ForgeReadFailed('Whether the red head held main when its CI ran could not be read: The base could not be brought current.'));

        new MainAtCiRun([$this->forge()], $this->bus($failing), self::CLONES)->wasHeldBy($this->red(), $this->failedCi());
    }

    public function testACloneThatGivesNoAnswerFailsTheRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('Whether the red head held main when its CI ran could not be read: the clone gave no answer.'));

        new MainAtCiRun([$this->forge()], $this->bus(static fn (HeldBaseWhen $query): Envelope => new Envelope($query)), self::CLONES)->wasHeldBy($this->red(), $this->failedCi());
    }

    public function testAProjectWithoutAWatchedCloneFailsTheRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('Whether the red head held main when its CI ran could not be read: project "widgets" has no watched clone.'));

        new MainAtCiRun([$this->forge()], $this->bus($this->answering(true)), [])->wasHeldBy($this->red(), $this->failedCi());
    }

    private function forge(): ProjectForgeBranches
    {
        $branches = self::createStub(ForgeBranches::class);
        $branches->method('branches')->willReturn([new ForgeBranch('main', new CommitId(self::MAIN), true, true, false)]);
        $forge = self::createStub(ProjectForgeBranches::class);
        $forge->method('of')->willReturn($branches);

        return $forge;
    }

    /**
     * @return Closure(HeldBaseWhen): Envelope
     */
    private function answering(bool $held): Closure
    {
        return function (HeldBaseWhen $query) use ($held): Envelope {
            $this->asked[] = $query;

            return new Envelope($query, [new HandledStamp($held, 'handler')]);
        };
    }

    /**
     * @param Closure(HeldBaseWhen): Envelope $answer
     */
    private function bus(Closure $answer): MessageBusInterface
    {
        $bus = self::createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback($answer);

        return $bus;
    }

    private function red(): ReviewLaneHead
    {
        return new ReviewLaneHead(Uuid::v7(), 'widgets', self::CHANGE, self::HEAD, new DateTimeImmutable('2026-12-01T09:30:00Z'), null, null, 1, null);
    }

    private function failedCi(): CiState
    {
        return new CiState(new CommitId(self::HEAD), [
            $this->ciRun('late', CiRunState::Failed, '09:20'),
            $this->ciRun('early', CiRunState::Failed, '09:10'),
            $this->ciRun('green', CiRunState::Succeeded, '09:00'),
        ]);
    }

    private function ciRun(string $workflow, CiRunState $state, string $startedAt): CiRun
    {
        return new CiRun(new CiRunOrigin($workflow, 'pull_request', new ChangeId(self::CHANGE)), $state, new DateTimeImmutable('2026-12-01T00:00:00Z')->modify($startedAt));
    }
}
