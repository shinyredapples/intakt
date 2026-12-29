<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// What Intakt's own open findings section replaced, so a description that differs from the reviewed one only by that section can be told from an edit.
interface OpenFindingsWrites
{
    // Null unless the publication under this token wrote exactly the given description, because a single byte a person changed must count as an edit.
    /**
     * @throws OpenFindingsStillBeingWritten
     */
    public function descriptionBefore(string $token, string $written): ?string;

    // For a write from before the head's next review reads the description, because a person who restored the text since and then pastes the section back would pass for Intakt. True when a write was recorded, because the caller must then read the description again: the write may be newer than the read.
    /**
     * @throws OpenFindingsStillBeingWritten
     */
    public function forget(string $token): bool;
}
