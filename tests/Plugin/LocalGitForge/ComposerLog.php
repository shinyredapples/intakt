<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

// What the pinned Composer (2.11.1) prints when an install fails, taken from real runs: its exception box is cut hard at 80 columns, so a URL, and even the status, is split over lines.
final readonly class ComposerLog
{
    public const string PACKAGE = 'https://codeload.github.com/phpstan/phpstan/legacy.zip/0123456789012345678901234567890123456789';

    private const string HEAD = <<<'LOG'
        Installing dependencies from lock file (including require-dev)
        Verifying lock file contents can be installed on current platform.
        Package operations: 1 install, 0 updates, 0 removals
          - Downloading phpstan/phpstan (2.1.0)

        LOG;

    private const string USAGE = 'install [--prefer-source] [--prefer-dist] [--prefer-install PREFER-INSTALL] [--dry-run] [--download-only] [--] [<packages>...]';

    public static function answered(string $status, string $url = self::PACKAGE): string
    {
        return self::failedWith(sprintf('The "%s" file could not be downloaded (%s)', $url, $status));
    }

    public static function cutOff(string $url = self::PACKAGE): string
    {
        return self::failedWith(sprintf('curl error 18 while downloading %s: end of response with 990 bytes missing', $url));
    }

    public static function failedWith(string $message): string
    {
        return self::lineOnly($message)."\n\n".self::box($message);
    }

    // Without the box, because the reasons recorded on 2026-12-24 (issue #5968) end with this line.
    public static function lineOnly(string $message): string
    {
        return self::HEAD.'    Failed to download phpstan/phpstan from dist: '.$message;
    }

    public static function box(string $message): string
    {
        $blank = str_repeat(' ', 79);
        $lines = array_merge(...array_map(static fn (string $line): array => mb_str_split('' === $line ? ' ' : $line, 75), explode("\n", $message)));
        $framed = array_map(static fn (string $line): string => '  '.str_pad($line, 75).'  ', $lines);

        return "In CurlDownloader.php line 966:\n".implode("\n", [$blank, ...$framed, $blank])."\n\n".self::USAGE."\n\n";
    }
}
