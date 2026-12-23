<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\UseCase\SizePushedHead;

use DateTimeImmutable;
use Intakt\Core\Lanes\Contract\HeldBaseWhen;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead\HeldBaseWhenHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[CoversClass(HeldBaseWhenHandler::class)]
#[CoversClass(HeldBaseWhen::class)]
#[CoversClass(LocalGitForge::class)]
final class HeldBaseWhenHandlerTest extends KernelTestCase
{
    private TemporaryRepository $repository;

    private string $head;

    private string $main;

    public function testAHeadThatHeldTheBaseWhenTheRunStartedHeldItThoughTheBaseMovedAfter(): void
    {
        $this->mainMovesAt('09:30');

        self::assertTrue($this->heldBaseAt('09:29'));
    }

    public function testAHeadThatLacksACommitTheBaseGotBeforeTheRunDidNotHoldIt(): void
    {
        $this->mainMovesAt('09:30');

        self::assertFalse($this->heldBaseAt('09:31'));
    }

    public function testACommitTheBaseGotInTheSecondTheRunStartedCounts(): void
    {
        $this->mainMovesAt('09:30');

        self::assertFalse($this->heldBaseAt('09:30'));
    }

    // The merged branch's commit is older than the run, but the base got it only with the merge, which is newer.
    public function testAnOlderCommitMergedIntoTheBaseAfterTheRunIsNotTakenForTheBaseOfThatTime(): void
    {
        $this->repository->checkout('main');
        $this->repository->checkoutNewBranch('other');
        $this->repository->commitFileAt($this->at('09:10'), 'other.php', "other\n");
        $this->repository->checkout('main');
        $this->main = $this->repository->merge('other');

        self::assertTrue($this->heldBaseAt('09:20'));
    }

    public function testARunOlderThanEveryCommitOfTheBaseFoundNothingTheHeadCouldLack(): void
    {
        $this->mainMovesAt('09:30');

        self::assertTrue($this->heldBaseAt('08:00'));
    }

    public function testANamedCommitTheCloneLacksFailsTheReadBecauseTheCloneMissesPartOfTheBase(): void
    {
        $this->main = str_repeat('e', 40);

        try {
            $this->heldBaseAt('09:30');
            self::fail('A clone behind the forge must not answer.');
        } catch (HandlerFailedException $failed) {
            $cause = array_first($failed->getWrappedExceptions());
            self::assertInstanceOf(ForgeReadFailed::class, $cause);
            self::assertSame('The base commit '.$this->main.' the forge names is not in the local repository yet.', $cause->getMessage());
        }
    }

    public function testACommitOnlyTheForgesNamedBaseHadBeforeTheRunCounts(): void
    {
        $this->repository->checkout('main');
        $this->repository->checkoutNewBranch('fetched-apart');
        $this->main = $this->repository->commitFileAt($this->at('09:30'), 'later.php', "later\n");

        self::assertFalse($this->heldBaseAt('09:31'));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->main = $this->repository->commitFileAt($this->at('09:00'), 'README.md', "base\n");
        $this->repository->checkoutNewBranch('feature');
        $this->head = $this->repository->commitFileAt($this->at('09:05'), 'x.php', "a line\n");
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
        parent::tearDown();
    }

    private function mainMovesAt(string $time): void
    {
        $this->repository->checkout('main');
        $this->main = $this->repository->commitFileAt($this->at($time), 'later.php', "later\n");
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-02T'.$time.':00Z');
    }

    private function heldBaseAt(string $time): mixed
    {
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus->dispatch(new HeldBaseWhen(new ChangeSource($this->repository->path, 'main'), new ChangeId('feature'), new CommitId($this->head), new CommitId($this->main), $this->at($time)))->last(HandledStamp::class)?->getResult();
    }
}
