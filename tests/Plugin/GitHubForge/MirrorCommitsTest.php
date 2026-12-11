<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MirrorCommits::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(CommitNotRead::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
final class MirrorCommitsTest extends TestCase
{
    private ?TemporaryRepository $repository = null;

    public function testAFullCommitIdOfTheRepositoryIsKept(): void
    {
        $commit = $this->repository()->commitFile('a.txt', "a\n");

        self::assertSame($commit, $this->exact($commit)->hash);
    }

    public function testAFullCommitIdOfTheSha256FormatIsKept(): void
    {
        $commit = $this->repository('sha256')->commitFile('a.txt', "a\n");

        self::assertSame($commit, $this->exact($commit)->hash);
    }

    public function testFortyDigitsInASha256RepositoryAreRefusedEvenWhenTheyAbbreviateACommit(): void
    {
        $commit = $this->repository('sha256')->commitFile('a.txt', "a\n");

        $this->expectException(CommitNotRead::class);

        $this->exact(substr($commit, 0, 40));
    }

    public function testSixtyFourDigitsInASha1RepositoryAreRefused(): void
    {
        $commit = $this->repository()->commitFile('a.txt', "a\n");

        $this->expectException(CommitNotRead::class);

        $this->exact($commit.str_repeat('0', 24));
    }

    public function testAnIdTheRepositoryDoesNotHoldIsRefused(): void
    {
        $this->repository()->commitFile('a.txt', "a\n");

        $this->expectException(CommitNotRead::class);

        $this->exact(str_repeat('0', 40));
    }

    public function testATreeIdIsRefusedBecauseItIsNoCommit(): void
    {
        $repository = $this->repository();
        $repository->commitFile('a.txt', "a\n");

        $this->expectException(CommitNotRead::class);

        $this->exact($repository->objectAt('main^{tree}'));
    }

    public function testAGitThatCannotStartIsAFailedReadAndNotACrash(): void
    {
        $this->repository();

        $this->expectException(CommitNotRead::class);

        new MirrorCommits(new HardenedGit())->exact($this->repository()->path.'/missing', new CommitId(str_repeat('0', 40)));
    }

    public function testACommitTellsTheSecondItWasCommittedIn(): void
    {
        $commit = $this->repository()->commitFile('a.txt', "a\n");

        self::assertSame((int) $this->repository()->log('-1', '--format=%ct', $commit), new MirrorCommits(new HardenedGit())->committedAt($this->repository()->path.'/.git', new CommitId($commit)));
    }

    public function testTheCommitTimeOfAnIdTheRepositoryDoesNotHoldIsNotRead(): void
    {
        $this->repository()->commitFile('a.txt', "a\n");

        $this->expectException(CommitNotRead::class);

        new MirrorCommits(new HardenedGit())->committedAt($this->repository()->path.'/.git', new CommitId(str_repeat('0', 40)));
    }

    public function testTwoCommitsOfOneHistoryNameTheCommitTheyParted(): void
    {
        $parted = $this->repository()->commitFile('a.txt', "a\n");
        $this->repository()->checkoutNewBranch('side');
        $side = $this->repository()->commitFile('b.txt', "b\n");
        $this->repository()->checkout('main');
        $main = $this->repository()->commitFile('c.txt', "c\n");

        self::assertSame([$parted], new MirrorCommits(new HardenedGit())->mergeBasesOf($this->repository()->path.'/.git', new CommitId($main), new CommitId($side)));
    }

    public function testTwoCommitsWithoutAnySharedHistoryAreNotRead(): void
    {
        $main = $this->repository()->commitFile('a.txt', "a\n");
        $this->repository()->checkoutOrphan('other');
        $other = $this->repository()->commitFile('b.txt', "b\n");

        $this->expectException(CommitNotRead::class);

        new MirrorCommits(new HardenedGit())->mergeBasesOf($this->repository()->path.'/.git', new CommitId($main), new CommitId($other));
    }

    protected function tearDown(): void
    {
        $this->repository?->remove();
    }

    private function repository(string $format = 'sha1'): TemporaryRepository
    {
        return $this->repository ??= new TemporaryRepository($format);
    }

    private function exact(string $commit): CommitId
    {
        return new MirrorCommits(new HardenedGit())->exact($this->repository()->path.'/.git', new CommitId($commit));
    }
}
