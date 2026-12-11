<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// Followed through the whole log, because the shared redaction (`Core/Platform/Contract/Redaction`) finds a key only from its begin line, so the body of a key opened before an excerpt would go out as it is.
enum PrivateKeyBlock
{
    case Open;
    case Closed;
    // The begin and end markers of the redaction's key shape, because only a block that shape replaces whole may start before the excerpt.
    private const string MARKER = '/-----(BEGIN|END) [A-Z ]*PRIVATE KEY-----/';

    /**
     * @throws ForgeReadFailed
     */
    public function after(string $line): self
    {
        if (false === preg_match_all(self::MARKER, $line, $markers)) {
            throw new ForgeReadFailed('GitHub answered a log line this forge cannot look for a private key in.');
        }

        // The last marker decides, because a begin inside an open block and an end outside one change nothing.
        return match (array_last($markers[1])) {
            null => $this,
            'BEGIN' => self::Open,
            default => self::Closed,
        };
    }
}
