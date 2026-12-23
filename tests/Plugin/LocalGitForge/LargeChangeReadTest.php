<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeTooLargeToRead;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\ReadAllowance;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocalGitForge::class)]
#[CoversClass(ReadAllowance::class)]
#[CoversClass(ChangeTooLargeToRead::class)]
final class LargeChangeReadTest extends TestCase
{
    private const int UNBOUNDED = 1_000_000;

    private TemporaryRepository $repository;

    #[TestWith(['changeAt', 'src/New.php'])]
    #[TestWith(['changeAt', 'docs/new.md'])]
    #[TestWith(['changeWithWholeDocsAt', 'src/New.php'])]
    #[TestWith(['changeWithWholeDocsAt', 'docs/new.md'])]
    public function testAChangeAtTheBoundIsReadAndOneByteLessRoomRefusesIt(string $read, string $path): void
    {
        $content = str_repeat("a line of the new file\n", 50);
        $head = $this->headOnABranch($path, $content);
        $patch = $this->read($read, $head, self::UNBOUNDED)->diff->patch;
        // The patch, the new file's blob and git's list of the changed files, which are all that is read of an added text file.
        $bytes = strlen($patch) + strlen($content) + strlen("A\0".$path."\0");

        self::assertSame($patch, $this->read($read, $head, $bytes)->diff->patch);
        self::assertSame($this->repository->objectAt('main'), $this->refused($read, $head, $bytes - 1)?->base->hash);
    }

    #[TestWith(['changeAt'])]
    #[TestWith(['changeWithWholeDocsAt'])]
    public function testASmallEditInAFileWhoseBlobsArePastTheBoundIsRefused(string $read): void
    {
        $lines = str_repeat("steady\n", 2000);
        $this->repository->commitFile('src/Large.php', $lines."old\n");
        $head = $this->headOnABranch('src/Large.php', $lines."new\n");

        self::assertLessThan(1000, strlen($this->read($read, $head, self::UNBOUNDED)->diff->patch));
        self::assertInstanceOf(ChangeTooLargeToRead::class, $this->refused($read, $head, 20_000));
    }

    public function testThePathsOfAHeadMoveAreReadWithinTheBoundToo(): void
    {
        $this->repository->checkoutNewBranch('feature');
        $earlier = $this->repository->commitFile('a.txt', "a\n");
        $this->repository->commitFile('b.txt', "b\n");
        $change = $this->read('changeAt', $this->repository->commitFile('c.txt', "c\n"), self::UNBOUNDED);

        $this->expectException(ForgeReadFailed::class);
        $this->expectExceptionMessage('is too large to read');

        $this->forge(strlen("A\0b.txt\0"))->headMoveSince(new CommitId($earlier), $change);
    }

    public function testAFailedReadStillNamesTheCommandAndWhatGitSaid(): void
    {
        $head = $this->headOnABranch('src/New.php', "new\n");
        $blob = $this->repository->objectAt($head.':src/New.php');
        unlink($this->repository->path.'/.git/objects/'.substr($blob, 0, 2).'/'.substr($blob, 2));

        try {
            $this->read('changeAt', $head, self::UNBOUNDED);
            self::fail('A change without its blob was read.');
        } catch (ForgeReadFailed $failed) {
            self::assertMatchesRegularExpression('/^git diff failed or took more than 60 seconds: .*'.$blob.'/s', $failed->getMessage());
            self::assertNotInstanceOf(ChangeTooLargeToRead::class, ChangeTooLargeToRead::causeOf($failed));
        }
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('README.md', "base\n");
    }

    private function headOnABranch(string $path, string $content): string
    {
        $this->repository->checkoutNewBranch('feature');

        return $this->repository->commitFile($path, $content);
    }

    private function refused(string $read, string $head, int $mostBytes): ?ChangeTooLargeToRead
    {
        try {
            $this->read($read, $head, $mostBytes);
        } catch (ForgeReadFailed $failed) {
            return ChangeTooLargeToRead::causeOf($failed);
        }

        return null;
    }

    private function read(string $read, string $head, int $mostBytes): Change
    {
        $forge = $this->forge($mostBytes);

        return 'changeAt' === $read ? $forge->changeAt(new ChangeId('feature'), new CommitId($head)) : $forge->changeWithWholeDocsAt(new ChangeId('feature'), new CommitId($head));
    }

    private function forge(int $mostBytes): LocalGitForge
    {
        return new LocalGitForge(LocalRepository::existingAt($this->repository->path, 'main'), new NameStatusParser(), mostBytesRead: $mostBytes);
    }
}
