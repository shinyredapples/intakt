<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\PathNotInCheckout;
use Intakt\Core\Review\Contract\PathOutsideCheckout;

// One home for reading a touched file at the head, because the quote check, the nearest lines and the settled code must skip the same paths.
final readonly class CheckedOutFile
{
    private const int FILE_TYPE = 0o170000;
    private const int REGULAR_FILE = 0o100000;

    public static function contentOf(Checkout $checkout, string $path): ?string
    {
        $real = self::realPathOf($checkout, $path);

        return null === $real ? null : self::readSameRegularFile($real, self::wholeContent(...));
    }

    public static function contentBehindNoLinkOf(Checkout $checkout, string $path): ?string
    {
        $real = self::realPathBehindNoLinkOf($checkout, $path);

        return null === $real ? null : self::readSameRegularFile($real, self::wholeContent(...));
    }

    // Streamed from the handle that was checked, so a file larger than the memory limit is hashed without being read whole and a file swapped after the check is never hashed in its place.
    public static function hashBehindNoLinkOf(Checkout $checkout, string $path, string $algorithm): ?string
    {
        $real = self::realPathBehindNoLinkOf($checkout, $path);

        return null === $real ? null : self::readSameRegularFile($real, static function ($handle) use ($algorithm): string {
            $context = hash_init($algorithm);
            hash_update_stream($context, $handle);

            return hash_final($context);
        });
    }

    // Declared for a regular file at exactly this path, NotFound only when nothing is there, and Uncertain for anything else (a directory, a link or a path under one, a path outside the checkout), because none of them settles whether the file exists.
    public static function existenceOf(Checkout $checkout, string $path): DeclarationSearch
    {
        try {
            $real = $checkout->resolve($path);
        } catch (PathNotInCheckout) {
            return DeclarationSearch::NotFound;
        } catch (PathOutsideCheckout) {
            return DeclarationSearch::Uncertain;
        }

        if ($checkout->relative($real) !== $path) {
            return DeclarationSearch::Uncertain;
        }

        return null === self::readSameRegularFile($real, static fn (): string => '') ? DeclarationSearch::Uncertain : DeclarationSearch::Declared;
    }

    private static function realPathOf(Checkout $checkout, string $path): ?string
    {
        try {
            return $checkout->resolve($path);
        } catch (PathNotInCheckout|PathOutsideCheckout) {
            // Skipped, because a deleted file is only in the diff and a path outside the checkout is never read.
            return null;
        }
    }

    /**
     * @param resource $handle
     */
    private static function wholeContent($handle): string|false
    {
        return stream_get_contents($handle);
    }

    // Warnings silenced, because a file that went or turned unreadable after it was resolved gives nothing rather than an error.
    /**
     * @param Closure(resource): (string|false) $read
     */
    private static function readSameRegularFile(string $real, Closure $read): ?string
    {
        set_error_handler(static fn (): bool => true);

        try {
            return self::readOpenedRegularFile($real, $read);
        } finally {
            restore_error_handler();
        }
    }

    // Nothing for a path that is a symbolic link or lies under one, because the link's target is another file, which the diff may not touch, and its text would be shown under the link's name.
    private static function realPathBehindNoLinkOf(Checkout $checkout, string $path): ?string
    {
        $real = self::realPathOf($checkout, $path);

        return null !== $real && $checkout->relative($real) === $path ? $real : null;
    }

    // Opened once and read only when the open file is the regular file just checked, because a file swapped for a link after the check would show the link's target.
    /**
     * @param Closure(resource): (string|false) $read
     */
    private static function readOpenedRegularFile(string $real, Closure $read): ?string
    {
        clearstatcache(true, $real);
        $checked = lstat($real);

        if (false === $checked || self::REGULAR_FILE !== ($checked['mode'] & self::FILE_TYPE)) {
            return null;
        }

        $handle = fopen($real, 'rb');

        if (false === $handle) {
            return null;
        }

        try {
            $opened = fstat($handle);

            if (false === $opened || $opened['dev'] !== $checked['dev'] || $opened['ino'] !== $checked['ino']) {
                return null;
            }

            $read = $read($handle);

            return false === $read ? null : $read;
        } finally {
            fclose($handle);
        }
    }
}
