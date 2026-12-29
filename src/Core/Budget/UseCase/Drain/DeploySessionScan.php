<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A group member and a process whose status is unknown share one flag, because either keeps the group's SIGKILL waiting for the grace; a live process of the session outside the group is kept by pid with its status, because only its session and start time tell it apart from a later process with the same pid.
#[Exclude]
final readonly class DeploySessionScan
{
    /**
     * @param array<int, DeployProcessStatus> $outsiders
     * @param array<int, DeployProcessStatus> $zombies
     * @param array<int, true>                $vanished       pids listed but gone, or being reaped, at their read
     * @param array<int, bool>                $ofOtherSessions whether each pid read in another session leads that session
     */
    public function __construct(
        public bool $groupMayBeAlive = false,
        public array $outsiders = [],
        private array $zombies = [],
        private array $vanished = [],
        private array $ofOtherSessions = [],
    ) {
    }

    public function withAMemberOrAnUnknown(): self
    {
        return clone($this, ['groupMayBeAlive' => true]);
    }

    public function withAnOutsider(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['outsiders' => $this->outsiders + [$pid => $status]]);
    }

    public function withAZombie(int $pid, DeployProcessStatus $status): self
    {
        return clone($this, ['zombies' => $this->zombies + [$pid => $status]]);
    }

    public function withAVanished(int $pid): self
    {
        return clone($this, ['vanished' => $this->vanished + [$pid => true]]);
    }

    /**
     * @param array<int, bool> $ofOtherSessions
     */
    public function withTheOtherSessions(array $ofOtherSessions): self
    {
        return clone($this, ['ofOtherSessions' => $ofOtherSessions]);
    }

    // A process this scan listed can fork and then end, or leave with setsid(), before its read, so its child is in no listing. Every such pid must therefore be one the earlier scan already read as the same zombie or in another session, because neither can fork into the session.
    public function confirms(self $earlier): bool
    {
        $mayHaveForked = array_diff_key($this->vanished + array_filter($this->ofOtherSessions), $earlier->ofOtherSessions);

        return $this->showsNothing() && [] === $mayHaveForked && array_all(
            $this->zombies,
            static fn (DeployProcessStatus $zombie, int $pid): bool => array_key_exists($pid, $earlier->zombies) && $zombie->isTheSameProcessAs($earlier->zombies[$pid]),
        );
    }

    public function showsNothing(): bool
    {
        return !$this->groupMayBeAlive && [] === $this->outsiders;
    }
}
