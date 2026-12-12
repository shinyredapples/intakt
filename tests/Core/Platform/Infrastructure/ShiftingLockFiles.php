<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

// A stream wrapper whose lock files report the metadata a test asks for, because a replacement race or a failing stat cannot be forced on a real file system.
final class ShiftingLockFiles
{
    public const string SCHEME = 'shifting';

    public static int $replacements = 0;
    public static bool $failingFstat = false;
    public static bool $failingStat = false;

    /** @var resource|null */
    public mixed $context = null;

    public static function register(): void
    {
        self::$replacements = 0;
        self::$failingFstat = false;
        self::$failingStat = false;
        stream_wrapper_register(self::SCHEME, self::class);
    }

    public static function unregister(): void
    {
        stream_wrapper_unregister(self::SCHEME);
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        if (!str_ends_with($path, '.lock')) {
            return $this->metadata(0o040700, 1);
        }

        if (self::$failingStat) {
            return false;
        }

        if (self::$replacements > 0) {
            --self::$replacements;

            return $this->metadata(0o100600, 3);
        }

        return $this->metadata(0o100600, 2);
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return true;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_lock(int $operation): bool
    {
        return true;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return self::$failingFstat ? false : $this->metadata(0o100600, 2);
    }

    public function stream_close(): void
    {
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return true;
    }

    public function unlink(string $path): bool
    {
        return true;
    }

    /**
     * @return array<string, int>
     */
    private function metadata(int $mode, int $inode): array
    {
        return ['dev' => 1, 'ino' => $inode, 'mode' => $mode, 'nlink' => 1, 'uid' => posix_getuid(), 'gid' => posix_getgid(), 'rdev' => 0, 'size' => 0, 'atime' => 0, 'mtime' => 0, 'ctime' => 0, 'blksize' => -1, 'blocks' => -1];
    }
}
