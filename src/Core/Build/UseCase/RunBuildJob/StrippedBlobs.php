<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use HashContext;

// The hash of each blob `git cat-file --batch` prints, whitespace left out, hashed as git prints it, so a blob of any size never sits in memory whole and reflowing a line changes nothing.
final readonly class StrippedBlobs
{
    // The longest header the pattern takes (a SHA-256 id, the type and a size of 18 digits), so a longer line is no header git wrote.
    private const int MOST_HEADER = 88;

    private const string HEADER = '/^(?:[0-9a-f]{40}|[0-9a-f]{64}) blob (\d{1,18})$/D';

    /**
     * @param iterable<string> $output
     *
     * @return list<string>|null one hash per blob in the order git printed them, or null for output that is not blobs
     */
    public function hashesOf(iterable $output): ?array
    {
        $hashes = [];
        $held = '';
        $context = null;
        $left = 0;

        foreach ($output as $chunk) {
            $held .= $chunk;

            while ('' !== $held) {
                if ($context instanceof HashContext) {
                    // The line break git prints after the blob is counted with it; as whitespace it is left out anyway.
                    $part = substr($held, 0, $left);
                    hash_update($context, $this->stripped($part));
                    $left -= strlen($part);
                    $held = substr($held, strlen($part));

                    if (0 === $left) {
                        $hashes[] = hash_final($context);
                        $context = null;
                    }

                    continue;
                }

                $end = strpos($held, "\n");

                if (false === $end) {
                    if (strlen($held) > self::MOST_HEADER) {
                        return null;
                    }

                    continue 2;
                }

                if (1 !== preg_match(self::HEADER, substr($held, 0, $end), $header)) {
                    return null;
                }

                $context = hash_init('sha256');
                $left = (int) $header[1] + 1;
                $held = substr($held, $end + 1);
            }
        }

        return !$context instanceof HashContext && '' === $held ? $hashes : null;
    }

    public function hashOfNoBlob(): string
    {
        return hash('sha256', '');
    }

    private function stripped(string $text): string
    {
        return (string) preg_replace('/\s+/', '', $text);
    }
}
