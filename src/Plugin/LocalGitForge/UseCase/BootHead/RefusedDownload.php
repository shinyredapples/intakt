<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\BootHead;

use Uri\Rfc3986\Uri;

// Reads Composer's own words for the failure that ended an install; the head's code can write them too, so a match may only buy a retry and never decide the boot (issue #5968).
final readonly class RefusedDownload
{
    private const string REFUSED_STATUS = '(?:429|5\d\d)\b';

    // Matched from the first word, so a failure that only quotes a refused download is none.
    private const array PATTERNS = [
        '~^The "(https?://[^"\s]+)" file could not be downloaded \(HTTP/[\d.]+ '.self::REFUSED_STATUS.'~',
        // curl's codes for a host or proxy that was not found, not reached, too slow, cut the connection or ended the transfer early; not a tunnel refused with any other status, because that is a host the job may not reach and no retry changes it.
        '~^curl error (?:5|6|7|16|18|28|35|52|55|56|92) while downloading (https?://\S+): (?!CONNECT tunnel failed, response (?!'.self::REFUSED_STATUS.'))~',
        // From git, because a package without an archive is cloned.
        '~^Failed to (?:execute git|clone) .*fatal: unable to access \'(https?://[^\'\s]+)\': (?:(?:The requested URL returned error:|CONNECT tunnel failed, response) '.self::REFUSED_STATUS.'|Could not resolve |Failed to connect to |Recv failure|Send failure|Empty reply from server|(?:Operation|Connection|SSL connection) time)~s',
    ];

    /**
     * @param list<string> $registryHosts
     */
    public static function endedInstall(string $log, array $registryHosts): bool
    {
        $url = self::refusedUrlIn(self::finalFailureIn($log));

        return null !== $url && in_array(Uri::parse($url)?->getHost(), $registryHosts, true);
    }

    // The last exception box, because Composer prints it for the failure that ended the install while an earlier line may name a download it recovered from; without a box, the last line.
    private static function finalFailureIn(string $log): string
    {
        if (0 < preg_match_all('/^In [^\n]+ line [^\n]+:\n((?: {2}[^\n]*(?:\n|\z))+)/m', $log, $boxes)) {
            return self::unwrapped(array_last($boxes[1]) ?? '');
        }

        $lines = explode("\n", rtrim($log));

        return (string) preg_replace('/^\s*Failed to download \S+ from (?:dist|source): /', '', array_last($lines));
    }

    // Joined without a separator, because the box cuts a long line hard at the terminal's width, also inside a URL or a status, and pads each piece with two spaces on both sides.
    private static function unwrapped(string $box): string
    {
        return ltrim((string) preg_replace('/^ {2}(.*?)(?: {2})?(?:\n|\z)/m', '$1', $box));
    }

    private static function refusedUrlIn(string $failure): ?string
    {
        foreach (self::PATTERNS as $pattern) {
            if (1 === preg_match($pattern, $failure, $match)) {
                return $match[1];
            }
        }

        return null;
    }
}
