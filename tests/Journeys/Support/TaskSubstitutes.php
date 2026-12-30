<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\MainAdvance;
use Intakt\Core\Git\Contract\MainMerge;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\UseCase\PushBranch\GuardedRun;
use Intakt\Core\Git\UseCase\PushBranch\SigningKey;
use Intakt\Plugin\GitHubForge\Contract\TaskCloses;
use Intakt\Tests\Core\Build\LocalRemoteCheckout;
use Intakt\Tests\Core\Build\LocalRemoteMainAdvance;
use Intakt\Tests\Core\Build\LocalRemoteMainMerge;
use Intakt\Tests\Core\Build\LocalRemotePush;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

// Chosen when a process builds its services, because every test container shares this wiring while only a journey's own workers may leave GitHub and the install's key and mirrors alone.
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

    public function branchArchives(Mirrors $archives): Mirrors
    {
        return '' === $this->folder ? $archives : new Mirrors($this->folder.'/branch-archive');
    }

    public function mainMerge(MainMerge $merges): MainMerge
    {
        return '' === $this->folder ? $merges : new LocalRemoteMainMerge($merges, TaskInstall::remoteIn($this->folder));
    }

    public function mainAdvance(MainAdvance $main): MainAdvance
    {
        return '' === $this->folder ? $main : new LocalRemoteMainAdvance($main, TaskInstall::remoteIn($this->folder));
    }

    public function taskCloses(TaskCloses $recorded, TaskCloses $github): TaskCloses
    {
        return '' === $this->folder ? $recorded : $github;
    }

    // A client for GitHub alone, because a worker of the journey has no other address to reach and a request to one must fail, not leave the machine.
    public function httpClient(HttpClientInterface $client, ClockInterface $clock): HttpClientInterface
    {
        return '' === $this->folder ? $client : new MockHttpClient(new ScriptedGitHub($this->folder, $clock));
    }
}
