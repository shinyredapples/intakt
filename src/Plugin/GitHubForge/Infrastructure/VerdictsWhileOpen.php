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
    // A full commit hash of either object format, because anything else names no head the verdict could be compared with.
    private const string COMMIT_HASH = '/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/D';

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
        [$state, $current] = $this->readBeforeTheVerdict(PullRequestAddress::of($change), $verdict->headCondition);
        $head = $verdict->head->hash;
        if (BranchChangeState::Open !== $state) {
            $this->logger->info('The pull request {change} is {state}, so the verdict on {head} is not published.', ['change' => $change->value, 'state' => $state->value, 'head' => $head]);

            return false;
        }

        if (null !== $current && strtolower($head) !== $current) {
            $this->logger->info('The pull request {change} no longer stands at {head}, so the answer on it is not published.', ['change' => $change->value, 'head' => $head]);

            return false;
        }

        $post();

        return true;
    }

    // A failed write, because the publication is what failed, and its delivery is tried again as after a refused post. The head is read only for a publication that needs it, so an answer without one fails no other verdict.
    /**
     * @return array{BranchChangeState, ?string}
     *
     * @throws ForgeWriteFailed
     */
    private function readBeforeTheVerdict(PullRequestAddress $address, HeadCondition $condition): array
    {
        try {
            $pull = $this->pulls->pullAt($address);

            return [$address->stateIn($pull), HeadCondition::MustBeCurrent === $condition ? $this->headIn($pull, $address) : null];
        } catch (ForgeReadFailed $failure) {
            throw new ForgeWriteFailed('The pull request could not be read before the verdict: '.$failure->getMessage(), 0, $failure);
        }
    }

    // Checked, because the answer is untrusted, and a head that is missing or no commit hash is no sign that the change moved.
    /**
     * @param array<mixed> $pull
     *
     * @throws ForgeReadFailed
     */
    private function headIn(array $pull, PullRequestAddress $address): string
    {
        $head = $pull['head'] ?? null;
        $sha = is_array($head) ? ($head['sha'] ?? null) : null;
        if (!is_string($sha) || 1 !== preg_match(self::COMMIT_HASH, strtolower($sha))) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of pull request #%d without a commit hash of its head.', $address->number));
        }

        return strtolower($sha);
    }
}
