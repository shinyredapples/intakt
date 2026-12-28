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
}
