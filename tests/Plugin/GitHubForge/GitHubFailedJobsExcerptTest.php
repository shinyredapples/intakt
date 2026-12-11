<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiExcerpt;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\CiExcerptEligibility;
use Intakt\Plugin\GitHubForge\Infrastructure\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\CiRunProvenance;
use Intakt\Plugin\GitHubForge\Infrastructure\FailedRunJob;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubText;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Tests\Core\Git\TemporaryRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubFailedJobs::class)]
#[CoversClass(GitHubCiExcerpt::class)]
#[CoversClass(CiRunProvenance::class)]
#[CoversClass(FailedRunJob::class)]
#[CoversClass(FailedJobsResult::class)]
#[CoversClass(CiExcerpt::class)]
#[CoversClass(GitHubText::class)]
#[UsesClass(CiExcerptEligibility::class)]
#[UsesClass(CiLogExcerpt::class)]
#[UsesClass(GitHubJobLogs::class)]
#[UsesClass(MirrorCommits::class)]
final class GitHubFailedJobsExcerptTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/7';
    private const string LOGS = 'GET /repos/acme/widget/actions/jobs/9001/logs';
    private const string SIGNED = 'https://logs.example.com/actions-results/job-9001/logs.txt?sig=signed-part';

    private TemporaryRepository $repository;
    private string $base;
    private string $head = '';
    private string $merge = '';
    private string $mirror;

    /** @var list<string> */
    private array $requests = [];

    /** @var list<string> */
    private array $downloads = [];

    /** @var array<string, string|int> */
    private array $answers = [];

    private string $token;

    public function testARunTheScanClearsOnAllThreeSidesReturnsTheCountAndARedactedExcerpt(): void
    {
        $this->headChanging('src/app.php', "<?php\n");

        $result = $this->resultOfPullRequestSeven();

        self::assertSame(2, $result->count);
        self::assertSame('Run tests with [redacted]', $result->excerpt?->step);
        self::assertSame("There was 1 failure:\n\n1) Widget\\Tests\\SumTest::testAddsTwoNumbers\nFailed asserting that [redacted] is identical to 2.\n\ntests/SumTest.php:14\n##[error]Process completed with exit code 1.", $result->excerpt->text);
        self::assertStringNotContainsString($this->token, serialize($result));
        self::assertContains(self::LOGS, $this->requests);
        self::assertSame([self::SIGNED], $this->downloads);
    }

    public function testAPrivateKeyAFailedStepPrintsOverSeveralLinesLeavesTheForgeWithoutItsBody(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->printedInsteadOfTheTestFile($this->keyMarker('BEGIN RSA')."\nkeyBodyLineOne".str_repeat('QUJD', 8)."\nkeyBodyLineTwo".str_repeat('QUJD', 8)."\n".$this->keyMarker('END RSA'));

        $text = (string) $this->resultOfPullRequestSeven()->excerpt?->text;

        self::assertStringContainsString("is identical to 2.\n\n[redacted]\n##[error]Process completed", $text);
        self::assertStringNotContainsString('keyBodyLine', $text);
    }

    public function testAPrivateKeyStillOpenWhereTheExcerptEndsLeavesTheForgeWithoutItsBody(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->printedInsteadOfTheTestFile($this->keyMarker('BEGIN OPENSSH')."\nkeyBodyLineOne".str_repeat('QUJD', 8)."\nkeyBodyLineTwo".str_repeat('QUJD', 8));

        $text = (string) $this->resultOfPullRequestSeven()->excerpt?->text;

        self::assertStringEndsWith("is identical to 2.\n\n[redacted]", $text);
        self::assertStringNotContainsString('keyBodyLine', $text);
    }

    public function testAPrivateKeyOpenedBeforeTheSelectedLinesAndStillOpenInThemReturnsTheCountWithoutAnExcerpt(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['download'] = str_replace(
            ['Error: cache entry not found, the step goes on without it', 'tests/SumTest.php:14'],
            [$this->keyMarker('BEGIN RSA')."\n2026-12-01T10:00:02.5010000Z keyBodyLineOne".str_repeat('QUJD', 8), $this->keyMarker('END RSA')],
            (string) $this->answers['download'],
        );

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([2, null, [self::SIGNED]], [$result->count, $result->excerpt, $this->downloads]);
    }

    public function testAPrivateKeyClosedBeforeTheSelectedLinesLeavesTheExcerpt(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['download'] = str_replace(
            'Error: cache entry not found, the step goes on without it',
            $this->keyMarker('BEGIN RSA')."\n2026-12-01T10:00:02.5010000Z keyBodyLineOne".str_repeat('QUJD', 8)."\n2026-12-01T10:00:02.5020000Z ".$this->keyMarker('END RSA'),
            (string) $this->answers['download'],
        );

        self::assertStringStartsWith('There was 1 failure:', (string) $this->resultOfPullRequestSeven()->excerpt?->text);
    }

    public function testARiskyWorkflowOnTheHeadReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('.github/workflows/deploy.yml', $this->workflow('risky.yml'));

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testARiskyWorkflowOnMainReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->repository->checkout('main');
        $this->base = $this->repository->commitFile('.github/workflows/deploy.yml', $this->workflow('risky.yml'));
        $this->repository->checkout('head');
        $this->repository->resetTo('main');
        $this->headChanging('src/app.php', "<?php\n");

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAnUnreadableWorkflowReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('.github/workflows/odd.yml', $this->workflow('unreadable.yml'));

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAWorkflowLinkedInsteadOfWrittenReturnsTheCountWithoutAskingForTheLog(): void
    {
        symlink('ci.yml', $this->repository->path.'/.github/workflows/linked.yml');
        $this->headChanging('src/app.php', "<?php\n");

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAScanThatCannotRunInTheMirrorReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->mirror = $this->repository->path.'/missing';

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAProjectWithoutAMirrorReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $checkouts = self::createStub(BuildCheckout::class);
        $checkouts->method('mirrorOf')->willThrowException(BuildCheckoutFailed::because(new ForgeReadFailed('no mirror')));

        $this->assertCountWithoutLog(RecordedFailedJobs::over($this->answer(...), new MockHttpClient($this->download(...)), $checkouts)->resultOf('widget', new ChangeId(self::PULL), new CommitId($this->head)));
    }

    public function testAMergeOfAMainThatMovedAfterTheRunCannotStandInForTheRunsMerge(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->repository->checkout('main');
        $moved = $this->repository->commitFile('docs/later.md', "later\n");
        $this->repository->checkoutDetached($moved);
        $moved = $this->repository->merge($this->head);
        $this->repository->checkout('main');
        $this->answers['runs'] = $this->runs($this->createdAt($moved));
        $this->answers['pull'] = json_encode(['number' => 7, 'merge_commit_sha' => $moved], JSON_THROW_ON_ERROR);

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAMergeWrittenAfterTheRunWasCreatedReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['runs'] = $this->runs($this->createdAt($this->merge, -1));

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAMergeWrittenInTheSecondTheRunWasCreatedMayCarryTheExcerpt(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['runs'] = $this->runs($this->createdAt($this->merge, 0));

        self::assertNotNull($this->resultOfPullRequestSeven()->excerpt);
    }

    public function testAHeadThatChangesAContainedWorkflowReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('.github/workflows/lint.yml', $this->workflow('contained.yml'));

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAMergeWhoseWorkflowsNeitherParentHoldsReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->repository->checkoutDetached($this->base);
        $other = $this->repository->mergeChanging($this->head, '.github/workflows/ci.yml', $this->workflow('contained.yml')."# written by another merge\n");
        $this->repository->checkout('main');
        $this->answers['runs'] = $this->runs($this->createdAt($other));
        $this->answers['pull'] = json_encode(['number' => 7, 'merge_commit_sha' => $other], JSON_THROW_ON_ERROR);

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testParentsThatBothChangedTheWorkflowsSinceTheyPartedReturnTheCountWithoutAskingForTheLog(): void
    {
        $changed = $this->workflow('contained.yml')."# changed on both sides\n";
        $this->repository->checkout('main');
        $this->base = $this->repository->commitFile('.github/workflows/ci.yml', $changed);
        $this->repository->checkout('head');
        $this->repository->commitFile('src/first.php', "<?php\n");
        $this->repository->commitFile('.github/workflows/ci.yml', $changed);
        $this->headChanging('src/app.php', "<?php\n");

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAMainThatMovedOutsideTheWorkflowsSinceTheHeadPartedMayCarryTheExcerpt(): void
    {
        $this->repository->checkout('main');
        $this->base = $this->repository->commitFile('docs/later.md', "later\n");
        $this->repository->checkout('head');
        $this->headChanging('src/app.php', "<?php\n");

        self::assertNotNull($this->resultOfPullRequestSeven()->excerpt);
    }

    public function testARunListingWithoutTheBaseOfThisPullRequestReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['runs'] = str_replace('"base":{"sha":"'.$this->base.'"}', '"base":{}', (string) $this->answers['runs']);

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testAPullRequestReadThatFailsReturnsTheCountWithoutAskingForTheLog(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['pull'] = 500;

        $this->assertCountWithoutLog($this->resultOfPullRequestSeven());
    }

    public function testARerunStartedBetweenTheRunAndTheJobListingFailsTheReadBeforeAnyLogIsAskedFor(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['jobs'] = str_replace('"run_attempt":1', '"run_attempt":2', (string) $this->answers['jobs']);

        try {
            $this->resultOfPullRequestSeven();
            self::fail('A rerun began after the run was read.');
        } catch (ForgeReadFailed $failed) {
            self::assertSame('GitHub listed a job of another attempt than 1 for run 511.', $failed->getMessage());
            self::assertNotContains(self::LOGS, $this->requests);
            self::assertSame([], $this->downloads);
        }
    }

    public function testALogThatCannotBeDownloadedAfterTheScanClearedLeavesTheCount(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['download'] = 500;

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([2, null, [self::SIGNED]], [$result->count, $result->excerpt, $this->downloads]);
    }

    public function testTheCountAloneAsksForNoPullRequestAndNoLogEvenForARunTheScanWouldClear(): void
    {
        $this->headChanging('src/app.php', "<?php\n");

        self::assertSame(2, $this->failedJobs()->countOf('widget', new ChangeId(self::PULL), new CommitId($this->head)));
        self::assertSame(['GET /repos/acme/widget/actions/runs', 'GET /repos/acme/widget/actions/runs/511/jobs'], $this->requests);
    }

    public function testAHeadWithoutAFailedJobReturnsNoExcerptAndAsksForNothingMore(): void
    {
        $this->headChanging('src/app.php', "<?php\n");
        $this->answers['runs'] = str_replace('"conclusion":"failure"', '"conclusion":"success"', (string) $this->answers['runs']);

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([0, null, ['GET /repos/acme/widget/actions/runs']], [$result->count, $result->excerpt, $this->requests]);
    }

    protected function setUp(): void
    {
        $this->token = 'ghp_'.str_repeat('Ab3', 12);
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('.github/workflows/ci.yml', $this->workflow('contained.yml'));
        $this->base = $this->repository->objectAt('main');
        $this->mirror = $this->repository->path.'/.git';
        $this->repository->checkoutNewBranch('head');
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    // Merged by git, because that is how the forge writes a pull request's merge, and recorded as the run of that head, base and merge.
    private function headChanging(string $path, string $content): void
    {
        $this->head = $this->repository->commitFile($path, $content);
        $this->repository->checkoutDetached($this->base);
        $this->merge = $this->repository->merge($this->head);
        $this->repository->checkout('main');
        $job = json_decode((string) file_get_contents(__DIR__.'/Fixtures/ci_failed_job.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($job);
        self::assertIsArray($job['steps']);
        self::assertIsArray($job['steps'][2]);
        $job['steps'][2]['name'] = 'Run tests with '.$this->token;
        $jobs = [['id' => 9001, 'run_id' => 511, 'run_attempt' => 1, ...array_diff_key($job, ['id' => 0, 'run_id' => 0])], ['id' => 9002, 'run_id' => 511, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'failure', 'steps' => []]];
        $this->answers = [
            'runs' => $this->runs($this->createdAt($this->merge)),
            'jobs' => json_encode(['total_count' => 2, 'jobs' => $jobs], JSON_THROW_ON_ERROR),
            'pull' => json_encode(['number' => 7, 'merge_commit_sha' => $this->merge], JSON_THROW_ON_ERROR),
            'download' => str_replace('Failed asserting that 1', 'Failed asserting that '.$this->token, (string) file_get_contents(__DIR__.'/Fixtures/ci_failed_job.log')),
        ];
    }

    // Built from its parts, because a whole key marker in the source would read as a leaked key to the secret scanners.
    private function keyMarker(string $edge): string
    {
        return str_repeat('-', 5).$edge.' PRIVATE KEY'.str_repeat('-', 5);
    }

    // Each printed line stamped like the line it replaces, because GitHub stamps every line a step prints.
    private function printedInsteadOfTheTestFile(string $lines): void
    {
        $stamped = implode("\n2026-12-01T10:00:06.0050000Z ", explode("\n", $lines));
        $this->answers['download'] = str_replace('tests/SumTest.php:14', $stamped, (string) $this->answers['download']);
    }

    // A minute after the merge by default, read from git, because the fixture commits carry the moment they were written.
    private function createdAt(string $merge, int $seconds = 60): string
    {
        $moment = DateTimeImmutable::createFromFormat('U', (string) ((int) $this->repository->log('-1', '--format=%ct', $merge) + $seconds), new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);

        return $moment->format('Y-m-d\TH:i:s\Z');
    }

    private function runs(string $createdAt): string
    {
        $run = ['id' => 511, 'workflow_id' => 10, 'run_number' => 4, 'run_attempt' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure', 'created_at' => $createdAt, 'pull_requests' => [['number' => 7, 'head' => ['sha' => $this->head], 'base' => ['sha' => $this->base]]]];

        return json_encode(['total_count' => 1, 'workflow_runs' => [$run]], JSON_THROW_ON_ERROR);
    }

    private function workflow(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/workflows/'.$name);
    }

    private function resultOfPullRequestSeven(): FailedJobsResult
    {
        return $this->failedJobs()->resultOf('widget', new ChangeId(self::PULL), new CommitId($this->head));
    }

    private function failedJobs(): GitHubFailedJobs
    {
        $checkouts = self::createStub(BuildCheckout::class);
        $checkouts->method('mirrorOf')->willReturn($this->mirror);

        return RecordedFailedJobs::over($this->answer(...), new MockHttpClient($this->download(...)), $checkouts);
    }

    private function assertCountWithoutLog(FailedJobsResult $result): void
    {
        self::assertSame([2, null], [$result->count, $result->excerpt]);
        self::assertNotContains(self::LOGS, $this->requests);
        self::assertSame([], $this->downloads);
    }

    private function answer(string $method, string $url): ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->requests[] = $method.' '.$path;
        if (self::LOGS === $method.' '.$path) {
            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: '.self::SIGNED]]);
        }

        $key = match (true) {
            str_ends_with($path, '/actions/runs') => 'runs',
            str_ends_with($path, '/actions/runs/511/jobs') => 'jobs',
            str_ends_with($path, '/pulls/7') => 'pull',
            default => throw new LogicException('No recorded answer for '.$url),
        };

        return $this->recorded($this->answers[$key]);
    }

    private function download(string $method, string $url): ResponseInterface
    {
        $this->downloads[] = $url;

        return $this->recorded($this->answers['download']);
    }

    private function recorded(string|int $answer): MockResponse
    {
        return is_int($answer) ? new MockResponse('{"message":"Failed"}', ['http_code' => $answer]) : new MockResponse($answer);
    }
}
