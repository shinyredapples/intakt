<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\UseCase\SizePushedHead;

use Intakt\Core\Lanes\Contract\WholeChange;
use Intakt\Core\Lanes\Contract\WholeChangeAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\UseCase\SizePushedHead\WholeChangeAtHandler;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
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

        $whole = $bus->dispatch(new WholeChangeAt(new ChangeSource($repository->path, 'main'), new ChangeId('feature'), new CommitId($asked)))->last(HandledStamp::class)?->getResult();

        self::assertInstanceOf(WholeChange::class, $whole);
        $change = $whole->change;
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

        $whole = $bus->dispatch(new WholeChangeAt(new ChangeSource($repository->path, 'main'), new ChangeId('feature'), new CommitId($asked)))->last(HandledStamp::class)?->getResult();

        self::assertInstanceOf(WholeChange::class, $whole);
        $change = $whole->change;
        self::assertSame(
            [2, 1, 0, 0],
            array_map(static fn (string $text): int => substr_count($change->diff->patch, $text), ['diff --git ', "\n # Heading far above\n", 'top of the class', 'Untouched']),
        );
    }

    public function testWhatMainAddedUnderDocsComesFromTheFirstPlaceTheBranchLeftItUpToTheMergeBaseOnly(): void
    {
        $repository = new TemporaryRepository();
        $repository->commitFile('docs/page.md', "before the branch\n");
        $repository->checkoutNewBranch('feature');
        $unmerged = $merged = $repository->commitFile('src/First.php', "first\n");
        foreach (['first merge', 'second merge'] as $line) {
            $repository->checkout('main');
            $repository->commitFile('docs/'.str_replace(' ', '-', $line).'.md', $line."\n");
            $repository->commitFile('src/Main.php', $line." of code\n");
            $repository->checkout('feature');
            $merged = $repository->merge('main');
        }
        $repository->checkout('main');
        $repository->commitFile('docs/page.md', "never merged\n");

        $added = array_filter(explode("\n", $this->wholeChange($repository, $merged)->mainsDocsPatch), static fn (string $line): bool => str_starts_with($line, '+') && !str_starts_with($line, '+++ '));
        self::assertSame(['', ['+first merge', '+second merge']], [$this->wholeChange($repository, $unmerged)->mainsDocsPatch, array_values($added)]);
    }

    public function testAHeadMainAlreadyHoldsHasAnEmptyChangeAndNothingCarried(): void
    {
        $repository = new TemporaryRepository();
        $head = $repository->commitFile('docs/page.md', "on main\n");
        $repository->commitFile('docs/page.md', "main goes on\n");

        $whole = $this->wholeChange($repository, $head);

        self::assertSame(['', ''], [$whole->change->diff->patch, $whole->mainsDocsPatch]);
    }

    public function testAFailedReadOfWhatMainAddedFailsTheWholeRead(): void
    {
        $repository = new TemporaryRepository();
        $repository->commitFile('docs/page.md', "before the branch\n");
        $onlyMainsPatchReadsIt = $repository->objectAt('main:docs/page.md');
        $repository->checkoutNewBranch('feature');
        $repository->commitFile('src/First.php', "first\n");
        $repository->checkout('main');
        $repository->commitFile('docs/page.md', "edited on main\n");
        $repository->checkout('feature');
        $head = $repository->merge('main');
        $repository->removeObject($onlyMainsPatchReadsIt);

        try {
            $this->wholeChange($repository, $head);
            self::fail('A change without what main added was read.');
        } catch (HandlerFailedException $failed) {
            $cause = array_first($failed->getWrappedExceptions());
            self::assertInstanceOf(ForgeReadFailed::class, $cause);
            self::assertStringContainsString('to '.$head, $cause->getMessage());
        }
    }

    private function wholeChange(TemporaryRepository $repository, string $head): WholeChange
    {
        $bus = self::getContainer()->get('query.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $whole = $bus->dispatch(new WholeChangeAt(new ChangeSource($repository->path, 'main'), new ChangeId('feature'), new CommitId($head)))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(WholeChange::class, $whole);

        return $whole;
    }
}
