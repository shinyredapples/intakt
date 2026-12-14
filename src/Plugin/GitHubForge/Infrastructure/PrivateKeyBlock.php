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
    private const string EDGE = '/(?=(?<begin>'.Redaction::PRIVATE_KEY_BEGIN.')|(?<end>'.Redaction::PRIVATE_KEY_END.'))/';

    // Counted apart from the edges, because a begin line whose shape a control sequence broke still holds these words of redaction's edge shapes.
    public const string LABEL = 'PRIVATE KEY';

    private bool $open = false;

    // Tells whether the line starts inside a block. A line the scan fails on, or one that names a private key more often than it holds edges, opens one, because a control sequence can eat part of an edge's shape and the excerpt is withheld then.
    public function startsInside(string $line, string $visible): bool
    {
        $inside = $this->open;
        $edges = $this->edgesIn($line, $visible);
        if (null === $edges) {
            $this->open = true;

            return true;
        }

        $beginEnds = -1;
        $lastEndStarts = -1;
        foreach ($edges as $edge) {
            if (null !== $edge['begin'][0]) {
                $beginEnds = $edge['begin'][1] + strlen($edge['begin'][0]);
            }
            if (null !== $edge['end'][0]) {
                $lastEndStarts = $edge['end'][1];
            }
        }

        // A begin line stays open unless an end line starts after it ended, as redaction reads it: an end line that shares the begin line's last dashes does not close it, and one line can end a block and open the next.
        if (0 <= $beginEnds) {
            $this->open = $lastEndStarts < $beginEnds;
        } elseif (0 <= $lastEndStarts) {
            $this->open = false;
        }

        return $inside;
    }

    // Null on a failed scan or on more key labels in the line, as the log holds it or without its terminal controls, than edges in its visible text, because either can hide a begin line.
    /**
     * @return list<array{begin: array{string|null, int}, end: array{string|null, int}}>|null
     */
    private function edgesIn(string $line, string $visible): ?array
    {
        $found = preg_match_all(self::EDGE, $visible, $edges, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        return false === $found || max(substr_count($line, self::LABEL), substr_count($visible, self::LABEL)) > $found ? null : $edges;
    }
}
