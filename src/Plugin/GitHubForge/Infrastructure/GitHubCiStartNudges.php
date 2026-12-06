<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\CiStartNudge;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use JsonException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CiStartNudges::class)]
final readonly class GitHubCiStartNudges implements CiStartNudges
{
    // Twice, because a refused reopening leaves the contributor's pull request closed and a single transient refusal must not hand it over.
    private const int REOPEN_TRIES = 2;

    public function __construct(
        private PartIssueCalls $calls,
    ) {
    }

    // Closed and opened again, because GitHub starts the pull-request workflows on the reopening.
    #[Override]
    public function nudge(OpenChange $head): CiStartNudge
    {
        $path = PullRequestAddress::of($head->id)->pullRequestPath();
        $pull = $this->pullRequest($path);

        if ('open' !== $pull['state']) {
            return CiStartNudge::NotOpen;
        }

        if ($head->head->hash !== $pull['head']) {
            return CiStartNudge::HeadMoved;
        }

        return $this->closedAndReopened($path);
    }

    // Checked against its shape, because a forge answer is untrusted and a missing state or head must not read as open on the expected head.
    /**
     * @return array{state: string, head: string}
     *
     * @throws ForgeReadFailed
     */
    private function pullRequest(string $path): array
    {
        try {
            $pull = json_decode($this->calls->readInPlace($path, [])->body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered a pull request with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        $state = is_array($pull) ? ($pull['state'] ?? null) : null;
        $head = is_array($pull) && is_array($pull['head'] ?? null) ? ($pull['head']['sha'] ?? null) : null;

        return is_string($state) && is_string($head) ? ['state' => $state, 'head' => $head] : throw new ForgeReadFailed('GitHub answered a pull request without its state or head.');
    }

    private function closedAndReopened(string $path): CiStartNudge
    {
        try {
            $this->setState($path, 'closed');
        } catch (ForgeWriteFailed|ForgeRateLimited $failed) {
            // Opened again before the failure is raised, because GitHub may have stored a close it answered with a server error.
            return $this->reopened($path) ? throw $failed : CiStartNudge::LeftClosed;
        }

        return $this->reopened($path) ? CiStartNudge::Sent : CiStartNudge::LeftClosed;
    }

    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function setState(string $path, string $state): void
    {
        $answer = $this->calls->written('PATCH', $path, ['state' => $state]);

        if ($state !== ($answer['state'] ?? null)) {
            throw new ForgeWriteFailed(sprintf('GitHub answered the nudge of a pull request without it being %s.', $state));
        }
    }

    private function reopened(string $path): bool
    {
        for ($try = 1; $try <= self::REOPEN_TRIES; ++$try) {
            try {
                $this->setState($path, 'open');

                return true;
            } catch (ForgeWriteFailed|ForgeRateLimited) {
                continue;
            }
        }

        return false;
    }
}
