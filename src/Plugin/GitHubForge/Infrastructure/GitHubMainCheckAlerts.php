<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(MainCheckAlerts::class)]
final readonly class GitHubMainCheckAlerts implements MainCheckAlerts
{
    private const string LABEL = 'intakt:slow-main-check';

    private MarkedIssues $issues;

    public function __construct(
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        GitHubMoments $moments,
        #[Autowire(env: 'GITHUB_APP_ID')]
        string $appId,
    ) {
        $this->issues = new MarkedIssues($calls, $moments, $appId);
    }

    #[Override]
    public function publish(string $project, MainCheckAlert $alert, ?int $recorded): int
    {
        $path = $this->repositories->addressOf($project)->path().'/issues';
        $mark = $this->markOf($project);
        $fields = ['title' => $alert->title, 'body' => $mark->under($alert->body)];
        $standing = $this->issues->standing($path, $mark, $recorded);

        return null === $standing ? $this->issues->filed($path, $mark, $fields) : $this->updated($path.'/'.$standing, $standing, $fields);
    }

    // Hashed, because two projects may share a repository and a name could close the HTML comment.
    private function markOf(string $project): IssueMark
    {
        return new IssueMark(self::LABEL, '<!-- intakt:slow-main-check:'.hash('sha256', $project).' -->');
    }

    /**
     * @param array{title: string, body: string} $fields
     *
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function updated(string $url, int $standing, array $fields): int
    {
        $issue = $this->calls->written('PATCH', $url, $fields);

        // Open too, because an alert closed since the lookup would count as reported while no open issue names the slow run.
        if (($issue['number'] ?? null) !== $standing || 'open' !== ($issue['state'] ?? null) || ($issue['body'] ?? null) !== $fields['body']) {
            throw new ForgeWriteFailed(sprintf('GitHub did not keep the update of slow-check issue #%d.', $standing));
        }

        return $standing;
    }
}
