<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\Infrastructure;

use Intakt\Core\Git\Contract\ArchivedHeadPush;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Contract\RepositoryNotFound;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalForgeBranches;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalProjectBranches;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocalProjectBranches::class)]
#[UsesClass(LocalForgeBranches::class)]
#[UsesClass(LocalRepository::class)]
#[UsesClass(RepositoryNotFound::class)]
final class LocalProjectBranchesTest extends TestCase
{
    public function testAWatchedProjectWithoutAGitHubRepositoryIsOnTheLocalForge(): void
    {
        $branches = $this->forges(['alpha' => ['repository' => __DIR__, 'base' => 'main']])->of('alpha');

        self::assertInstanceOf(LocalForgeBranches::class, $branches);
    }

    public function testAProjectWithAGitHubRepositoryIsNotOnTheLocalForge(): void
    {
        self::assertNull($this->forges(['alpha' => ['repository' => __DIR__, 'base' => 'main', 'github' => 'acme/widget']])->of('alpha'));
    }

    public function testAProjectWithoutAWatchSectionIsNotOnTheLocalForge(): void
    {
        self::assertNull($this->forges(['alpha' => ['repository' => __DIR__, 'base' => 'main']])->of('beta'));
    }

    public function testAWatchedRepositoryThatIsMissingCannotBeRead(): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->forges(['alpha' => ['repository' => __DIR__.'/missing', 'base' => 'main']])->of('alpha');
    }

    /**
     * @param array<string, array{repository: string, base: string, github?: string}> $projects
     */
    private function forges(array $projects): LocalProjectBranches
    {
        return new LocalProjectBranches($projects, self::createStub(ArchivedHeadPush::class));
    }
}
