<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

interface ChangeTexts
{
    // The title and body as the forge shows them now, because a person may have edited what the builder wrote.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function publishedOf(string $project, ChangeId $change): ChangeText;
}
