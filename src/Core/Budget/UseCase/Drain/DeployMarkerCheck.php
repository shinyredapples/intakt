<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Tells whether the deploy started a process of another session, because such a process shares neither the group's nor the session's id and only the marker it inherited still names the run.
#[Exclude]
final readonly class DeployMarkerCheck
{
    // Linux shows session 0 for a kernel thread and for a session that began outside this process namespace, and a process cannot join a session, so no descendant of the deploy shows it.
    private const int NO_SESSION_OF_THIS_NAMESPACE = 0;

    /**
     * @param array<int, DeployProcessStatus> $before
     */
    public function __construct(
        private DeployProcessTable $table,
        private string $marker,
        private array $before,
    ) {
    }

    // Null when it cannot be told. A process listed before the launch is not the deploy's, so its environment is not needed, which for a process of another user could never be read.
    public function isOfTheDeploy(int $pid, DeployProcessStatus $status): ?bool
    {
        if (self::NO_SESSION_OF_THIS_NAMESPACE === $status->session || $this->ranBeforeTheLaunch($pid, $status)) {
            return false;
        }

        $environment = $this->table->environmentOf($pid);

        if (null !== $environment) {
            return in_array(DeployProcesses::MARKER.'='.$this->marker, $environment, true);
        }

        return $this->isInASessionFromBeforeTheLaunch($status) ? false : null;
    }

    private function ranBeforeTheLaunch(int $pid, DeployProcessStatus $status): bool
    {
        return array_key_exists($pid, $this->before) && $status->isTheSameProcessAs($this->before[$pid]);
    }

    // A process enters a session only by being forked into it, and Linux gives no new session the id of one that still has a member, so a member there since before the launch shows that the deploy started nothing in it. The member is read again, after the process it vouches for, because one that is gone by then proves nothing.
    private function isInASessionFromBeforeTheLaunch(DeployProcessStatus $status): bool
    {
        return array_any(
            $this->before,
            fn (DeployProcessStatus $member, int $pid): bool => $member->session === $status->session && true === $this->table->statusOf($pid)?->isTheSameProcessAs($member),
        );
    }
}
