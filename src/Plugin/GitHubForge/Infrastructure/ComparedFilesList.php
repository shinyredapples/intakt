<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use stdClass;

// Decoded as objects, because the associative decoding turns an object in place of the list into an empty or numbered list, which would show a head untouched.
final readonly class ComparedFilesList
{
    /**
     * @throws ForgeReadFailed
     */
    public static function check(string $comparison): void
    {
        $decoded = json_decode($comparison);
        if ($decoded instanceof stdClass && isset($decoded->files) && !is_array($decoded->files)) {
            throw new ForgeReadFailed('GitHub listed the compared files as something other than a list.');
        }
    }
}
