<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\UseCase\SizePushedHead;

use Intakt\Core\Lanes\Contract\HoldsBaseAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead\HoldsBaseAtHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[CoversClass(HoldsBaseAtHandler::class)]
#[CoversClass(LocalGitForge::class)]
final class HoldsBaseAtHandlerTest extends KernelTestCase
{
    private TemporaryRepository $repository;

    private string $first;

    private string $head;

    public function testAHeadOnTheBasesTipHoldsTheBase(): void
    {
        self::assertTrue($this->holdsBase($this->first));
    }

    public function testAHeadThatHoldsTheNamedCommitButNotTheBaseTheCloneReadsDoesNotHoldTheBase(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('later.php', "later\n");

        self::assertFalse($this->holdsBase($this->first));
    }

    public function testANamedCommitOutsideTheHeadDoesNotCountAsHeldThoughTheClonesBaseIs(): void
    {
        $this->repository->checkoutNewBranch('elsewhere');
        $elsewhere = $this->repository->commitFile('elsewhere.php', "elsewhere\n");

        self::assertFalse($this->holdsBase($elsewhere));
    }

    public function testANamedCommitTheCloneLacksDoesNotCountAsHeld(): void
    {
        self::assertFalse($this->holdsBase(str_repeat('e', 40)));
    }

    public function testAHeadThatHoldsTheBaseAndAnOlderNamedCommitHoldsTheBase(): void
    {
        $this->repository->checkout('main');
        $this->repository->resetTo($this->head);

        self::assertTrue($this->holdsBase($this->first));
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->first = $this->repository->commitFile('README.md', "base\n");
        $this->repository->checkoutNewBranch('feature');
        $this->head = $this->repository->commitFile('x.php', "a line\n");
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
        parent::tearDown();
    }

    private function holdsBase(string $named): mixed
    {
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus->dispatch(new HoldsBaseAt(new ChangeSource($this->repository->path, 'main'), new ChangeId('feature'), new CommitId($this->head), new CommitId($named)))->last(HandledStamp::class)?->getResult();
    }
}
