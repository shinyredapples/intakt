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

    public function testEveryStoredMergeOfTheBaseAndHeadIsListedThoughNoRefNamesIt(): void
    {
        $repository = $this->repository();
        $base = $repository->commitFile('a.txt', "a\n");
        $repository->checkoutNewBranch('head');
        $head = $repository->commitFile('b.txt', "b\n");
        $repository->checkoutDetached($base);
        $merged = $repository->merge($head);
        $repository->checkoutDetached($base);
        $crafted = $repository->craftMerge($head, 'c.txt', "c\n");
        $repository->checkout('main');
        $expected = [$merged, $crafted];
        sort($expected);

        $merges = $this->mergesOf($base, $head);
        sort($merges);

        self::assertSame($expected, $merges);
    }

    public function testAMergeOfTheHeadIntoAnotherBaseIsNotListed(): void
    {
        $repository = $this->repository();
        $older = $repository->commitFile('a.txt', "a\n");
        $base = $repository->commitFile('a.txt', "aa\n");
        $repository->checkoutNewBranch('head');
        $head = $repository->commitFile('b.txt', "b\n");
        $repository->checkoutDetached($older);
        $repository->merge($head);
        $repository->checkout('main');

        self::assertSame([], $this->mergesOf($base, $head));
    }

    public function testAShallowRepositoryIsRefusedBecauseItsBoundaryCommitsListNoParents(): void
    {
        $repository = $this->repository();
        $base = $repository->commitFile('a.txt', "a\n");
        $head = $repository->commitFile('b.txt', "b\n");
        file_put_contents($repository->path.'/.git/shallow', $base."\n");

        $this->expectException(CommitNotRead::class);

        $this->mergesOf($base, $head);
    }

    public function testAStoredCommitGitCannotReadIsRefusedBecauseTheListingWouldMissIt(): void
    {
        $repository = $this->repository();
        $base = $repository->commitFile('a.txt', "a\n");
        $repository->checkoutNewBranch('head');
        $head = $repository->commitFile('b.txt', "b\n");
        $repository->checkoutDetached($base);
        $crafted = $repository->craftMerge($head, 'c.txt', "c\n");
        $repository->checkout('main');
        $repository->corruptObject($crafted);

        $this->expectException(CommitNotRead::class);

        $this->mergesOf($base, $head);
    }

    public function testEveryStoredMergeOfTheBaseAndHeadIsListedInASha256Repository(): void
    {
        $repository = $this->repository('sha256');
        $base = $repository->commitFile('a.txt', "a\n");
        $repository->checkoutNewBranch('head');
        $head = $repository->commitFile('b.txt', "b\n");
        $repository->checkoutDetached($base);
        $merged = $repository->merge($head);
        $repository->checkout('main');

        self::assertSame([$merged], $this->mergesOf($base, $head));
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

    /**
     * @return list<string>
     */
    private function mergesOf(string $base, string $head): array
    {
        return new MirrorCommits(new HardenedGit())->mergesOf($this->repository()->path.'/.git', new CommitId($base), new CommitId($head));
    }
}
