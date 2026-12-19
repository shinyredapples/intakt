<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\VerdictPublication;
use JsonException;

// Read from the commit's combined status, which holds the newest status of each context, because a hand-over caught up on every pass must find the status an earlier pass wrote and write none again.
final readonly class ShownReviewStatus
{
    public function __construct(
        private PartIssueCalls $calls,
    ) {
    }

    // A verdict's status is always written, because a redelivered verdict posting it again changes nothing a reader sees; only a hand-over reads first.
    /**
     * @param Closure(): void $write
     *
     * @throws ForgeWriteFailed
     */
    public function writeUnlessShown(PullRequestAddress $address, PublishedVerdict $verdict, Closure $write): void
    {
        if (VerdictPublication::Verdict === $verdict->publication || !$this->shows($address, $verdict)) {
            $write();
        }
    }

    // A failed or malformed read fails the publication, because a status that could not be read is no proof that it is missing, and the retry reads again.
    /**
     * @throws ForgeWriteFailed
     */
    private function shows(PullRequestAddress $address, PublishedVerdict $verdict): bool
    {
        $statuses = $this->statusesAt($address, $verdict)['statuses'] ?? null;
        if (!is_array($statuses)) {
            throw new ForgeWriteFailed('GitHub answered the read of the head\'s statuses without a list of statuses.');
        }

        return array_any($statuses, static fn (mixed $status): bool => is_array($status)
            && GitHubForge::STATUS_CONTEXT === ($status['context'] ?? null)
            && $verdict->status->value === ($status['state'] ?? null)
            && $verdict->description === ($status['description'] ?? null));
    }

    /**
     * @return array<mixed>
     *
     * @throws ForgeWriteFailed
     */
    private function statusesAt(PullRequestAddress $address, PublishedVerdict $verdict): array
    {
        try {
            $combined = json_decode($this->calls->readInPlace($address->repositoryPath().'/commits/'.$verdict->head->hash.'/status', ['per_page' => 100])->body, true, flags: JSON_THROW_ON_ERROR);
        } catch (ForgeReadFailed|JsonException $failure) {
            throw new ForgeWriteFailed('The head\'s statuses could not be read before the hand-over: '.$failure->getMessage(), 0, $failure);
        }

        return is_array($combined) ? $combined : throw new ForgeWriteFailed('GitHub answered the read of the head\'s statuses with something other than an object.');
    }
}
