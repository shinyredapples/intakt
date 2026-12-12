<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

// A stream wrapper whose lock files report the metadata the path's host names, because a replacement race or a failing stat cannot be forced on a real file system.
final class ShiftingLockFiles
{
    public const string SCHEME = 'shifting';
    public const string ALWAYS_REPLACED = 'always-replaced';
    public const string REPLACED_ONCE = 'replaced-once';
    public const string FAILING_FSTAT = 'failing-fstat';
    public const string FAILING_STAT = 'failing-stat';

    // Kept in the test's folder, so the one replacement is counted without state that outlives the test.
    public const string REPLACED_MARK = 'replaced';

    /** @var resource|null */
    public mixed $context = null;

    private string $mode = '';

    public static function register(): void
    {
        stream_wrapper_register(self::SCHEME, self::class);
    }

    public static function unregister(): void
    {
        stream_wrapper_unregister(self::SCHEME);
    }

    public static function directory(string $mode, string $folder): string
    {
        return self::SCHEME.'://'.$mode.$folder;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        if (!str_ends_with($path, '.lock')) {
            return $this->metadata(0o040700, 1);
        }

        return match (self::modeOf($path)) {
            self::FAILING_STAT => false,
            self::ALWAYS_REPLACED => $this->metadata(0o100600, 3),
            self::REPLACED_ONCE => $this->replacedOnce(dirname(self::folderOf($path))),
            default => $this->metadata(0o100600, 2),
        };
    }

    public function mkdir(): bool
    {
        return true;
    }

    public function stream_open(string $path): bool
    {
        $this->mode = self::modeOf($path);

        return true;
    }

    public function stream_lock(): bool
    {
        return true;
    }

    /**
     * @return array<int|string, int>|false
     */
    public function stream_stat(): array|false
    {
        return self::FAILING_FSTAT === $this->mode ? false : $this->metadata(0o100600, 2);
    }

    public function stream_metadata(): bool
    {
        return true;
    }

    public function unlink(): bool
    {
        return true;
    }

    private static function modeOf(string $path): string
    {
        return (string) parse_url($path, PHP_URL_HOST);
    }

    private static function folderOf(string $path): string
    {
        return (string) parse_url($path, PHP_URL_PATH);
    }

    /**
     * @return array<string, int>
     */
    private function replacedOnce(string $folder): array
    {
        if (is_file($folder.'/'.self::REPLACED_MARK)) {
            return $this->metadata(0o100600, 2);
        }

        touch($folder.'/'.self::REPLACED_MARK);

        return $this->metadata(0o100600, 3);
    }

    /**
     * @return array<string, int>
     */
    private function metadata(int $mode, int $inode): array
    {
        return ['dev' => 1, 'ino' => $inode, 'mode' => $mode, 'nlink' => 1, 'uid' => posix_getuid(), 'gid' => posix_getgid(), 'rdev' => 0, 'size' => 0, 'atime' => 0, 'mtime' => 0, 'ctime' => 0, 'blksize' => -1, 'blocks' => -1];
    }
}
