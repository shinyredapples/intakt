<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\MainAdvance;
use Intakt\Core\Git\Contract\MainMerge;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\RemoteCredential;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Plugin\GitHubForge\Contract\TaskCloses;
use Intakt\Tests\Core\Build\LocalRemote;
use Intakt\Tests\Core\Build\LocalRemoteCheckout;
use Intakt\Tests\Core\Build\LocalRemoteMainAdvance;
use Intakt\Tests\Core\Build\LocalRemoteMainMerge;
use Intakt\Tests\Core\Build\LocalRemotePush;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[CoversClass(TaskSubstitutes::class)]
#[CoversClass(LocalRemoteMainAdvance::class)]
#[CoversClass(LocalRemoteMainMerge::class)]
#[UsesClass(TaskInstall::class)]
#[UsesClass(TaskRemote::class)]
#[UsesClass(LocalRemote::class)]
#[UsesClass(LocalRemoteCheckout::class)]
#[UsesClass(LocalRemotePush::class)]
#[UsesClass(ScriptedGitHub::class)]
#[UsesClass(AppKey::class)]
final class TaskSubstitutesTest extends TestCase
{
    public function testWithoutAJourneyFolderEveryServiceStaysTheOneIntaktWired(): void
    {
        $substitutes = new TaskSubstitutes('');
        $checkout = self::createStub(BuildCheckout::class);
        $push = self::createStub(BranchPush::class);
        $key = new SigningKey('signing_key', new Filesystem(), new GuardedRun());
        $mirrors = new Mirrors('mirrors');

        self::assertSame($checkout, $substitutes->checkout($checkout));
        self::assertSame($push, $substitutes->push($push));
        self::assertSame($key, $substitutes->signingKey($key));
        self::assertSame($mirrors, $substitutes->mirrors($mirrors));
        self::assertSame($mirrors, $substitutes->branchArchives($mirrors));
    }

    public function testWithoutAJourneyFolderTheLandingKeepsItsOwnGitStepsClosesAndClient(): void
    {
        $substitutes = new TaskSubstitutes('');
        $merges = self::createStub(MainMerge::class);
        $main = self::createStub(MainAdvance::class);
        $closes = self::createStub(TaskCloses::class);
        $client = self::createStub(HttpClientInterface::class);

        self::assertSame($merges, $substitutes->mainMerge($merges));
        self::assertSame($main, $substitutes->mainAdvance($main));
        self::assertSame($closes, $substitutes->taskCloses($closes, self::createStub(TaskCloses::class)));
        self::assertSame($client, $substitutes->httpClient($client, new MockClock()));
    }

    // The push address, because GitHub's landing names the repository with `.git` and hands over a credential a repository on disk must not get.
    public function testWithAJourneyFolderMainIsMergedAndMovedOnTheBareRemoteWithoutTheCredential(): void
    {
        $landing = new BranchMerge('alpha', 'intakt/issue-7', 'head', 'main', 'main');
        $prepared = new PreparedMerge('alpha', 'intakt/issue-7', 'head', 'head');
        $merges = $this->createMock(MainMerge::class);
        $merges->expects(self::once())->method('prepare')->with($landing, '/journey/remote.git', null)->willReturn($prepared);
        $merges->expects(self::once())->method('publish')->with($prepared, '/journey/remote.git', null);
        $main = $this->createMock(MainAdvance::class);
        $main->expects(self::once())->method('advance')->with($landing, '/journey/remote.git', null)->willReturn(MainStanding::Unsettled);
        $main->expects(self::once())->method('standingOf')->with($landing, '/journey/remote.git', null)->willReturn(MainStanding::Landed);
        $credential = new RemoteCredential('x-access-token', 'made-up');
        $substitutes = new TaskSubstitutes('/journey');

        self::assertSame($prepared, $substitutes->mainMerge($merges)->prepare($landing, LocalRemote::GITHUB.'.git', $credential));
        $substitutes->mainMerge($merges)->publish($prepared, LocalRemote::GITHUB.'.git', $credential);
        self::assertSame(MainStanding::Unsettled, $substitutes->mainAdvance($main)->advance($landing, LocalRemote::GITHUB.'.git', $credential));
        self::assertSame(MainStanding::Landed, $substitutes->mainAdvance($main)->standingOf($landing, LocalRemote::GITHUB.'.git', $credential));
    }

    public function testWithAJourneyFolderAnotherRepositorysMainIsNeverMoved(): void
    {
        $main = $this->createMock(MainAdvance::class);
        $main->expects(self::never())->method('advance');

        $this->expectException(LogicException::class);

        (void) new TaskSubstitutes('/journey')->mainAdvance($main)->advance(new BranchMerge('beta', 'task', 'head', 'main', 'main'), 'https://github.com/acme/beta.git');
    }

    public function testWithAJourneyFolderGithubIsAnsweredFromTheRecordingAndNeverReached(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects(self::never())->method('request');
        $github = self::createStub(TaskCloses::class);
        $substitutes = new TaskSubstitutes('/journey');

        self::assertSame(200, $substitutes->httpClient($client, new MockClock())->request('GET', 'https://api.github.com/app')->getStatusCode());
        self::assertSame($github, $substitutes->taskCloses(self::createStub(TaskCloses::class), $github));
        self::assertSame('/journey/branch-archive/alpha.git', $substitutes->branchArchives(new Mirrors('archives'))->pathOf('alpha'));
    }

    public function testWithAJourneyFolderAMirrorIsUpdatedFromTheBareRemoteInsteadOfGithub(): void
    {
        $checkout = $this->createMock(BuildCheckout::class);
        $checkout->expects(self::once())->method('updateMirror')->with('alpha', '/journey/remote.git');

        new TaskSubstitutes('/journey')->checkout($checkout)->updateMirror('alpha', LocalRemote::GITHUB);
    }

    public function testWithAJourneyFolderThePushAndTheOpeningGoToTheBareRemote(): void
    {
        $push = new TaskSubstitutes('/journey')->push(self::createStub(BranchPush::class));

        self::assertInstanceOf(LocalRemotePush::class, $push);
    }

    public function testWithAJourneyFolderTheSigningKeyAndTheMirrorsAreTheJourneysOwn(): void
    {
        $install = new TaskInstall(sys_get_temp_dir().'/intakt-substitutes-'.bin2hex(random_bytes(6)));
        $install->prepare();

        try {
            $substitutes = new TaskSubstitutes($install->folder);
            $signature = $substitutes->signingKey(new SigningKey('missing', new Filesystem(), new GuardedRun()))->sign('payload');
            $mirrors = $substitutes->mirrors(new Mirrors('install-mirrors'));

            self::assertStringContainsString('SSH SIGNATURE', $signature);
            self::assertSame($install->folder.'/mirrors/alpha.git', $mirrors->pathOf('alpha'));
        } finally {
            new Filesystem()->remove($install->folder);
        }
    }
}
