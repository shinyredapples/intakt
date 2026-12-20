<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedCiRun;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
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
use Intakt\Plugin\GitHubForge\Infrastructure\FailedJobOfChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubExactHeadFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubRunBases;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\LoggedRunMerge;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Core\Git\TemporaryRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

// Recorded GitHub answers and local git fixtures, with the log text built at run time because the secret gate refuses a key's lines in a committed file.
#[CoversClass(GitHubExactHeadFailedJobs::class)]
#[CoversClass(GitHubCiExcerpt::class)]
#[CoversClass(CiExcerptEligibility::class)]
#[CoversClass(FailedJobOfChange::class)]
#[UsesClass(GitHubFailedJobs::class)]
#[UsesClass(FailedCiRun::class)]
#[UsesClass(CiLogExcerpt::class)]
final class GitHubFailedJobsExcerptTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/7';
    // Made up in the shape of GitHub's signed storage address, because a real one would be a credential.
    private const string SIGNED = 'https://logs.example.com/actions-results/job-42/logs.txt?sig=signed-part';

    private TemporaryRepository $repository;
    private string $base;
    private string $mirror;
    private string $log = '';
    private string $headOfTheRun = '';
    private int $logRequests = 0;
    private int $logLookups = 0;
    private bool $strictRegexLimits = false;

    public function testAHeadWhoseWorkflowsAllClearReturnsTheCountAndTheRedactedExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head)."\n".$this->stamped('Error: a test failed')
            ."\n".$this->stamped('Authorization: Bearer abc123xyz');

        $result = $this->resultOf($head);

        self::assertSame(1, $result->count);
        self::assertNotNull($result->excerpt);
        self::assertSame('Run tests', $result->excerpt->step);
        self::assertStringContainsString('Error: a test failed', $result->excerpt->text);
        self::assertStringNotContainsString('abc123xyz', $result->excerpt->text);
        self::assertSame(1, $this->logRequests);
    }

    public function testTheResultNamesTheFailedRunAndTheAttemptItsJobsWereListedFor(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);

        self::assertEquals([new FailedCiRun('701', 1)], $this->resultOf($head)->runs);
    }

    public function testARiskyWorkflowOnTheHeadReturnsTheCountAloneWithoutDownloadingTheLog(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);

        $this->assertCountAlone($this->resultOf($head));
    }

    public function testARiskyWorkflowOnMainReturnsTheCountAloneWithoutDownloadingTheLog(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkout('main');
        $this->base = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);

        $this->assertCountAlone($this->resultOf($head));
    }

    public function testAnUnreadableWorkflowReturnsTheCountAloneWithoutDownloadingTheLog(): void
    {
        symlink('ci.yml', $this->repository->path.'/.github/workflows/linked.yml');
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);

        $this->assertCountAlone($this->resultOf($head));
    }

    public function testAScanThatCannotReadTheMirrorReturnsTheCountAloneWithoutDownloadingTheLog(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->mirror = $this->repository->path.'/missing';

        $this->assertCountAlone($this->resultOf($head));
    }

    public function testARiskyWorkflowOnlyTheRunsMergeHoldsReturnsTheCountAlone(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkoutDetached($this->base);
        $merge = $this->repository->craftMerge($head, '.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->repository->checkout('main');
        $this->log = $this->checkoutLog($merge, $head);

        $result = $this->resultOf($head);

        self::assertSame(1, $result->count);
        self::assertNull($result->excerpt);
    }

    public function testAnAbbreviatedMergeIdMissingFromTheMirrorReturnsTheCountAlone(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->forgeMerge($head);
        $this->log = implode("\n", [
            $this->stamped('##[group]Run actions/checkout'),
            $this->stamped(sprintf('HEAD is now at %s Merge %s into %s', 'abcdef0', $head, $this->base)),
            $this->stamped('##[endgroup]'),
            $this->stamped('Error: a test failed'),
        ]);
        $this->assertNoCommitStartsWith('abcdef0');

        $result = $this->resultOf($head);

        self::assertSame(1, $result->count);
        self::assertNull($result->excerpt);
    }

    public function testAPrivateKeyBlockPrintedByTheFailedStepLeavesNoBodyLineInTheExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head)."\n".implode("\n", [
            $this->stamped('Error: the key is wrong'),
            $this->stamped($this->keyEdge('BEGIN')),
            $this->stamped($this->keyBody()),
            $this->stamped($this->keyBody().'x'),
            $this->stamped($this->keyEdge('END')),
            $this->stamped('##[error]Process completed with exit code 1.'),
        ]);

        $result = $this->resultOf($head);

        self::assertNotNull($result->excerpt);
        self::assertStringNotContainsString($this->keyBody(), $result->excerpt->text);
        self::assertStringContainsString('Error: the key is wrong', $result->excerpt->text);
    }

    public function testAPrivateKeyBlockOpenBeforeTheSelectedLinesReturnsTheCountAlone(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head)."\n".implode("\n", [
            '2026-11-02T09:00:05.0000000Z '.$this->keyEdge('BEGIN'),
            '2026-11-02T09:00:05.1000000Z '.$this->keyBody(),
            $this->stamped('Error: '.$this->keyBody()),
            $this->stamped($this->keyBody()),
        ]);

        $result = $this->resultOf($head);

        self::assertSame(1, $result->count);
        self::assertNull($result->excerpt);
    }

    public function testASelectedTextTheRedactorCannotReadBecomesItsMarkerForTheWholeExcerpt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head)."\n".implode("\n", [
            $this->stamped('Error: a test failed'),
            $this->stamped("Authorization: ['".str_repeat('ab ', 900)),
        ]);
        $this->strictRegexLimits = true;

        $result = $this->resultOf($head);

        self::assertSame(1, $result->count);
        self::assertNotNull($result->excerpt);
        self::assertSame(Redaction::MARKER, $result->excerpt->text);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        foreach (range(1, 4) as $commit) {
            $this->repository->commitFile('docs/note'.$commit.'.md', "note\n");
        }
        $this->repository->commitFile('.github/workflows/ci.yml', $this->fixture('contained.yml'));
        $this->base = $this->repository->objectAt('main');
        $this->mirror = $this->repository->path.'/.git';
        $this->repository->checkoutNewBranch('head');
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/workflows/'.$name);
    }

    private function assertCountAlone(FailedJobsResult $result): void
    {
        self::assertSame(1, $result->count);
        self::assertNull($result->excerpt);
        self::assertSame(0, $this->logRequests);
        self::assertSame(0, $this->logLookups);
    }

    private function assertNoCommitStartsWith(string $prefix): void
    {
        self::assertSame(0, (int) shell_exec('git -C '.escapeshellarg($this->repository->path).' rev-list --all --objects | grep -c '.escapeshellarg('^'.$prefix)));
    }

    // Written by git merge into the run base, because that is how the forge writes a pull request's merge.
    private function forgeMerge(string $head): string
    {
        $this->repository->checkoutDetached($this->base);
        $merge = $this->repository->merge($head);
        $this->repository->checkout('main');

        return $merge;
    }

    // In the shape actions/checkout prints, because the check takes the merge from that output.
    private function checkoutLog(string $merge, string $head): string
    {
        return implode("\n", [
            $this->stamped('##[group]Run actions/checkout'),
            $this->stamped(sprintf('/usr/bin/git -c protocol.version=2 fetch --no-tags --prune --depth=1 origin +%s:refs/remotes/pull/7/merge', $merge)),
            $this->stamped(sprintf('HEAD is now at %s Merge %s into %s', substr($merge, 0, 7), $head, $this->base)),
            $this->stamped('##[endgroup]'),
        ]);
    }

    // Inside the failed step's window, because only lines of that step are selected.
    private function stamped(string $text): string
    {
        return '2026-11-02T09:00:12.1234567Z '.$text;
    }

    private function keyEdge(string $edge): string
    {
        return str_repeat('-', 5).$edge.' RSA PRIVATE KEY'.str_repeat('-', 5);
    }

    // Plain filler, because the secret gate refuses key-shaped body lines in a committed file.
    private function keyBody(): string
    {
        return str_repeat('QUJD', 8);
    }

    private function resultOf(string $head): FailedJobsResult
    {
        $this->headOfTheRun = $head;
        $checkouts = self::createStub(BuildCheckout::class);
        $checkouts->method('mirrorOf')->willReturn($this->mirror);
        $ci = new CiState(new CommitId($head), [new CiRun(new CiRunOrigin('ci', 'pull_request', null), CiRunState::Failed, new DateTimeImmutable('2026-11-02T09:00:00Z'), 8)]);

        return $this->forge($checkouts)->resultOf('widget', new ChangeId(self::PULL), $ci);
    }

    private function forge(BuildCheckout $checkouts): GitHubExactHeadFailedJobs
    {
        $clock = new MockClock('2026-11-25 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, 'installation-secret')->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $calls = new GitHubCalls(new MockHttpClient($this->answer(...), 'https://api.github.com'), $readings, $tokens);
        $checkedTokens = new CheckedInstallationTokens($readBack, $tokens);
        $moments = new GitHubMoments();
        $listing = new GitHubCiJobs(new PartIssueCalls($calls, $checkedTokens, new NextLinks()), $moments);
        $repositories = new WatchedRepositories(['widget' => ['github' => 'acme/widget']]);
        $commits = new MirrorCommits(new HardenedGit());
        $reader = new WorkflowReader(new WorkflowInlineValue(), new WorkflowBlockValue());
        $scan = new CiScan(new WorkflowFileScan($reader, new TokenPermissions(), new SecretReferences()), new CiDefinition($reader));
        $logs = new GitHubJobLogs($calls, $checkedTokens, new MockHttpClient(function (): MockResponse {
            ++$this->logRequests;

            return new MockResponse($this->log);
        }));
        $excerpt = new GitHubCiExcerpt(
            $repositories,
            $listing,
            new GitHubRunBases(),
            $logs,
            $checkouts,
            new LoggedRunMerge(new LogStamps($moments), $commits),
            new CiExcerptEligibility(new MirrorWorkflows($commits), $commits, new MainWorkflowHistory($commits), $scan),
            new CiLogExcerpt(new LogStamps($moments)),
            $this->redactor(),
        );

        return new GitHubExactHeadFailedJobs(new GitHubFailedJobs($listing, $repositories, $moments, new GitHubCiRuns($moments, $clock)), $excerpt, $repositories);
    }

    private function answer(string $method, string $url): ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match ($method.' '.$path) {
            'GET /repos/acme/widget/actions/runs' => new MockResponse($this->listing('workflow_runs', [$this->workflowRun()])),
            'GET /repos/acme/widget/actions/runs/701/jobs' => new MockResponse($this->listing('jobs', [
                ['id' => 42, 'run_id' => 701, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'failure', 'steps' => [
                    $this->step(1, 'Checkout', 'success'),
                    $this->step(2, 'Run tests', 'failure'),
                ]],
            ])),
            'GET /repos/acme/widget/actions/jobs/42/logs' => $this->lookedUpLog(),
            default => throw new LogicException('No recorded answer for '.$method.' '.$url),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function workflowRun(): array
    {
        $entry = ['number' => 7, 'head' => ['sha' => $this->headOfTheRun], 'base' => ['sha' => $this->base]];

        return [
            'id' => 701, 'workflow_id' => 10, 'run_number' => 8, 'run_attempt' => 1, 'event' => 'pull_request', 'head_sha' => $this->headOfTheRun,
            'status' => 'completed', 'conclusion' => 'failure', 'created_at' => '2026-11-02T09:00:00Z',
            'pull_requests' => [$entry],
        ];
    }

    /**
     * @param list<array<mixed>> $entries
     */
    private function listing(string $key, array $entries): string
    {
        return json_encode(['total_count' => count($entries), $key => $entries], JSON_THROW_ON_ERROR);
    }

    // The failed step runs from 09:00:10 to 09:00:20, the checkout before it, so the log lines stamped 09:00:12 fall inside the failed step.
    /**
     * @return array<string, mixed>
     */
    private function step(int $number, string $name, string $conclusion): array
    {
        $window = 'success' === $conclusion ? ['01', '02'] : ['10', '20'];

        return [
            'name' => $name, 'status' => 'completed', 'conclusion' => $conclusion, 'number' => $number,
            'started_at' => '2026-11-02T09:00:'.$window[0].'Z', 'completed_at' => '2026-11-02T09:00:'.$window[1].'Z',
        ];
    }

    private function lookedUpLog(): MockResponse
    {
        ++$this->logLookups;

        return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: '.self::SIGNED]]);
    }

    // Tightens the regex limits only while the excerpt is redacted, so the selection before it reads the log as usual.
    private function redactor(): Redactor
    {
        $real = new HeldCredentialRedactor(new Redaction(), new HeldCredentials([]));

        return new readonly class($real, $this->strictRegexLimits) implements Redactor {
            public function __construct(private Redactor $real, private bool $strict)
            {
            }

            public function spellsEachHeldValueWithin(int $bytes): bool
            {
                return $this->real->spellsEachHeldValueWithin($bytes);
            }

            public function redact(string $text): string
            {
                if (!$this->strict) {
                    return $this->real->redact($text);
                }
                $jit = (string) ini_get('pcre.jit');
                $limit = (string) ini_get('pcre.backtrack_limit');
                ini_set('pcre.jit', '0');
                ini_set('pcre.backtrack_limit', '1000');
                try {
                    return $this->real->redact($text);
                } finally {
                    ini_set('pcre.jit', $jit);
                    ini_set('pcre.backtrack_limit', $limit);
                }
            }
        };
    }
}
