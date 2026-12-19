<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\VerdictPublication;

// Edited in place, because a hand-over's marker names the project, the change and the head, so a second hand-over of the same head at another limit finds the first one's comment, whose numbers would contradict the status written next.
final readonly class HandOverComments
{
    public function __construct(
        private PostedComments $comments,
        private PartIssueCalls $calls,
    ) {
    }

    // A verdict's comment is never edited, because its marker names its round, so the comment found is the one that round posted.
    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function rewriteWhereStale(PullRequestAddress $address, PublishedVerdict $verdict, string $marker): void
    {
        $comment = array_first([...$verdict->comments()]);
        if (VerdictPublication::HandOver !== $verdict->publication || null === $comment) {
            return;
        }

        foreach ($this->comments->postedWithAnotherText($address, $marker, $comment) as $id) {
            $this->calls->written('PATCH', $address->repositoryPath().'/issues/comments/'.$id, ['body' => PostedComments::marked($comment, $marker)]);
        }
    }
}
