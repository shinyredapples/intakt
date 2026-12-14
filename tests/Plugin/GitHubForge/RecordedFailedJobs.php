<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MirrorFolders;
use Intakt\Core\Git\Contract\MirrorPaths;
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
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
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

// Wires the failed-job read over recorded GitHub answers and a local mirror, because every part of it is a final class and only the edges are recorded.
final readonly class RecordedFailedJobs
{
    public function __construct(
        private Closure $answers,
        private HttpClientInterface $downloads,
        private ?string $mirror,
    ) {
    }

    public function failedJobs(): GitHubFailedJobs
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answers, 'https://api.github.com'), $readings, $tokens);
        $checked = new CheckedInstallationTokens($readBack, $tokens);
        $issueCalls = new PartIssueCalls($calls, $checked, new NextLinks());
        $repositories = new WatchedRepositories(['widget' => ['github' => 'acme/widget']]);
        $excerpts = new GitHubCiExcerpt($repositories, $this->mirrors(), $issueCalls, $this->eligibility(), new MirrorCommits(new HardenedGit()), new GitHubJobLogs($calls, $checked, $this->downloads), new CiLogExcerpt(new LogStamps(new GitHubMoments())), $this->redactor());

        return new GitHubFailedJobs(new GitHubCiJobs($issueCalls, new GitHubMoments()), $repositories, new GitHubMoments(), new GitHubCiRuns(new GitHubMoments(), $clock), $excerpts);
    }

    private function mirrors(): MirrorFolders
    {
        return new readonly class($this->mirror) implements MirrorFolders {
            public function __construct(private ?string $mirror)
            {
            }

            public function existing(): MirrorPaths
            {
                return new MirrorPaths(...(null === $this->mirror ? [] : [$this->mirror]));
            }

            public function mirrorOf(string $project): ?string
            {
                return 'widget' === $project ? $this->mirror : null;
            }
        };
    }

    private function eligibility(): CiExcerptEligibility
    {
        $reader = new WorkflowReader(new WorkflowInlineValue(), new WorkflowBlockValue());
        $scan = new CiScan(new WorkflowFileScan($reader, new TokenPermissions(), new SecretReferences()), new CiDefinition($reader));
        $commits = new MirrorCommits(new HardenedGit());

        return new CiExcerptEligibility(new MirrorWorkflows($commits), $commits, new MainWorkflowHistory($commits), $scan);
    }

    private function redactor(): Redactor
    {
        return new readonly class implements Redactor {
            public function redact(string $text): string
            {
                return new Redaction()->redact($text);
            }
        };
    }
}
