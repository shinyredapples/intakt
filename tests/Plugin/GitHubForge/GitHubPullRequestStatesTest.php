<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPullRequestStates;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubPullRequestStates::class)]
#[UsesClass(GitHubCiStartNudges::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(NextLinks::class)]
final class GitHubPullRequestStatesTest extends TestCase
{
    private ScriptedGitHub $github;

    /**
     * @return iterable<string, array{string, bool, BranchChangeState}>
     */
    public static function states(): iterable
    {
        yield 'open' => ['open', false, BranchChangeState::Open];
        yield 'merged' => ['closed', true, BranchChangeState::Merged];
        yield 'closed without a merge' => ['closed', false, BranchChangeState::ClosedUnmerged];
    }

    #[DataProvider('states')]
    public function testAPullRequestOfTheProjectIsReadAsOpenMergedOrClosed(string $state, bool $merged, BranchChangeState $expected): void
    {
        $this->github->pullState = $state;
        $this->github->pullMerged = $merged;

        self::assertSame($expected, $this->github->pullRequestStates()->stateOf('alpha', new ChangeId('https://github.com/acme/widgets/pull/8')));
    }

    // No pull request at all, so no state is read and the review of the branch goes on.
    public function testALocalBranchHasNoStateAndNoReadReachesGitHub(): void
    {
        $this->github->unreachable = true;

        self::assertNull($this->github->pullRequestStates()->stateOf('alpha', new ChangeId('feature/widget')));
    }

    public function testAPullRequestOfAnotherRepositoryIsRefusedInsteadOfReadAsABranch(): void
    {
        $this->expectException(ChangeNotFound::class);

        $this->github->pullRequestStates()->stateOf('alpha', new ChangeId('https://github.com/acme/gadget/pull/8'));
    }

    public function testAPullRequestAnswerWithAnUnknownStateFailsTheRead(): void
    {
        $this->github->pullState = 'draft';

        $this->expectException(ForgeReadFailed::class);

        $this->github->pullRequestStates()->stateOf('alpha', new ChangeId('https://github.com/acme/widgets/pull/8'));
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
    }
}
