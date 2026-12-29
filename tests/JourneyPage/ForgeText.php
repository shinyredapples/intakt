<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

final readonly class ForgeText
{
    private const string MARKDOWN_PUNCTUATION = '\\`*_{}[]()#+-.!:|"\'$>';

    // Forge text stays literal (no comment, journey marker or Markdown); kramdown cannot backslash-escape `~` or `&`, so they become entities, and each single pass never rewrites its own output.
    public function literal(string $text): string
    {
        return strtr(trim($text), ["\r\n" => ' ', "\r" => ' ', "\n" => ' '])
            |> (static fn (string $flat): string => addcslashes($flat, self::MARKDOWN_PUNCTUATION))
            |> (static fn (string $escaped): string => strtr($escaped, ['&' => '&amp;', '<' => '&lt;', '~' => '&#126;']));
    }
}
