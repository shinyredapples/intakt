<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

// With a backtick run of every length GitHub reads as code, because then no run is left to enclose the reference.
final class UnrepairableReference
{
    public static function text(): string
    {
        $runs = array_map(static fn (int $length): string => str_repeat('`', $length), range(1, 80));

        return 'See <a href="https://github.com/symfony/ai/pull/12" title="'.implode(' ', $runs).'">x</a>';
    }
}
