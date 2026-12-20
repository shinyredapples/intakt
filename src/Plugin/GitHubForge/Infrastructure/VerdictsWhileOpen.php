<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Closure;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadCondition;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Psr\Log\LoggerInterface;

// Read right before the first write, because a verdict on a pull request merged or closed since its review was picked is one nobody acts on, and a status asking for changes would stand on a merged head. A publication that needs the current head reads it in the same answer.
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
    public function postedWhileOpen(ChangeId $change, PublishedVerdict $verdict, Closure $post): bool
    {
        $pull = $this->pullBeforeTheVerdict(PullRequestAddress::of($change));
        $head = $verdict->head->hash;
        $state = PullRequestAddress::of($change)->stateIn($pull);
        if (BranchChangeState::Open !== $state) {
            $this->logger->info('The pull request {change} is {state}, so the verdict on {head} is not published.', ['change' => $change->value, 'state' => $state->value, 'head' => $head]);

            return false;
        }

        if (HeadCondition::MustBeCurrent === $verdict->headCondition && $head !== $this->headOf($pull)) {
            $this->logger->info('The pull request {change} no longer stands at {head}, so the answer on it is not published.', ['change' => $change->value, 'head' => $head]);

            return false;
        }

        $post();

        return true;
    }

    // A failed write, because the publication is what failed, and its delivery is tried again as after a refused post.
    /**
     * @return array<mixed>
     *
     * @throws ForgeWriteFailed
     */
    private function pullBeforeTheVerdict(PullRequestAddress $address): array
    {
        try {
            $pull = $this->pulls->pullAt($address);
            $address->stateIn($pull);

            return $pull;
        } catch (ForgeReadFailed $failure) {
            throw new ForgeWriteFailed('The pull request could not be read before the verdict: '.$failure->getMessage(), 0, $failure);
        }
    }

    /**
     * @param array<mixed> $pull
     */
    private function headOf(array $pull): ?string
    {
        $head = $pull['head'] ?? null;
        $sha = is_array($head) ? ($head['sha'] ?? null) : null;

        return is_string($sha) ? strtolower($sha) : null;
    }
}
