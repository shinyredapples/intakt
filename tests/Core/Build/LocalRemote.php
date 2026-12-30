<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use LogicException;

// The one GitHub address a test may swap for a local repository, so a build of any other address fails instead of passing on the local one.
final readonly class LocalRemote
{
    public const string GITHUB = 'https://github.com/acme/alpha';

    // With `.git` too, because the landing names the same repository by its push address.
    public static function standingFor(string $address, string $repository): string
    {
        return in_array($address, [self::GITHUB, self::GITHUB.'.git'], true) ? $repository : throw new LogicException('Only the address '.self::GITHUB.' has a local stand-in, not '.$address);
    }
}
