<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Every read answers null when the table does not say, because only the reader knows what an unknown means for the cleanup.
#[Exclude]
final readonly class DeployProcessTable
{
    public function __construct(private string $folder)
    {
    }

    /**
     * @return list<int>|null
     */
    public function pids(): ?array
    {
        $entries = @scandir($this->folder);

        return false === $entries ? null : array_map(intval(...), array_values(array_filter($entries, ctype_digit(...))));
    }

    /**
     * @return array<int, DeployProcessStatus>
     */
    public function statuses(): array
    {
        $statuses = [];
        foreach ($this->pids() ?? [] as $pid) {
            $statuses[$pid] = $this->statusOf($pid);
        }

        return array_filter($statuses);
    }

    public function statusOf(int $pid): ?DeployProcessStatus
    {
        $stat = $this->contentOf($pid, 'stat');

        return null === $stat ? null : DeployProcessStatus::ofStatLine($stat);
    }

    // Empty counts as unknown too, because Linux shows no environment for a process in the middle of an exec or whose main thread has exited, and the next moment it can run with the marker.
    /**
     * @return non-empty-list<string>|null
     */
    public function environmentOf(int $pid): ?array
    {
        $environment = $this->contentOf($pid, 'environ');

        return null === $environment || '' === $environment ? null : explode("\0", $environment);
    }

    public function hasAFolderFor(int $pid): bool
    {
        return is_dir($this->folder.'/'.$pid);
    }

    private function contentOf(int $pid, string $file): ?string
    {
        $path = $this->folder.'/'.$pid.'/'.$file;
        $content = is_file($path) ? @file_get_contents($path) : false;

        return false === $content ? null : $content;
    }
}
