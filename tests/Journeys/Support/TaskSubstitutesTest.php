<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Tests\Core\Build\LocalRemote;
use Intakt\Tests\Core\Build\LocalRemoteCheckout;
use Intakt\Tests\Core\Build\LocalRemotePush;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(TaskSubstitutes::class)]
#[UsesClass(TaskInstall::class)]
#[UsesClass(TaskRemote::class)]
#[UsesClass(LocalRemote::class)]
#[UsesClass(LocalRemoteCheckout::class)]
#[UsesClass(LocalRemotePush::class)]
final class TaskSubstitutesTest extends TestCase
{
    public function testWithoutAJourneyFolderEveryServiceStaysTheOneIntaktWired(): void
    {
        $substitutes = new TaskSubstitutes('');
        $checkout = $this->createStub(BuildCheckout::class);
        $push = $this->createStub(BranchPush::class);
        $key = new SigningKey('signing_key', new Filesystem(), new GuardedRun());
        $mirrors = new Mirrors('mirrors');

        self::assertSame($checkout, $substitutes->checkout($checkout));
        self::assertSame($push, $substitutes->push($push));
        self::assertSame($key, $substitutes->signingKey($key));
        self::assertSame($mirrors, $substitutes->mirrors($mirrors));
    }

    public function testWithAJourneyFolderAMirrorIsUpdatedFromTheBareRemoteInsteadOfGithub(): void
    {
        $checkout = $this->createMock(BuildCheckout::class);
        $checkout->expects(self::once())->method('updateMirror')->with('alpha', '/journey/remote.git');

        new TaskSubstitutes('/journey')->checkout($checkout)->updateMirror('alpha', LocalRemote::GITHUB);
    }

    public function testWithAJourneyFolderThePushAndTheOpeningGoToTheBareRemote(): void
    {
        $push = new TaskSubstitutes('/journey')->push($this->createStub(BranchPush::class));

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
