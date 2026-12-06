<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\TaskLabels;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(TaskLabels::class)]
final readonly class GitHubTaskLabels implements TaskLabels
{
    public function __construct(
        private GitHubLabelWrites $writes,
        private WatchedRepositories $repositories,
    ) {
    }

    #[Override]
    public function add(string $project, int $number, string $label): void
    {
        if ($number < 1) {
            throw new ForgeWriteFailed(sprintf('%d is no issue number.', $number));
        }

        try {
            $path = $this->repositories->addressOf($project)->path();
        } catch (ForgeReadFailed $unknown) {
            throw new ForgeWriteFailed($unknown->getMessage(), $unknown->getCode(), previous: $unknown);
        }

        $this->writes->add($path.'/issues/'.$number, $label);
    }
}
