<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CiStartNudges::class)]
final readonly class GitHubCiStartNudges implements CiStartNudges
{
    public function __construct(
        private PartIssueCalls $calls,
    ) {
    }

    // Closed and opened again, because GitHub starts the pull-request workflows on the reopening.
    #[Override]
    public function nudge(ChangeId $change): void
    {
        $path = PullRequestAddress::of($change)->pullRequestPath();

        $this->setState($path, 'closed');
        $this->setState($path, 'open');
    }

    private function setState(string $path, string $state): void
    {
        $answer = $this->calls->written('PATCH', $path, ['state' => $state]);

        if ($state !== ($answer['state'] ?? null)) {
            throw new ForgeWriteFailed(sprintf('GitHub answered the nudge of a pull request without it being %s.', $state));
        }
    }
}
