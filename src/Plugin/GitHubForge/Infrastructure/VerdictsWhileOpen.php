<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\VerdictPublication;
use Psr\Log\LoggerInterface;

// Read right before the first write, because a verdict on a pull request merged or closed since its review was picked is one nobody acts on, and a status asking for changes would stand on a merged head.
final readonly class VerdictsWhileOpen
{
    public function __construct(
        private GitHubCiStartNudges $pulls,
        private LoggerInterface $logger,
    ) {
    }

    // False when nothing was posted, so the caller records no publication the pull request does not show.
    /**
     * @param Closure(): void $post
     *
     * @throws ForgeWriteFailed
     */
    public function posted(ChangeId $change, PublishedVerdict $verdict, Closure $post): bool
    {
        return VerdictPublication::Verdict === $verdict->publication
            ? $this->postedWhileOpen($change, $verdict->head, $post)
            : $this->postedOnCurrentHead($change, $verdict->head, $post);
    }

    /**
     * @param Closure(): void $post
     *
     * @throws ForgeWriteFailed
     */
    private function postedWhileOpen(ChangeId $change, CommitId $head, Closure $post): bool
    {
        $state = $this->stateBeforeTheVerdict(PullRequestAddress::of($change));
        if (BranchChangeState::Open !== $state) {
            $this->logger->info('The pull request {change} is {state}, so the verdict on {head} is not published.', ['change' => $change->value, 'state' => $state->value, 'head' => $head->hash]);

            return false;
        }

        $post();

        return true;
    }

    // As postedWhileOpen(), and only while the head is still the pull request's current one, because a hand-over answers for that head alone and a later push starts a new answer.
    /**
     * @param Closure(): void $post
     *
     * @throws ForgeWriteFailed
     */
    private function postedOnCurrentHead(ChangeId $change, CommitId $head, Closure $post): bool
    {
        [$state, $current] = $this->stateAndHeadBeforeTheVerdict(PullRequestAddress::of($change));
        if (BranchChangeState::Open !== $state || $head->hash !== $current) {
            $this->logger->info('The pull request {change} is {state} at {current}, so the hand-over of {head} is not published.', ['change' => $change->value, 'state' => $state->value, 'current' => $current, 'head' => $head->hash]);

            return false;
        }

        $post();

        return true;
    }

    // A failed write, because the publication is what failed, and its delivery is tried again as after a refused post.
    private function stateBeforeTheVerdict(PullRequestAddress $address): BranchChangeState
    {
        try {
            return $this->pulls->stateAt($address);
        } catch (ForgeReadFailed $failure) {
            throw new ForgeWriteFailed('The pull request could not be read before the verdict: '.$failure->getMessage(), 0, $failure);
        }
    }

    /**
     * @return array{BranchChangeState, ?string}
     */
    private function stateAndHeadBeforeTheVerdict(PullRequestAddress $address): array
    {
        try {
            return $this->pulls->stateAndHeadAt($address);
        } catch (ForgeReadFailed $failure) {
            throw new ForgeWriteFailed('The pull request could not be read before the hand-over: '.$failure->getMessage(), 0, $failure);
        }
    }
}
