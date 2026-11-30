<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Infrastructure\JobOutputDirectories;

// A folder of one file whose path shows one file and whose opened handle another, so a test forces a running job's swap between the reader's check by path and its open without a timing guess; the case is the URL's host, because PHP makes the wrapper itself.
final class SwappedOutputFiles
{
    public const string SCHEME = 'swapped-output';

    private const array PLAIN_FILE = ['dev' => 1, 'ino' => 7, 'mode' => 0o100600, 'size' => 4];

    /** @var resource|null */
    public $context;

    private bool $listed = false;

    private int $read = 0;

    private string $case = '';

    public static function register(): void
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    public static function unregister(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    public function dir_opendir(): bool
    {
        $this->listed = false;

        return true;
    }

    public function dir_readdir(): string|false
    {
        if ($this->listed) {
            return false;
        }

        $this->listed = true;

        return 'usage.log';
    }

    public function dir_rewinddir(): bool
    {
        $this->listed = false;

        return true;
    }

    public function dir_closedir(): bool
    {
        return true;
    }

    /**
     * @return array<string, int>
     */
    // The listing's type checks ask quietly and only the reader's check after its open asks loudly, so a loud ask is the one after the open.
    public function url_stat(string $path, int $flags): array|false
    {
        if (!str_ends_with($path, '/usage.log')) {
            return ['mode' => 0o040700];
        }

        $afterTheOpen = 0 === ($flags & STREAM_URL_STAT_QUIET);

        return $afterTheOpen && 'vanished' === parse_url($path, PHP_URL_HOST) ? false : self::PLAIN_FILE;
    }

    public function stream_open(string $path): bool
    {
        $this->read = 0;
        $this->case = (string) parse_url($path, PHP_URL_HOST);

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = min($count, $this->size() - $this->read);
        $this->read += $chunk;

        return str_repeat('x', $chunk);
    }

    public function stream_eof(): bool
    {
        return $this->read >= $this->size();
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return match ($this->case) {
            'link' => [...self::PLAIN_FILE, 'ino' => 8],
            'pipe' => [...self::PLAIN_FILE, 'mode' => 0o010600],
            default => self::PLAIN_FILE,
        };
    }

    private function size(): int
    {
        return match ($this->case) {
            'grown' => JobOutputDirectories::MAX_BYTES + 2,
            'limit' => JobOutputDirectories::MAX_BYTES,
            default => self::PLAIN_FILE['size'],
        };
    }
}
