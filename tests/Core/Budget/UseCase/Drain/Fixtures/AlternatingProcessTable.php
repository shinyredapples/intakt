<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

// A process table whose listings alternate between empty and the folder it wraps, so the cleanup sees a group gone in one scan and present in the next as a transient unreadable entry can make it; reads of entries go to the folder unchanged.
final class AlternatingProcessTable
{
    public const string SCHEME = 'alternating';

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
        $entries = scandir(self::folder($path));

        if (false === $entries) {
            return false;
        }

        // The count lives beside the folder, because the stream layer builds a new wrapper for every listing.
        $counter = self::folder($path).'.listings';
        $listings = (int) @file_get_contents($counter);
        file_put_contents($counter, (string) ($listings + 1));
        $this->entries = 0 === $listings % 2 ? [] : $entries;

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
        return @stat(self::folder($path));
    }

    public function stream_open(string $path, string $mode): bool
    {
        $file = @fopen(self::folder($path), $mode);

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

    private static function folder(string $path): string
    {
        return substr($path, strlen(self::SCHEME.'://'));
    }
}
