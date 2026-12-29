<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPullRequestStates;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubPullRequestStates::class)]
#[UsesClass(GitHubCiStartNudges::class)]
#[UsesClass(GitHubMoments::class)]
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

    public function testAMergedPullRequestNamesTheMomentItWasMerged(): void
    {
        $this->merged('2026-12-16T10:00:00Z');

        self::assertEquals(new DateTimeImmutable('2026-12-16T10:00:00Z'), $this->mergedAt());
    }

    public function testTheMergeMomentIsReadInUtc(): void
    {
        $this->merged('2026-12-16T12:00:00+02:00');

        self::assertSame('2026-12-16T10:00:00+00:00', $this->mergedAt()?->format(DATE_ATOM));
    }

    #[TestWith(['open'])]
    #[TestWith(['closed'])]
    public function testAnOpenOrClosedPullRequestHasNoMergeMoment(string $state): void
    {
        $this->github->pullState = $state;

        self::assertNull($this->mergedAt());
    }

    #[TestWith([null])]
    #[TestWith([1734343200])]
    #[TestWith(['2026-12-16'])]
    #[TestWith(['2026-02-30T10:00:00Z'])]
    public function testAMergedPullRequestWithoutAReadableMomentFailsTheRead(mixed $mergedAt): void
    {
        $this->merged($mergedAt);

        $this->expectException(ForgeReadFailed::class);

        $this->mergedAt();
    }

    public function testALocalBranchHasNoMergeMomentAndNoReadReachesGitHub(): void
    {
        $this->github->unreachable = true;

        self::assertNull($this->github->pullRequestStates()->mergedAt('alpha', new ChangeId('feature/widget')));
    }

    public function testTheMergeMomentOfAPullRequestOfAnotherRepositoryIsRefused(): void
    {
        $this->expectException(ChangeNotFound::class);

        $this->github->pullRequestStates()->mergedAt('alpha', new ChangeId('https://github.com/acme/gadget/pull/8'));
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
    }

    private function merged(mixed $mergedAt): void
    {
        $this->github->pullState = 'closed';
        $this->github->pullMerged = true;
        $this->github->pull = ['merged_at' => $mergedAt];
    }

    private function mergedAt(): ?DateTimeImmutable
    {
        return $this->github->pullRequestStates()->mergedAt('alpha', new ChangeId('https://github.com/acme/widgets/pull/8'));
    }
}
