<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Tests\Core\Build\LocalRemoteCheckout;
use Intakt\Tests\Core\Build\LocalRemotePush;
use Symfony\Component\Filesystem\Filesystem;

// What a journey's task needs in place of the install's own: its bare remote where the build names GitHub, and a signing key and mirrors of its own. Without a journey folder, every service stays the one Intakt wired.
final readonly class TaskSubstitutes
{
    public function __construct(private string $folder)
    {
    }

    public function checkout(BuildCheckout $checkout): BuildCheckout
    {
        return '' === $this->folder ? $checkout : new LocalRemoteCheckout($checkout, TaskInstall::remoteIn($this->folder));
    }

    public function push(BranchPush $push): BranchPush
    {
        return '' === $this->folder ? $push : new LocalRemotePush($push, TaskInstall::remoteIn($this->folder));
    }

    public function signingKey(SigningKey $key): SigningKey
    {
        return '' === $this->folder ? $key : new SigningKey(TaskInstall::signingKeyIn($this->folder), new Filesystem(), new GuardedRun());
    }

    public function mirrors(Mirrors $mirrors): Mirrors
    {
        return '' === $this->folder ? $mirrors : new Mirrors($this->folder.'/mirrors');
    }
}
