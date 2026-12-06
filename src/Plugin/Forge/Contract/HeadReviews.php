<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

interface HeadReviews
{
    // Only reviews of this exact head with a text, and none Intakt wrote itself, because a review of an older head says nothing about the work that is there now and the loop's own findings come from its rounds.
    /**
     * @return list<HeadReview>
     *
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     */
    public function writtenOn(string $project, ChangeId $change, CommitId $head): array;
}
