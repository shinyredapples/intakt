<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Review\Contract\RoundDecided;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\KeptSnapshots;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\RemoveKeptSnapshot;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(LocalGitForge::class)]
#[CoversClass(KeptSnapshots::class)]
#[UsesClass(RemoveKeptSnapshot::class)]
#[UsesClass(LocalRepository::class)]
#[UsesClass(NameStatusParser::class)]
#[UsesClass(RoundDecided::class)]
final class KeptSnapshotRestartTest extends TestCase
{
    private TemporaryRepository $repository;
    private string $kept;
    private string $firstTemp;
    private string $secondTemp;
    private string|false $originalTemp;

    public function testAKeptSnapshotLivesInTheKeptFolderAndNotInSystemTemp(): void
    {
        $snapshot = $this->forge()->keepSnapshotOf($this->head());

        self::assertSame(realpath($this->kept), dirname($snapshot));
        self::assertSame([], array_values(array_diff((array) scandir($this->firstTemp), ['.', '..'])));
    }

    public function testAnOpenRoundStillReadsItsHeadAfterTheTemporaryFolderIsReplaced(): void
    {
        $snapshot = $this->forge()->keepSnapshotOf($this->head());
        $this->repository->commitFile('src/Feature.php', "<?php // moved on\n");

        putenv('TMPDIR='.$this->secondTemp);

        self::assertSame("<?php\n", file_get_contents($snapshot.'/src/Feature.php'));
    }

    public function testTheSnapshotOfARestartedRoundIsRemovedWhenTheRoundIsJudged(): void
    {
        $snapshot = $this->forge()->keepSnapshotOf($this->head());
        putenv('TMPDIR='.$this->secondTemp);

        new RemoveKeptSnapshot(new KeptSnapshots(new BufferingLogger(), $this->kept))(new RoundDecided('round-1', $snapshot));

        self::assertDirectoryDoesNotExist($snapshot);
        self::assertCount(1, $this->repository->worktrees());
    }

    public function testAFolderInTheKeptFolderOutsideTheKeptNamesIsLeftAlone(): void
    {
        $own = $this->kept.'/someone-elses-checkout';
        new Filesystem()->mkdir($own);

        new RemoveKeptSnapshot(new KeptSnapshots(new BufferingLogger(), $this->kept))(new RoundDecided('round-1', (string) realpath($own)));

        self::assertDirectoryExists($own);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('README.md', "base\n");
        $this->repository->checkoutNewBranch('sample');
        $this->repository->commitFile('src/Feature.php', "<?php\n");
        $this->originalTemp = getenv('TMPDIR');
        $base = false === $this->originalTemp || '' === $this->originalTemp ? sys_get_temp_dir() : $this->originalTemp;
        $this->kept = $base.'/intakt-kept-test-'.bin2hex(random_bytes(6));
        $this->firstTemp = $base.'/intakt-first-'.bin2hex(random_bytes(6));
        $this->secondTemp = $base.'/intakt-second-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir([$this->firstTemp, $this->secondTemp]);
        putenv('TMPDIR='.$this->firstTemp);
    }

    protected function tearDown(): void
    {
        putenv(false === $this->originalTemp ? 'TMPDIR' : 'TMPDIR='.$this->originalTemp);
        $this->repository->remove();
        new Filesystem()->remove([$this->kept, $this->firstTemp, $this->secondTemp]);
    }

    private function forge(): LocalGitForge
    {
        return new LocalGitForge(LocalRepository::existingAt($this->repository->path, 'main'), new NameStatusParser(), keptDirectory: $this->kept);
    }

    private function head(): CommitId
    {
        return $this->forge()->change(new ChangeId('sample'))->commits->head;
    }
}
