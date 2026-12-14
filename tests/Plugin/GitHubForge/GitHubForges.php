<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubAppSetting;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PostedComments;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestOpenFindings;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictLocks;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictsWhileOpen;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Wires the forge's collaborators in one place, because every forge test builds the same stack over its own calls and only a few of them choose a logger, the lock store or the App id.
final class GitHubForges
{
    public const string APP_ID = '12345';

    public static function over(
        GitHubCalls $calls,
        CheckedInstallationTokens $checked,
        LoggerInterface $verdictLog = new NullLogger(),
        LockFactory $locks = new LockFactory(new InMemoryStore()),
        string $appId = self::APP_ID,
        LoggerInterface $appLog = new NullLogger(),
    ): GitHubForge {
        return new GitHubForge(
            $calls,
            $checked,
            new SecretScan(dirname(__DIR__, 3), 'gitleaks'),
            new PostedComments($calls, $checked, self::APP_ID),
            new VerdictLocks($locks),
            new GitHubAppSetting($appId, $appLog),
            new PullRequestOpenFindings($calls, $checked),
            new VerdictsWhileOpen(new GitHubCiStartNudges(new PartIssueCalls($calls, $checked, new NextLinks()), new WatchedRepositories([])), $verdictLog),
        );
    }
}
