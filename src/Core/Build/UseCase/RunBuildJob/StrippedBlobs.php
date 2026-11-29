<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

// Whitespace left out, line breaks included, because reflowing a line changes no content.
final readonly class StrippedBlobs
{
    /**
     * @param iterable<string> $output
     *
     * @return list<string>|null
     */
    public function hashesOf(iterable $output): ?array
    {
        $hashes = [];
        $stream = BlobStream::begun();

        foreach ($output as $chunk) {
            $stream = $stream->fed($chunk);

            if ($stream->broken) {
                return null;
            }

            array_push($hashes, ...$stream->hashes);
        }

        return $stream->ended() ? $hashes : null;
    }

    public function hashOfNoBlob(): string
    {
        return BlobStream::hashOfNoBlob();
    }
}
