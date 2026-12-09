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
        // Not glob(), because a checkout folder may hold [, * or ? that glob() reads as a pattern.
        $names = @scandir($sources, SCANDIR_SORT_ASCENDING);
        $files = false === $names ? [] : array_values(array_filter(
            array_map(static fn (string $name): string => $sources.'/'.$name, $names),
            static fn (string $path): bool => str_ends_with($path, '.php') && !is_dir($path),
        ));

        if ([] === $files) {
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
