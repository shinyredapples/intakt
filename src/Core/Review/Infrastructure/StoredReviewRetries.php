<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Core\Review\Contract\ReviewRetries;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Plugin\Forge\Contract\CommitId;

// The newest published round of the head decides, not the newest round of the change, because a later round of another head or an unpublished retry of this one must not hide the verdict this head carries on the forge.
final readonly class StoredReviewRetries implements ReviewRetries
{
    public function __construct(private ReviewRounds $rounds)
    {
    }

    public function verdictAt(string $project, string $change, CommitId $head): HeadVerdict
    {
        $published = array_find(
            $this->rounds->ofEverySpelling($project, $change),
            static fn (ReviewRound $round): bool => $round->headHash() === $head->hash && $round->publishedAt() instanceof DateTimeImmutable,
        );

        return $published instanceof ReviewRound ? HeadVerdict::published($published->publishedStatus()) : HeadVerdict::unpublished();
    }
}
