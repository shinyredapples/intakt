<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

// A folder of one file whose path shows one file and whose opened handle another, so a test forces a running job's swap between the reader's check by path and its open without a timing guess.
final class SwappedOutputFiles
{
    public const string SCHEME = 'swapped-output';

    /** @var array<string, int> */
    public static array $named = [];

    /** @var array<string, int> */
    public static array $opened = [];

    public static string $contents = '';

    /** @var resource|null */
    public $context;

    private bool $listed = false;

    private int $read = 0;

    /**
     * @param array<string, int> $named
     * @param array<string, int> $opened
     */
    public static function register(array $named, array $opened, string $contents): void
    {
        [self::$named, self::$opened, self::$contents] = [$named, $opened, $contents];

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

    public function dir_opendir(string $path, int $options): bool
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
    public function url_stat(string $path, int $flags): array
    {
        return str_ends_with($path, '/usage.log') ? self::$named : ['mode' => 0o040700];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->read = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$contents, $this->read, $count);
        $this->read += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->read >= strlen(self::$contents);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return self::$opened;
    }

    public function stream_close(): void
    {
    }
}
