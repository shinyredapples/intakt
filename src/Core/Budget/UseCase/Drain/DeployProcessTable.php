<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The process table (/proc on Linux) under a root a test can replace, built by the cleanup, so the container has no reason to hold it.
#[Exclude]
final readonly class DeployProcessTable
{
    private const string USER_IDS = '/^Uid:\s+(\d+)\s+(\d+)\s+(\d+)/m';

    public function __construct(private string $root)
    {
    }

    /**
     * @return list<int>|null
     */
    public function pids(): ?array
    {
        $entries = @scandir($this->root);

        return false === $entries ? null : array_values(array_map(intval(...), array_filter($entries, ctype_digit(...))));
    }

    /**
     * @return array<int, int>
     */
    public function startTimes(): array
    {
        $startTimes = [];

        foreach ($this->pids() ?? [] as $pid) {
            $status = $this->statusOf($pid);

            if ($status instanceof DeployProcessStatus) {
                $startTimes[$pid] = $status->startedAt;
            }
        }

        return $startTimes;
    }

    public function statusOf(int $pid): ?DeployProcessStatus
    {
        $line = $this->read($pid, 'stat');

        return null === $line ? null : DeployProcessStatus::parse($pid, $line);
    }

    public function hasFolder(int $pid): bool
    {
        return is_dir($this->root.'/'.$pid);
    }

    // Null when it cannot be read: only its own user (or a privileged one) may read a process's environment, and not even its own user that of a process that is not dumpable.
    public function environmentOf(int $pid): ?string
    {
        return $this->read($pid, 'environ');
    }

    /**
     * @return list<int>|null the real, effective and saved user id
     */
    public function userIdsOf(int $pid): ?array
    {
        $status = $this->read($pid, 'status');

        if (null === $status || 1 !== preg_match(self::USER_IDS, $status, $ids)) {
            return null;
        }

        return [(int) $ids[1], (int) $ids[2], (int) $ids[3]];
    }

    private function read(int $pid, string $name): ?string
    {
        $path = $this->root.'/'.$pid.'/'.$name;
        $content = is_file($path) ? @file_get_contents($path) : false;

        return false === $content ? null : $content;
    }
}
