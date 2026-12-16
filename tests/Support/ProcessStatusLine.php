<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

// The deploy supervision tests' one reading of a process's status line in /proc; a zombie runs nothing, so it is not live. Read through the global function, so a test that overrides file_get_contents in the supervisor's namespace still sees the real process.
final class ProcessStatusLine
{
    public static function isLive(int $pid): bool
    {
        $state = self::fields($pid)[0] ?? null;

        return null !== $state && 'Z' !== $state;
    }

    public static function isZombie(int $pid): bool
    {
        return 'Z' === (self::fields($pid)[0] ?? null);
    }

    public static function parentOf(int $pid): int
    {
        return (int) (self::fields($pid)[1] ?? 0);
    }

    public static function leadsItsOwnGroup(int $pid): bool
    {
        $fields = self::fields($pid);

        return isset($fields[2]) && (int) $fields[2] === $pid;
    }

    // The command name may hold spaces and parentheses, so the fields are read after its last parenthesis.
    /**
     * @return list<string>
     */
    private static function fields(int $pid): array
    {
        $stat = $pid > 0 ? @file_get_contents(sprintf('/proc/%d/stat', $pid)) : false;

        return false === $stat ? [] : explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
    }
}
