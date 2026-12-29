<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainAdvance;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainMerge;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\RemoteCredential;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubBranchCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubLandingBranches;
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

#[CoversClass(GitHubLandingBranches::class)]
#[UsesClass(AppJwt::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(BranchNotPushed::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(ExpectedInstallation::class)]
#[UsesClass(GitHubBranchCalls::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(InstallationReadBack::class)]
#[UsesClass(InstallationReader::class)]
#[UsesClass(InstallationTokenMinter::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(MainConflicts::class)]
#[UsesClass(NextLinks::class)]
#[UsesClass(Paths::class)]
#[UsesClass(PreparedMerge::class)]
#[UsesClass(RemoteCredential::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
final class GitHubLandingBranchesTest extends TestCase
{
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string MAIN = '2222222222222222222222222222222222222222';
    private const string MERGED = '3333333333333333333333333333333333333333';
    private const string TOKEN = 'installation-secret';

    /** @var list<array{string, ?RemoteCredential}> */
    private array $handed = [];

    public function testAPreparationMergesInTheProjectsRepositoryWithTheAppsToken(): void
    {
        $prepared = new PreparedMerge('alpha', 'intakt/7-task', self::HEAD, self::MERGED);
        $merges = self::createStub(MainMerge::class);
        $merges->method('prepare')->willReturnCallback($this->handedOver($prepared));

        self::assertSame($prepared, $this->branches($merges)->prepareMerge($this->merge('alpha')));
        $this->assertHandedTheProjectsAddressAndToken();
    }

    public function testAConflictWithMainReachesTheLanding(): void
    {
        $conflicts = new MainConflicts(new Paths('a.txt'));
        $merges = self::createStub(MainMerge::class);
        $merges->method('prepare')->willReturn($conflicts);

        self::assertSame($conflicts, $this->branches($merges)->prepareMerge($this->merge('alpha')));
    }

    public function testAPublicationPushesToTheProjectsRepositoryWithTheAppsToken(): void
    {
        $merges = self::createStub(MainMerge::class);
        $merges->method('publish')->willReturnCallback($this->handedOver(null));

        $this->branches($merges)->publishMerge($this->prepared('alpha'));

        $this->assertHandedTheProjectsAddressAndToken();
    }

    public function testAPreparationGitRefusesFailsAsAWriteThatNamesTheBranch(): void
    {
        $merges = self::createStub(MainMerge::class);
        $merges->method('prepare')->willThrowException(BranchNotPushed::because('the remote main main is not at the commit the landing read'));

        $this->expectExceptionObject(new ForgeWriteFailed('Main was not merged into the branch "intakt/7-task": The branch was not pushed: the remote main main is not at the commit the landing read'));

        $_ = $this->branches($merges)->prepareMerge($this->merge('alpha'));
    }

    public function testAPublicationGitRefusesFailsAsAWriteThatNamesTheBranch(): void
    {
        $merges = self::createStub(MainMerge::class);
        $merges->method('publish')->willThrowException(BranchNotPushed::because('another push of this branch is running'));

        $this->expectExceptionObject(new ForgeWriteFailed('The merge of main was not pushed to the branch "intakt/7-task": The branch was not pushed: another push of this branch is running'));

        $this->branches($merges)->publishMerge($this->prepared('alpha'));
    }

    public function testAPreparationForAProjectWithoutAGitHubRepositoryFailsAsAWriteAndRunsNoGit(): void
    {
        $merges = $this->createMock(MainMerge::class);
        $merges->expects($this->never())->method('prepare');

        $this->expectExceptionObject(new ForgeWriteFailed('Main was not merged into the branch "intakt/7-task": Project "local" has no GitHub repository in its watch section.'));

        $_ = $this->branches($merges)->prepareMerge($this->merge('local'));
    }

    public function testAPublicationForAProjectWithoutAGitHubRepositoryFailsAsAWriteAndRunsNoGit(): void
    {
        $merges = $this->createMock(MainMerge::class);
        $merges->expects($this->never())->method('publish');

        $this->expectExceptionObject(new ForgeWriteFailed('The merge of main was not pushed to the branch "intakt/7-task": Project "local" has no GitHub repository in its watch section.'));

        $this->branches($merges)->publishMerge($this->prepared('local'));
    }

    public function testMainIsMovedInTheProjectsRepositoryWithTheAppsToken(): void
    {
        $main = self::createStub(MainAdvance::class);
        $main->method('advance')->willReturnCallback($this->handedOver(MainStanding::Moved));

        self::assertSame(MainStanding::Moved, $this->branches(main: $main)->moveMain($this->merge('alpha')));
        $this->assertHandedTheProjectsAddressAndToken();
    }

    public function testWhereMainStandsIsReadInTheProjectsRepositoryWithTheAppsToken(): void
    {
        $main = self::createStub(MainAdvance::class);
        $main->method('standingOf')->willReturnCallback($this->handedOver(MainStanding::Landed));

        self::assertSame(MainStanding::Landed, $this->branches(main: $main)->standingOnMain($this->merge('alpha')));
        $this->assertHandedTheProjectsAddressAndToken();
    }

    public function testAMoveOfMainThatCouldNotStartFailsAsAWriteThatNamesTheBranch(): void
    {
        $main = self::createStub(MainAdvance::class);
        $main->method('advance')->willThrowException(BranchNotPushed::because('git ls-remote failed with exit code 128'));

        $this->expectExceptionObject(new ForgeWriteFailed('Main was not moved to the head of "intakt/7-task": The branch was not pushed: git ls-remote failed with exit code 128'));

        $_ = $this->branches(main: $main)->moveMain($this->merge('alpha'));
    }

    public function testMainThatCannotBeReadBackFailsAsAWriteThatNamesTheBranch(): void
    {
        $main = self::createStub(MainAdvance::class);
        $main->method('standingOf')->willThrowException(BranchNotPushed::because('git ls-remote failed with exit code 128'));

        $this->expectExceptionObject(new ForgeWriteFailed('Whether main holds the head of "intakt/7-task" could not be read: The branch was not pushed: git ls-remote failed with exit code 128'));

        $_ = $this->branches(main: $main)->standingOnMain($this->merge('alpha'));
    }

    public function testAMoveOfMainForAProjectWithoutAGitHubRepositoryFailsAsAWriteAndRunsNoGit(): void
    {
        $main = $this->createMock(MainAdvance::class);
        $main->expects($this->never())->method('advance');

        $this->expectExceptionObject(new ForgeWriteFailed('Main was not moved to the head of "intakt/7-task": Project "local" has no GitHub repository in its watch section.'));

        $_ = $this->branches(main: $main)->moveMain($this->merge('local'));
    }

    private function handedOver(PreparedMerge|MainStanding|null $answer): callable
    {
        return function (BranchMerge|PreparedMerge $merge, string $remote, ?RemoteCredential $credential) use ($answer): PreparedMerge|MainStanding|null {
            $this->handed[] = [$remote, $credential];

            return $answer;
        };
    }

    // No call of the REST API is answered, because the merge reaches GitHub through git alone; only the installation's token is minted and read back.
    private function branches(?MainMerge $merges = null, ?MainAdvance $main = null): GitHubLandingBranches
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, self::TOKEN)->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubBranchCalls(new GitHubCalls(new MockHttpClient([], 'https://api.github.com'), $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), new NextLinks());

        return new GitHubLandingBranches(new WatchedRepositories(['alpha' => ['github' => 'acme/widgets'], 'local' => []]), $calls, $merges ?? self::createStub(MainMerge::class), $main ?? self::createStub(MainAdvance::class));
    }

    private function merge(string $project): BranchMerge
    {
        return new BranchMerge($project, 'intakt/7-task', self::HEAD, 'main', self::MAIN);
    }

    private function assertHandedTheProjectsAddressAndToken(): void
    {
        self::assertCount(1, $this->handed);
        [$remote, $credential] = $this->handed[0];
        self::assertSame('https://github.com/acme/widgets.git', $remote);
        self::assertSame('Authorization: Basic '.base64_encode('x-access-token:'.self::TOKEN), $credential?->authorizationHeader());
    }

    private function prepared(string $project): PreparedMerge
    {
        return new PreparedMerge($project, 'intakt/7-task', self::HEAD, self::MERGED);
    }
}
