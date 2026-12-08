<?php

declare(strict_types=1);

namespace Intakt\Gates;

use RuntimeException;

final readonly class GatesCache
{
    public const string VARIABLE = 'INTAKT_GATES_CACHE';

    public static function directory(): string
    {
        $named = getenv(self::VARIABLE);

        return is_string($named) && '' !== $named ? $named : sys_get_temp_dir().'/intakt-gates';
    }

    // Because PHPStan's result cache misses changes to its rules' helpers.
    public static function folderNamedAfterCode(string $analyser, string $sources): string
    {
        $files = glob($sources.'/*.php');

        if (false === $files || [] === $files) {
            throw new RuntimeException('No PHP file in '.$sources);
        }

        return self::directory().'/'.$analyser.'-'.hash('xxh128', implode('', array_map(self::hashOf(...), $files)));
    }

    public static function hashOf(string $file): string
    {
        $hash = @hash_file('xxh128', $file);

        return false === $hash ? throw new RuntimeException('Cannot read '.$file) : $hash;
    }
}
