<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// What Intakt's own open findings section replaced, so a description that differs from the reviewed one only by that section can be told from an edit.
interface OpenFindingsWrites
{
    // The description Intakt found when the publication under this token wrote exactly the given one; null for any other description, a single changed byte included.
    public function descriptionBefore(string $token, string $written): ?string;
}
