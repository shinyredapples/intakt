<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\GitHubForge\Domain\CiDefinition;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\SecretReferences;
use Intakt\Plugin\GitHubForge\Domain\TokenPermissions;
use Intakt\Plugin\GitHubForge\Domain\WorkflowBlockValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFileScan;
use Intakt\Plugin\GitHubForge\Domain\WorkflowInlineValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowReader;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\CiExcerptEligibility;
use Intakt\Plugin\GitHubForge\Infrastructure\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\CiRunProvenance;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

// Wired as the container wires it, because a test that builds the excerpt path by hand could skip the scan the container puts before the log.
final readonly class RecordedFailedJobs
{
    /**
     * @param Closure(string, string): ResponseInterface $api
     */
    public static function over(Closure $api, HttpClientInterface $downloads, BuildCheckout $checkouts): GitHubFailedJobs
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $checked = new CheckedInstallationTokens(new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger()), $tokens);
        $calls = new GitHubCalls(new MockHttpClient($api, 'https://api.github.com'), $readings, $tokens);
        $reads = new PartIssueCalls($calls, $checked, new NextLinks());
        $moments = new GitHubMoments();
        $excerpts = new GitHubCiExcerpt(new CiRunProvenance($reads, $checkouts, self::eligibility(), new MirrorCommits(new HardenedGit()), new MirrorWorkflows(new MirrorCommits(new HardenedGit())), $moments), new GitHubJobLogs($calls, $checked, $downloads), new CiLogExcerpt($moments), self::redactor());

        return new GitHubFailedJobs($reads, new WatchedRepositories(['widget' => ['github' => 'acme/widget']]), $moments, $excerpts);
    }

    private static function eligibility(): CiExcerptEligibility
    {
        $reader = new WorkflowReader(new WorkflowInlineValue(), new WorkflowBlockValue());
        $commits = new MirrorCommits(new HardenedGit());

        return new CiExcerptEligibility(new MirrorWorkflows($commits), $commits, new MainWorkflowHistory($commits), new CiScan(new WorkflowFileScan($reader, new TokenPermissions(), new SecretReferences()), new CiDefinition($reader)));
    }

    // The shared shapes without held credentials, because the test holds none.
    private static function redactor(): Redactor
    {
        return new class implements Redactor {
            public function redact(string $text): string
            {
                return new Redaction()->redact($text);
            }
        };
    }
}
