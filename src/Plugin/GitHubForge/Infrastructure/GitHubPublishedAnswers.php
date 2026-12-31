<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\PostedOwnerRequest;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Override;

// The same reads the publication makes before it posts, through the same classes, so what counts as shown here is what a delivery would skip; read without the verdict lock because nothing is posted, and a delivery rechecks under it.
final readonly class GitHubPublishedAnswers implements PublishedAnswers
{
    public function __construct(
        private PostedComments $comments,
        private PublishedStatuses $statuses,
        private GitHubAppSetting $app,
    ) {
    }

    #[Override]
    public function arePublished(ChangeId $change, PublishedVerdict $verdict): bool
    {
        if (!$this->app->whenConfigured(static fn (): bool => true)) {
            return true;
        }

        $address = PullRequestAddress::of($change);
        $marked = [sprintf(GitHubForge::VERDICT_MARKER, $verdict->token->value) => [...$verdict->comments()]];

        return [] === $this->comments->bodiesNotYetPosted($address, $marked, $verdict->statusPublication) && [] === $this->statuses->notYetPublished($address, $verdict);
    }

    #[Override]
    public function headAskedAbout(ChangeId $change, string $decision): ?CommitId
    {
        if (!$this->app->whenConfigured(static fn (): bool => true)) {
            return null;
        }

        $posted = $this->comments->ownCommentWith(PullRequestAddress::of($change), new OwnerDecisionMarker($decision, 1)->marks(...));

        return null === $posted ? null : OwnerDecisionMarker::headNamedIn($posted);
    }

    #[Override]
    public function requestPostedAbout(ChangeId $change, CommitId $head): ?PostedOwnerRequest
    {
        if (!$this->app->whenConfigured(static fn (): bool => true)) {
            return null;
        }

        $marker = new OwnerAskMarker($head, 1);
        $posted = $this->comments->ownCommentWith(PullRequestAddress::of($change), $marker->marks(...));

        return null === $posted ? null : new PostedOwnerRequest($marker->raisedByIn($posted));
    }
}
