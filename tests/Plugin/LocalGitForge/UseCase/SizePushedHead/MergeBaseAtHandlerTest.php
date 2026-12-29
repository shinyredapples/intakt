<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\UseCase\SizePushedHead;

use Intakt\Core\Lanes\Contract\MergeBaseAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead\MergeBaseAtHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[CoversClass(MergeBaseAtHandler::class)]
final class MergeBaseAtHandlerTest extends KernelTestCase
{
    public function testTheQueryBusAnswersTheCommitTheHeadBranchesOffTheBaseAsItStandsNow(): void
    {
        $repository = new TemporaryRepository();
        $first = $repository->commitFile('README.md', "base\n");
        $repository->checkoutNewBranch('feature');
        $between = $repository->commitFile('x.php', "first line\n");
        $head = $repository->commitFile('x.php', "second line\n");
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $answer = static fn (): mixed => $bus->dispatch(new MergeBaseAt(new ChangeSource($repository->path, 'main'), new ChangeId('feature'), new CommitId($head)))->last(HandledStamp::class)?->getResult();

        $before = $answer();
        $repository->checkout('main');
        $repository->resetTo($between);

        self::assertEquals([new CommitId($first), new CommitId($between)], [$before, $answer()]);
    }
}
