<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\UseCase\RunBuildJob\CloneHead;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\GitCommand;
use Intakt\Core\Git\Contract\GitEnvironment;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(CloneHead::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(GitCommand::class)]
#[UsesClass(GitEnvironment::class)]
#[UsesClass(RepositoryAttributesRefused::class)]
final class CloneHeadTest extends TestCase
{
    #[TestWith(['sha1', 40])]
    #[TestWith(['sha256', 64])]
    public function testTheHeadIsTheFullIdOfTheCheckedOutCommit(string $format, int $length): void
    {
        $clone = new TemporaryRepository($format);

        try {
            $clone->commitFile('a.txt', 'one');
            $clone->checkoutNewBranch('task');
            $head = $clone->commitFile('a.txt', 'two');

            self::assertSame([$head, $length], [$this->headOf($clone->path), strlen($head)]);
        } finally {
            $clone->remove();
        }
    }

    public function testACloneWithoutACommitHasNoHead(): void
    {
        $clone = new TemporaryRepository();

        try {
            self::assertNull($this->headOf($clone->path));
        } finally {
            $clone->remove();
        }
    }

    public function testACloneWithAttributesNobodyCanSwitchOffHasNoHead(): void
    {
        $clone = new TemporaryRepository();

        try {
            $clone->commitFile('a.txt', 'one');
            new Filesystem()->dumpFile($clone->path.'/.git/info/attributes', "* -diff\n");

            self::assertNull($this->headOf($clone->path));
        } finally {
            $clone->remove();
        }
    }

    public function testAFolderThatIsMissingHasNoHead(): void
    {
        self::assertNull($this->headOf(sys_get_temp_dir().'/intakt-no-clone-'.bin2hex(random_bytes(6))));
    }

    private function headOf(string $clone): ?string
    {
        return new CloneHead(new HardenedGit())->of($clone);
    }
}
