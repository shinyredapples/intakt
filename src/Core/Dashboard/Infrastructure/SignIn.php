<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// Whole-text tests in every percent-decoding, so no shape decides: an @ with a colon or slash, a ? or # with a colon no space follows, a .git or =, or a ? or # after a / or a dot in one word. Decoded, any colon counts, since its space may be part of a path.
final readonly class SignIn
{
    public static function mayBeIn(string $text): bool
    {
        $query = '~:\S|=|\.git~i';
        for ($round = 0; $round < 8; ++$round) {
            if (self::shows(strtr($text, ['＠' => '@', '﹫' => '@', '：' => ':', '／' => '/', '？' => '?', '＃' => '#']), $query)) {
                return true;
            }

            $decoded = rawurldecode($text);
            if ($decoded === $text) {
                return false;
            }

            [$text, $query] = [$decoded, '~[:=]|\.git~i'];
        }

        return true;
    }

    private static function shows(string $text, string $query): bool
    {
        if (str_contains($text, '@') && false !== strpbrk($text, ':/')) {
            return true;
        }

        return false !== strpbrk($text, '?#') && (0 !== preg_match($query, $text) || 0 !== preg_match('~[/.][^\s?#]*[?#]~', $text));
    }
}
