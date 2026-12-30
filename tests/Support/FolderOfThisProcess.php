<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Symfony\Component\Filesystem\Filesystem;

// Where one test process keeps what several of its tests share. Named after the process and its start, because a later process can get the same id and must never read what an earlier one left.
final readonly class FolderOfThisProcess
{
    private function __construct(public string $path)
    {
    }

    public static function named(string $name): self
    {
        return new self(sprintf('%s/intakt-%s-%d-%s', sys_get_temp_dir(), $name, getmypid(), hash('xxh128', serialize($_SERVER['REQUEST_TIME_FLOAT'] ?? null))));
    }

    public function exists(): bool
    {
        return is_dir($this->path);
    }

    // Checked against the process id, because a forked child runs its parent's shutdown functions too.
    public function removeAtTheEnd(): void
    {
        $owner = getmypid();
        register_shutdown_function(function () use ($owner): void {
            if (getmypid() === $owner) {
                new Filesystem()->remove($this->path);
            }
        });
    }
}
