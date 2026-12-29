<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAppSetting;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubPublishedAnswers;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PostedComments;
use Intakt\Plugin\GitHubForge\Infrastructure\PublishedStatuses;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestOpenFindings;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\Infrastructure\StoredOpenFindingsWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictLocks;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictsWhileOpen;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Wires the forge's collaborators in one place, because every forge test builds the same stack over its own calls and only a few of them choose the verdict log, the lock store or the App setting.
final readonly class GitHubForges
{
    public const string APP_ID = '12345';

    public function __construct(
        private LoggerInterface $verdictLog = new NullLogger(),
        private LockFactory $locks = new LockFactory(new InMemoryStore()),
        private GitHubAppSetting $app = new GitHubAppSetting(self::APP_ID, new NullLogger()),
        private WatchedRepositories $repositories = new WatchedRepositories([]),
        private ?StoredOpenFindingsWrites $ownWrites = null,
    ) {
    }

    public function recordingOwnWritesIn(StoredOpenFindingsWrites $ownWrites): self
    {
        return clone($this, ['ownWrites' => $ownWrites]);
    }

    public function watching(WatchedRepositories $repositories): self
    {
        return clone($this, ['repositories' => $repositories]);
    }

    public function loggingVerdictsTo(LoggerInterface $log): self
    {
        return clone($this, ['verdictLog' => $log]);
    }

    // Shares the lock store, because a retry must meet the lock an earlier delivery took.
    public function sharingLocks(LockFactory $locks): self
    {
        return clone($this, ['locks' => $locks]);
    }

    public function withApp(GitHubAppSetting $app): self
    {
        return clone($this, ['app' => $app]);
    }

    public function over(GitHubCalls $calls, CheckedInstallationTokens $checked): GitHubForge
    {
        return new GitHubForge(
            $calls,
            $checked,
            new SecretScan(dirname(__DIR__, 3), 'gitleaks'),
            new PostedComments($calls, $checked, self::APP_ID),
            new PublishedStatuses(new PartIssueCalls($calls, $checked, new NextLinks())),
            new VerdictLocks($this->locks),
            $this->app,
            new PullRequestOpenFindings($calls, $checked, $this->ownWrites ?? OpenFindingsWriteTable::inMemory($this->locks)),
            new VerdictsWhileOpen(new GitHubCiStartNudges(new PartIssueCalls($calls, $checked, new NextLinks()), new WatchedRepositories([])), $this->verdictLog),
            $this->repositories,
        );
    }

    // Over the same comment and status reads as the forge, so a test asks what a delivery would skip.
    public function answersOver(GitHubCalls $calls, CheckedInstallationTokens $checked): GitHubPublishedAnswers
    {
        return new GitHubPublishedAnswers(new PostedComments($calls, $checked, self::APP_ID), new PublishedStatuses(new PartIssueCalls($calls, $checked, new NextLinks())), $this->app);
    }
}
