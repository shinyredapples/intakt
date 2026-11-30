<?php

declare(strict_types=1);

namespace Intakt\Gates;

use UnexpectedValueException;

// Because many paths share the folders above them, each is given once; because the names given are held, and running out of memory cannot be caught, they are bounded.
final class FoldersOnce
{
    /** @var array<int|string, true> */
    private array $given = [];

    private int $bytes = 0;

    public function __construct(private readonly int $most, private readonly int $mostBytes)
    {
    }

    /**
     * @return list<string>
     *
     * @throws UnexpectedValueException
     */
    public function above(string $path): array
    {
        $folders = [];

        // Because a folder given before came with all the folders above it, the first such one ends the way up.
        for ($folder = dirname($path); '.' !== $folder && !isset($this->given[$folder]); $folder = dirname($folder)) {
            $this->given[$folder] = true;
            $this->bytes += strlen($folder);

            if (count($this->given) > $this->most || $this->bytes > $this->mostBytes) {
                throw new UnexpectedValueException('more folders than the fingerprint holds');
            }

            $folders[] = $folder;
        }

        return $folders;
    }
}
