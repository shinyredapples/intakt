<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\ArchivedHeadPush;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubBranchCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForgeBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubProjectBranches;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;

#[CoversClass(GitHubProjectBranches::class)]
#[UsesClass(AppJwt::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(ExpectedInstallation::class)]
#[UsesClass(GitHubBranchCalls::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(GitHubForgeBranches::class)]
#[UsesClass(InstallationReadBack::class)]
#[UsesClass(InstallationReader::class)]
#[UsesClass(InstallationTokenMinter::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(NextLinks::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
final class GitHubProjectBranchesTest extends TestCase
{
    public function testAProjectWithAGitHubRepositoryIsOnTheGitHubForge(): void
    {
        self::assertInstanceOf(GitHubForgeBranches::class, $this->forges()->of('alpha'));
    }

    public function testAProjectWithoutAGitHubRepositoryIsNotOnTheGitHubForge(): void
    {
        self::assertNull($this->forges()->of('local'));
    }

    public function testAProjectWithoutAWatchSectionIsNotOnTheGitHubForge(): void
    {
        self::assertNull($this->forges()->of('beta'));
    }

    // No call is answered, because finding the forge reads nothing from GitHub.
    private function forges(): GitHubProjectBranches
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $http = new MockHttpClient([], 'https://api.github.com');
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $http, new NullLogger()), '678', $clock);
        $calls = new GitHubCalls($http, FreshReadings::at($clock), $tokens);
        $expected = ExpectedInstallation::fromSettings('contents:write', 'acme/widget');
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, $calls), $expected, new NullLogger());
        $projects = new WatchedRepositories(['alpha' => ['github' => 'acme/widget'], 'local' => []]);

        return new GitHubProjectBranches($projects, new GitHubBranchCalls($calls, new CheckedInstallationTokens($readBack, $tokens), new NextLinks()), self::createStub(ArchivedHeadPush::class));
    }
}
