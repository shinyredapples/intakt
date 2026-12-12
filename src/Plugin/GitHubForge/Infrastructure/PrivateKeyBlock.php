<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Platform\Contract\Redaction;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Follows private key blocks from the first line of the log, because a block can open long before the lines an excerpt keeps.
#[Exclude]
final class PrivateKeyBlock
{
    // Each edge is matched inside a lookahead, because an end line and a begin line can share one run of dashes and neither may use it up.
    private const string EDGE = '/(?=(?<begin>'.Redaction::PRIVATE_KEY_BEGIN.')|'.Redaction::PRIVATE_KEY_END.')/';

    private bool $open = false;

    // Tells whether the line starts inside a block, a line the scan fails on counting as inside, because it may hold a begin line and the excerpt is withheld then.
    public function startsInside(string $visible): bool
    {
        $inside = $this->open;
        $found = preg_match_all(self::EDGE, $visible, $edges, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        if (false === $found) {
            $this->open = true;

            return true;
        }

        // The last edge of a line decides, because one line can end a block and open the next.
        if (0 < $found) {
            $this->open = null !== array_last($edges)['begin'];
        }

        return $inside;
    }
}
