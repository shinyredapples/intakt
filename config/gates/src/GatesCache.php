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

    // Because PHPStan's result cache misses changes to helpers of Intakt's rules, and CI may restore a cache built by other gate code.
    public static function folderNamedAfterCode(string $analyser, string $sources): string
    {
        $context = hash_init('xxh128');
        $files = glob($sources.'/*.php');

        foreach (false === $files ? [] : $files as $file) {
            $hash = @hash_file('xxh128', $file);

            if (false === $hash) {
                throw new RuntimeException('Cannot read '.$file);
            }

            hash_update($context, $hash.basename($file)."\0");
        }

        return self::directory().'/'.$analyser.'-'.hash_final($context);
    }
}
