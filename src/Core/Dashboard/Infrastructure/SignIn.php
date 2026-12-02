<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// Plain tests of the whole text in every percent-decoding, so no shape decides: an @ with a colon or a slash anywhere, or a ? or # with a colon that no space follows, a .git or a =, or a ? or # after a dot or // in one word. Decoded, any colon counts, since its space may be part of a path.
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

        return false !== strpbrk($text, '?#') && (0 !== preg_match($query, $text) || 0 !== preg_match('~(?://|\.)[^\s?#]*[?#]\S~', $text));
    }
}
