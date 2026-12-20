<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

use Closure;

// A process table that wraps a folder and calls the test before every listing and every read, with "listing" or the path read, so a test can change a process at an exact point of a scan, as a real race cannot be timed.
final class ScriptedProcessTable
{
    public const string SCHEME = 'scripted';

    /**
     * @var (Closure(string): void)|null
     */
    public static ?Closure $before = null;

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
        self::tell('listing');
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
        self::tell(self::folder($path));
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

    private static function tell(string $access): void
    {
        if (self::$before instanceof Closure) {
            (self::$before)($access);
        }
    }

    private static function folder(string $path): string
    {
        return substr($path, strlen(self::SCHEME.'://'));
    }
}
