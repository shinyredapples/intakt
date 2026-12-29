<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

// A process table as a stream wrapper around a folder, so a test decides what a listing shows while reads of entries go to the folder unchanged.
abstract class WrappedProcessTable
{
    public mixed $context = null;

    /**
     * @var list<string>
     */
    private array $entries = [];

    /**
     * @var resource|null
     */
    private $file;

    public function dir_opendir(string $path): bool
    {
        $folder = $this->folder($path);
        $entries = scandir($folder);

        if (false === $entries) {
            return false;
        }

        $this->entries = $this->listed($folder, $entries);

        return true;
    }

    public function dir_readdir(): string|false
    {
        return array_shift($this->entries) ?? false;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        return @stat($this->folder($path));
    }

    public function stream_open(string $path, string $mode): bool
    {
        $file = @fopen($this->folder($path), $mode);

        if (false === $file) {
            return false;
        }

        $this->file = $file;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return null === $this->file ? false : fread($this->file, max(1, $count));
    }

    public function stream_eof(): bool
    {
        return null === $this->file || feof($this->file);
    }

    public function stream_close(): void
    {
        if (null !== $this->file) {
            fclose($this->file);
        }
    }

    /**
     * @param list<string> $entries
     *
     * @return list<string>
     */
    abstract protected function listed(string $folder, array $entries): array;

    private function folder(string $path): string
    {
        return explode('://', $path, 2)[1] ?? $path;
    }
}
