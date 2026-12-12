<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Follows private key blocks from the first line of the log, because a block can open long before the lines an excerpt keeps.
#[Exclude]
final class PrivateKeyBlock
{
    // The edges redaction looks for, because only a block it would find by its begin line matters here.
    private const string EDGE = '/-----(BEGIN|END) [A-Z ]*PRIVATE KEY-----/';

    private bool $open = false;

    public function isOpen(): bool
    {
        return $this->open;
    }

    // The last edge of a line decides, because one line can end a block and open the next.
    public function read(string $visible): void
    {
        $found = preg_match_all(self::EDGE, $visible, $edges);
        // A failed scan counts as open, because a line that cannot be read may hold a begin line and the excerpt is withheld then.
        if (false === $found) {
            $this->open = true;

            return;
        }

        if (0 < $found) {
            $this->open = 'BEGIN' === array_last($edges[1]);
        }
    }
}
