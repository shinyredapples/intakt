<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\UseCase\SizePushedHead;

use Intakt\Core\Lanes\Contract\WholeChangeAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead\WholeChangeAtHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[CoversClass(WholeChangeAtHandler::class)]
final class WholeChangeAtHandlerTest extends KernelTestCase
{
    public function testTheQueryBusAnswersTheWholeChangeOfTheAskedCommitAndNotOfTheBranchsNewerHead(): void
    {
        $repository = new TemporaryRepository();
        $repository->commitFile('README.md', "base\n");
        $repository->checkoutNewBranch('feature');
        $asked = $repository->commitFile('src/First.php', "first line\n");
        $repository->commitFile('src/Second.php', "pushed later\n");
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $change = $bus->dispatch(new WholeChangeAt(new ChangeSource($repository->path, 'main'), new ChangeId('feature'), new CommitId($asked)))->last(HandledStamp::class)?->getResult();

        self::assertInstanceOf(Change::class, $change);
        self::assertSame([$asked, true, false], [$change->commits->head->hash, str_contains($change->diff->patch, '+first line'), str_contains($change->diff->patch, 'pushed later')]);
    }
}
