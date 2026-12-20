<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

use Closure;

// A process table that wraps a folder and calls the test before every listing and every read, with "listing" or the path read, so a test can change a process at an exact point of a scan, as a real race cannot be timed. The call is kept in the default stream context, because the stream layer builds a new wrapper for every access.
final class ScriptedProcessTable
{
    public const string SCHEME = 'scripted';

    public mixed $context = null;

    /**
     * @var list<string>
     */
    private array $entries = [];

    /**
     * @var resource|null
     */
    private $file;

    /**
     * @param (Closure(string): void)|null $before
     */
    public static function script(?Closure $before): void
    {
        stream_context_set_default([self::SCHEME => ['before' => $before]]);
    }

    public function dir_opendir(string $path): bool
    {
        $this->tell('listing');
        $entries = scandir(self::folder($path));

        if (false === $entries) {
            return false;
        }

        $this->entries = $entries;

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
        // The test changes the folder between reads, so no cached stat may stand for it.
        clearstatcache();

        return @stat(self::folder($path));
    }

    public function stream_open(string $path, string $mode): bool
    {
        $this->tell(self::folder($path));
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

    private function tell(string $access): void
    {
        $context = is_resource($this->context) ? $this->context : stream_context_get_default();
        $options = stream_context_get_options($context)[self::SCHEME] ?? [];
        $before = is_array($options) ? ($options['before'] ?? null) : null;

        if ($before instanceof Closure) {
            $before($access);
        }
    }

    private static function folder(string $path): string
    {
        return substr($path, strlen(self::SCHEME.'://'));
    }
}
