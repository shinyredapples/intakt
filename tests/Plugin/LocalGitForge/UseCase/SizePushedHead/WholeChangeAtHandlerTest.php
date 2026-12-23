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

    public function testAChangedPageUnderDocsComesWholeOnceAndEveryOtherFileWithAFewLinesAroundItsEdit(): void
    {
        $repository = new TemporaryRepository();
        $body = str_repeat("steady\n", 20);
        $repository->commitFile('docs/My é page.md', "# Heading far above\n".$body."old\n");
        $repository->commitFile('docs/untouched.md', "# Untouched\n");
        $repository->commitFile('src/First.php', "// top of the class\n".$body."old\n");
        $repository->checkoutNewBranch('feature');
        $repository->commitFile('docs/My é page.md', "# Heading far above\n".$body."new\n");
        $asked = $repository->commitFile('src/First.php', "// top of the class\n".$body."new\n");
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $change = $bus->dispatch(new WholeChangeAt(new ChangeSource($repository->path, 'main'), new ChangeId('feature'), new CommitId($asked)))->last(HandledStamp::class)?->getResult();

        self::assertInstanceOf(Change::class, $change);
        self::assertSame(
            [2, 1, 0, 0],
            array_map(static fn (string $text): int => substr_count($change->diff->patch, $text), ['diff --git ', "\n # Heading far above\n", 'top of the class', 'Untouched']),
        );
    }
}
