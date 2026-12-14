<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform\Infrastructure;

use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;

// A stream wrapper whose lock files report the metadata the path's host names, because a replacement race or a failing stat cannot be forced on a real file system.
final class ShiftingLockFiles
{
    public const string SCHEME = 'shifting';
    public const string ALWAYS_REPLACED = 'always-replaced';
    public const string REPLACED_ONCE = 'replaced-once';
    public const string FAILING_FSTAT = 'failing-fstat';
    public const string FAILING_STAT = 'failing-stat';
    public const string FAILING_WRITE = 'failing-write';

    // Kept in the test's folder, so the one replacement is counted without state that outlives the test.
    public const string REPLACED_MARK = 'replaced';

    // Kept in the test's folder too, one line per removed file and per unlock, so a test sees what a failed hold gave back.
    public const string GIVEN_BACK = 'given-back';

    /** @var resource|null */
    public mixed $context = null;

    private string $mode = '';
    private string $path = '';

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
        if (!str_ends_with($path, AsyncDeliveryLocks::LOCK) && !str_ends_with($path, AsyncDeliveryLocks::MARKER)) {
            return $this->metadata(0o040700, 1);
        }

        return match ($this->modeOf($path)) {
            self::FAILING_STAT => false,
            self::ALWAYS_REPLACED => $this->metadata(0o100600, 3),
            self::REPLACED_ONCE => $this->replacedOnce($path),
            default => $this->metadata(0o100600, 2),
        };
    }

    public function mkdir(): bool
    {
        return true;
    }

    public function stream_open(string $path): bool
    {
        $this->mode = $this->modeOf($path);
        $this->path = $path;

        return true;
    }

    public function stream_lock(int $operation): bool
    {
        if (LOCK_UN === $operation) {
            $this->givenBack('unlocked '.basename($this->path));
        }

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

    public function stream_truncate(): bool
    {
        return self::FAILING_WRITE !== $this->mode;
    }

    public function stream_seek(): bool
    {
        return true;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    public function stream_write(string $data): int
    {
        return strlen($data);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_read(): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function unlink(string $path): bool
    {
        $this->path = $path;
        $this->givenBack('removed '.basename($path));

        return true;
    }

    /**
     * @return array<string, int>
     */
    private function metadata(int $mode, int $inode): array
    {
        return ['dev' => 1, 'ino' => $inode, 'mode' => $mode, 'nlink' => 1, 'uid' => posix_getuid(), 'gid' => posix_getgid(), 'rdev' => 0, 'size' => 0, 'atime' => 0, 'mtime' => 0, 'ctime' => 0, 'blksize' => -1, 'blocks' => -1];
    }

    private function givenBack(string $line): void
    {
        file_put_contents(dirname((string) parse_url($this->path, PHP_URL_PATH)).'/'.self::GIVEN_BACK, $line."\n", FILE_APPEND);
    }

    private function modeOf(string $path): string
    {
        return (string) parse_url($path, PHP_URL_HOST);
    }

    /**
     * @return array<string, int>
     */
    private function replacedOnce(string $path): array
    {
        $mark = dirname((string) parse_url($path, PHP_URL_PATH)).'/'.self::REPLACED_MARK;

        if (is_file($mark)) {
            return $this->metadata(0o100600, 2);
        }

        touch($mark);

        return $this->metadata(0o100600, 3);
    }
}
