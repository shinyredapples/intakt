<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CiWorkflows;
use Intakt\Plugin\GitHubForge\Domain\DecidingWorkflowRun;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\CiExcerptEligibility;
use Intakt\Plugin\GitHubForge\Infrastructure\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\LogCommitIds;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Plugin\GitHubForge\Infrastructure\PrivateKeyBlock;
use Intakt\Plugin\GitHubForge\Infrastructure\StepLineSelection;
use Intakt\Tests\Core\Git\TemporaryRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubCiExcerpt::class)]
#[CoversClass(GitHubFailedJobs::class)]
#[CoversClass(FailedJobsResult::class)]
#[CoversClass(RedactedCiExcerpt::class)]
#[UsesClass(GitHubCiJobs::class)]
#[UsesClass(GitHubJobLogs::class)]
#[UsesClass(CiLogExcerpt::class)]
#[UsesClass(StepLineSelection::class)]
#[UsesClass(PrivateKeyBlock::class)]
#[CoversClass(LogCommitIds::class)]
#[UsesClass(FailedStepExcerpt::class)]
#[UsesClass(CiExcerptEligibility::class)]
#[UsesClass(MirrorWorkflows::class)]
#[UsesClass(MirrorCommits::class)]
#[UsesClass(MainWorkflowHistory::class)]
#[UsesClass(CiScan::class)]
#[UsesClass(CiWorkflows::class)]
#[UsesClass(CiRunRevisions::class)]
#[UsesClass(DecidingWorkflowRun::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(Redaction::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(CommitId::class)]
final class GitHubFailedJobsExcerptTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/7';
    private const string LOGS = 'GET /repos/acme/widget/actions/jobs/42/logs';
    // Made up in the shape of GitHub's signed storage address, because a real one would be a credential.
    private const string SIGNED = 'https://logs.example.com/actions-results/job-42/logs.txt?sig=signed-part';

    private TemporaryRepository $repository;
    private string $base;
    private string $head;
    private ?string $mirror;

    /** @var list<string> */
    private array $requests = [];

    /** @var array<mixed> */
    private array $run;

    /** @var array<mixed> */
    private array $pull;

    /** @var list<string> */
    private array $log;

    private int $downloads = 0;

    private int $downloadStatus = 200;

    public function testARunWhoseHeadMainAndMergedWorkflowsTheScanClearsReturnsTheRedactedExcerptOfItsFailedStep(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->stepLines(['Failed asserting that 1 is identical to 2.', 'with the token '.self::token()]);

        $result = $this->resultOfPullRequestSeven();

        self::assertSame(1, $result->count);
        self::assertSame('Run tests', $result->excerpt?->step);
        self::assertSame("Failed asserting that 1 is identical to 2.\nwith the token ".Redaction::MARKER, $result->excerpt->lines);
        self::assertContains(self::LOGS, $this->requests);
        self::assertSame(1, $this->downloads);
    }

    public function testACountReadsNeitherThePullRequestNorTheLog(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->prepareRun();

        self::assertSame(1, $this->failedJobs()->countOf('widget', new ChangeId(self::PULL), $this->ci()));
        self::assertSame([[], 0], [array_values(array_filter($this->requests, static fn (string $request): bool => !str_contains($request, '/actions/runs'))), $this->downloads]);
    }

    public function testARiskyWorkflowOnTheHeadReturnsTheCountAloneWithoutAskingForTheLog(): void
    {
        $this->head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->workflow('risky.yml'));

        $this->assertCountAloneWithoutTheLog();
    }

    public function testARiskyWorkflowMainTookSinceTheRunBaseReturnsTheCountAloneWithoutAskingForTheLog(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkout('main');
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->workflow('risky.yml'));
        $this->repository->checkout('head');

        $this->assertCountAloneWithoutTheLog();
    }

    public function testAnUnreadableWorkflowReturnsTheCountAloneWithoutAskingForTheLog(): void
    {
        symlink('ci.yml', $this->repository->path.'/.github/workflows/linked.yml');
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");

        $this->assertCountAloneWithoutTheLog();
    }

    public function testAScanThatCannotReadTheMirrorReturnsTheCountAloneWithoutAskingForTheLog(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->mirror = $this->repository->path.'/src';

        $this->assertCountAloneWithoutTheLog();
    }

    public function testAProjectWithoutAMirrorReturnsTheCountAloneWithoutReadingThePullRequestOrTheLog(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->mirror = null;

        $this->assertCountAloneWithoutTheLog();
        self::assertNotContains('GET /repos/acme/widget/pulls/7', $this->requests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function untiedRevisions(): iterable
    {
        yield 'no merge commit' => ['no merge'];
        yield 'a merge of another base' => ['other base'];
        yield 'a run without its base' => ['no run base'];
        yield 'a run base that is no full commit id' => ['short run base'];
        yield 'an answer about another pull request' => ['other pull request'];
    }

    #[DataProvider('untiedRevisions')]
    public function testARunWhoseRevisionsCannotBeTiedToTheScanReturnsTheCountAloneWithoutAskingForTheLog(string $case): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $patch = match ($case) {
            'no merge' => fn () => $this->pull['merge_commit_sha'] = null,
            'other base' => fn () => $this->pull['merge_commit_sha'] = $this->mergeOn($this->repository->commitFile('docs/readme.md', "moved\n")),
            'no run base' => fn () => $this->run['pull_requests'] = [['number' => 7]],
            'short run base' => fn () => $this->run['pull_requests'] = [['number' => 7, 'base' => ['sha' => substr($this->base, 0, 12)]]],
            default => fn () => $this->pull['number'] = 8,
        };

        $this->assertCountAloneWithoutTheLog($patch);
    }

    public function testALogThatCannotBeDownloadedReturnsTheCountAlone(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->downloadStatus = 500;

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([1, null, 1], [$result->count, $result->excerpt, $this->downloads]);
    }

    public function testAPrivateKeyBlockTheFailedStepPrintsLeavesNoneOfItsBodyLinesInTheExcerpt(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->stepLines(['Error: the key did not load', self::keyEdge('BEGIN'), self::keyBody(), self::keyBody(), self::keyEdge('END'), 'after the key']);

        $excerpt = $this->resultOfPullRequestSeven()->excerpt;

        self::assertSame("Error: the key did not load\n".Redaction::MARKER."\nafter the key", $excerpt?->lines);
    }

    public function testAPrivateKeyBlockWithColourCodesInItsBeginLineLeavesNoneOfItsBodyLinesInTheExcerpt(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $edge = str_repeat('-', 5);
        $this->log = $this->stepLines(["\e[31mError: the key did not load\e[0m", $edge."BEGIN \e[31mRSA\e[0m PRIVATE KEY".$edge, self::keyBody(), self::keyEdge('END'), 'after the key']);

        $excerpt = $this->resultOfPullRequestSeven()->excerpt;

        self::assertSame("Error: the key did not load\n".Redaction::MARKER."\nafter the key", $excerpt?->lines);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function terminalControls(): iterable
    {
        yield 'a character set reset' => ["\e(B\e[m"];
        yield 'a hyperlink ended by a string terminator' => ["\e]8;;x\e\\"];
        yield 'a hyperlink ended by a bell' => ["\e]8;;about:blank\x07"];
        yield 'an escape without a final byte' => ["\e["];
        yield 'a C0 control byte' => ["\x0F"];
        yield 'an 8-bit control sequence introducer' => ["\u{9B}0m"];
    }

    #[DataProvider('terminalControls')]
    public function testAPrivateKeyBlockWithATerminalControlInItsBeginLineInTheSelectedLinesLeavesNoneOfItsBodyLinesInTheResult(string $control): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->stepLines(['Error: the key did not load', self::keyEdgeWith($control), self::keyBody(), self::keyEdge('END'), 'after the key']);

        $result = $this->resultOfPullRequestSeven();

        self::assertSame(1, $result->count);
        self::assertStringNotContainsString(self::keyBody(), $result->excerpt->lines ?? '');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function controlsInsideTheLabel(): iterable
    {
        yield 'a character set switch' => ["\e(B"];
        yield 'a colour code' => ["\e[0m"];
        yield 'a hyperlink ended by a string terminator' => ["\e]8;;x\e\\"];
        yield 'a hyperlink ended by a bell' => ["\e]8;;about:blank\x07"];
        yield 'a hyperlink ended by an 8-bit string terminator' => ["\e]8;;x\u{9C}"];
        yield 'a C0 control byte' => ["\x0F"];
        yield 'a delete byte' => ["\x7F"];
        yield 'an 8-bit control sequence introducer' => ["\u{9B}0m"];
        yield 'a lone C1 control' => ["\u{85}"];
    }

    #[DataProvider('controlsInsideTheLabel')]
    public function testAPrivateKeyBlockWithATerminalControlInsideTheLabelOfBothEdgesLeavesNoneOfItsBodyLinesInTheExcerpt(string $control): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->stepLines(['Error: the key did not load', self::keyEdgeSplitBy('BEGIN', $control), self::keyBody(), self::keyEdgeSplitBy('END', $control), 'after the key']);

        $excerpt = $this->resultOfPullRequestSeven()->excerpt;

        self::assertSame("Error: the key did not load\n".Redaction::MARKER."\nafter the key", $excerpt?->lines);
    }

    #[DataProvider('controlsInsideTheLabel')]
    public function testAPrivateKeyBlockWithATerminalControlInsideTheLabelOfItsBeginLineBeforeTheSelectedLinesReturnsTheCountAlone(string $control): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = ['2026-12-01T10:00:03.5000000Z '.self::keyEdgeSplitBy('BEGIN', $control), ...$this->stepLines(['Error: '.self::keyBody(), self::keyBody(), self::keyEdgeSplitBy('END', $control)])];

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    #[DataProvider('terminalControls')]
    public function testAPrivateKeyBlockWithATerminalControlInItsBeginLineBeforeTheSelectedLinesReturnsTheCountAlone(string $control): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = ['2026-12-01T10:00:03.5000000Z '.self::keyEdgeWith($control), ...$this->stepLines(['Error: '.self::keyBody(), self::keyBody()])];

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    public function testAnEndLineThatSharesItsDashesWithTheNextBeginLineReturnsTheCountAlone(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $shared = substr(self::keyEdge('END'), 0, -5).self::keyEdge('BEGIN');
        $this->log = $this->stepLines(['Error: the key did not load', self::keyEdge('BEGIN'), str_repeat('REVG', 8), $shared, self::keyBody(), self::keyEdge('END')]);

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    public function testALogThatNamesAnotherMergeOfTheRunBaseAndHeadReturnsTheCountAlone(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->prepareRun();
        $this->repository->checkoutDetached($this->base);
        $other = $this->repository->craftMerge($this->head, '.github/workflows/ci.yml', $this->workflow('risky.yml'));
        $this->repository->checkout('main');
        $this->log = $this->stepLines(['HEAD is now at '.$other, 'Failed asserting that 1 is identical to 2.']);

        $result = $this->failedJobs()->resultOf('widget', new ChangeId(self::PULL), $this->ci());

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function abbreviations(): iterable
    {
        yield 'twelve digits' => [12, false];
        yield 'seven digits' => [7, false];
        yield 'all forty in upper case' => [40, true];
    }

    #[DataProvider('abbreviations')]
    public function testALogThatNamesAnotherMergeOfTheRunBaseAndHeadInShortOrUpperCaseReturnsTheCountAlone(int $length, bool $upper): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->prepareRun();
        $this->repository->checkoutDetached($this->base);
        $other = substr($this->repository->craftMerge($this->head, '.github/workflows/ci.yml', $this->workflow('risky.yml')), 0, $length);
        $this->repository->checkout('main');
        $this->log = $this->stepLines(['HEAD is now at '.($upper ? strtoupper($other) : $other).' Merge', 'Failed asserting that 1 is identical to 2.']);

        $result = $this->failedJobs()->resultOf('widget', new ChangeId(self::PULL), $this->ci());

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    #[DataProvider('abbreviations')]
    public function testALogThatNamesTheScannedMergeInShortOrUpperCaseReturnsTheExcerpt(int $length, bool $upper): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->prepareRun();
        $full = $this->pull['merge_commit_sha'];
        self::assertIsString($full);
        $merge = substr($full, 0, $length);
        $this->log = $this->stepLines(['HEAD is now at '.($upper ? strtoupper($merge) : $merge).' Merge', 'Failed asserting that 1 is identical to 2.']);

        $excerpt = $this->failedJobs()->resultOf('widget', new ChangeId(self::PULL), $this->ci())->excerpt;

        self::assertSame('Failed asserting that 1 is identical to 2.', $excerpt?->lines);
    }

    public function testALogThatNamesAnAbbreviatedIdTwoObjectsOfTheMirrorShareReturnsTheCountAlone(): void
    {
        [$abbreviation, $first, $second] = self::twoBlobsSharingAnAbbreviation();
        $this->repository->commitFile('first.txt', $first);
        $this->head = $this->repository->commitFile('second.txt', $second);
        $this->log = $this->stepLines(['HEAD is now at '.$abbreviation.' Merge', 'Failed asserting that 1 is identical to 2.']);

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    public function testAHyperlinkEndedByAnEightBitStringTerminatorLeavesItsTextAndTheNextLinesInTheExcerpt(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->stepLines(["Error: \e]8;;about:blank\u{9C}fixture", 'subsequent detail']);

        $excerpt = $this->resultOfPullRequestSeven()->excerpt;

        self::assertSame("Error: fixture\nsubsequent detail", $excerpt?->lines);
    }

    public function testAHyperlinkWithoutATerminatorEndsAtItsLineAndLeavesTheNextLinesInTheExcerpt(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->stepLines(["Error: fixture \e]8;;about:blank", 'subsequent detail']);

        $excerpt = $this->resultOfPullRequestSeven()->excerpt;

        self::assertSame("Error: fixture \nsubsequent detail", $excerpt?->lines);
    }

    public function testALogThatNamesOnlyTheScannedRevisionsReturnsTheExcerpt(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->prepareRun();
        $merge = $this->pull['merge_commit_sha'];
        self::assertIsString($merge);
        $this->log = $this->stepLines([implode(' ', [$this->head, $this->base, $merge]), 'Failed asserting that 1 is identical to 2.']);

        $excerpt = $this->failedJobs()->resultOf('widget', new ChangeId(self::PULL), $this->ci())->excerpt;

        self::assertSame('Failed asserting that 1 is identical to 2.', $excerpt?->lines);
    }

    public function testALogThatNamesAnAbbreviatedIdOfAMergeTheMirrorDoesNotHoldReturnsTheCountAlone(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->prepareRun();
        $this->repository->checkoutDetached($this->base);
        $other = $this->repository->craftMerge($this->head, '.github/workflows/ci.yml', $this->workflow('risky.yml'));
        $this->repository->checkout('main');
        $object = $this->repository->path.'/.git/objects/'.substr($other, 0, 2).'/'.substr($other, 2);
        self::assertTrue(unlink($object));
        $this->log = $this->stepLines(['HEAD is now at '.substr($other, 0, 12).' Merge', 'Failed asserting that 1 is identical to 2.']);

        $result = $this->failedJobs()->resultOf('widget', new ChangeId(self::PULL), $this->ci());

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    public function testALogThatNamesAnIdOfAnObjectThatIsNotACommitReturnsTheCountAlone(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $blob = sha1('blob '.strlen("<?php\n")."\0<?php\n");
        $this->log = $this->stepLines(['HEAD is now at '.substr($blob, 0, 12).' Merge', 'Failed asserting that 1 is identical to 2.']);

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    public function testALogThatNamesMoreCommitsThanTheMirrorIsAskedAboutReturnsTheCountAlone(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->stepLines([implode(' ', self::unknownCommitIds(GitHubCiExcerpt::MOST_NAMED_COMMITS + 1)), 'Failed asserting that 1 is identical to 2.']);

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([1, null], [$result->count, $result->excerpt]);
    }

    public function testAPrivateKeyBlockTheSelectionCutsOffBeforeItsEndLineLeavesNoneOfItsBodyLinesInTheExcerpt(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->stepLines(['Error: the key did not load', self::keyEdge('BEGIN'), ...array_fill(0, 25, self::keyBody()), self::keyEdge('END')]);

        $excerpt = $this->resultOfPullRequestSeven()->excerpt;

        self::assertSame("Error: the key did not load\n".Redaction::MARKER, $excerpt?->lines);
    }

    public function testAPrivateKeyBlockOpenedBeforeTheSelectedLinesAndStillOpenInThemReturnsTheCountAlone(): void
    {
        $this->head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = [
            '2026-12-01T10:00:03.5000000Z '.self::keyEdge('BEGIN'),
            ...$this->stepLines(['Error: '.self::keyBody(), self::keyBody(), self::keyEdge('END')]),
        ];

        $result = $this->resultOfPullRequestSeven();

        self::assertSame([1, null, 1], [$result->count, $result->excerpt, $this->downloads]);
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('.github/workflows/ci.yml', $this->workflow('contained.yml'));
        $this->base = $this->repository->objectAt('main');
        $this->repository->checkoutNewBranch('head');
        $this->mirror = $this->repository->path.'/.git';
        $this->log = $this->stepLines(['Failed asserting that 1 is identical to 2.']);
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    // Built at run time, because the secret gate refuses a token's shape in a committed file.
    private static function token(): string
    {
        return 'ghp_'.str_repeat('a1B2', 9);
    }

    // Stamped inside the failed step's window (10:00:04 to 10:00:07) and after its own command echo, because only such lines can be selected.
    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function stepLines(array $lines): array
    {
        $stamped = array_map(static fn (int $index, string $line): string => sprintf('2026-12-01T10:00:05.%07dZ %s', $index + 1, $line), array_keys($lines), $lines);

        return ['2026-12-01T10:00:04.1000000Z ##[group]Run vendor/bin/phpunit', '2026-12-01T10:00:04.2000000Z ##[endgroup]', ...$stamped];
    }

    private function resultOfPullRequestSeven(): FailedJobsResult
    {
        $this->prepareRun();

        return $this->failedJobs()->resultOf('widget', new ChangeId(self::PULL), $this->ci());
    }

    // The merge is written by git merge, because that is how the forge writes a pull request's test merge of the run base and the head.
    private function prepareRun(): void
    {
        $merge = $this->mergeOn($this->base);
        $this->repository->checkout('main');
        $this->run = ['id' => 901, 'workflow_id' => 10, 'run_number' => 3, 'run_attempt' => 1, 'event' => 'pull_request', 'head_sha' => $this->head, 'status' => 'completed', 'conclusion' => 'failure', 'created_at' => '2026-12-01T09:59:00Z', 'pull_requests' => [['number' => 7, 'base' => ['sha' => $this->base]]]];
        $this->pull = ['number' => 7, 'merge_commit_sha' => $merge];
    }

    private function mergeOn(string $base): string
    {
        $this->repository->checkoutDetached($base);
        $merge = $this->repository->merge($this->head);
        $this->repository->checkout('main');

        return $merge;
    }

    private function failedJobs(): GitHubFailedJobs
    {
        return new RecordedFailedJobs($this->answer(...), new MockHttpClient($this->download(...)), $this->mirror)->failedJobs();
    }

    private function answer(string $method, string $url): ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->requests[] = $method.' '.$path;

        return match ($path) {
            '/repos/acme/widget/actions/runs' => new MockResponse($this->listing('workflow_runs', [$this->run])),
            '/repos/acme/widget/actions/runs/901/jobs' => new MockResponse($this->listing('jobs', [$this->failedJob()])),
            '/repos/acme/widget/pulls/7' => new MockResponse(json_encode($this->pull, JSON_THROW_ON_ERROR)),
            '/repos/acme/widget/actions/jobs/42/logs' => new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: '.self::SIGNED]]),
            default => throw new LogicException('No recorded answer for '.$url),
        };
    }

    /**
     * @param list<array<mixed>> $entries
     */
    private function listing(string $key, array $entries): string
    {
        return json_encode(['total_count' => count($entries), $key => $entries], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<mixed>
     */
    private function failedJob(): array
    {
        $job = json_decode((string) file_get_contents(__DIR__.'/Fixtures/ci_failed_job.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($job);

        return ['id' => 42, 'run_id' => 901, 'run_attempt' => 1, 'status' => 'completed', 'conclusion' => 'failure', 'steps' => $job['steps']];
    }

    private function download(string $method, string $url): ResponseInterface
    {
        ++$this->downloads;

        return new MockResponse(implode("\n", $this->log)."\n", ['http_code' => $this->downloadStatus]);
    }

    private function ci(): CiState
    {
        return new CiState(new CommitId($this->head), [new CiRun(new CiRunOrigin('ci', 'pull_request', null), CiRunState::Failed, new DateTimeImmutable('2026-12-01T09:59:00Z'), 3)]);
    }

    private function workflow(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/workflows/'.$name);
    }

    private function assertCountAloneWithoutTheLog(?callable $patch = null): void
    {
        $this->prepareRun();
        if (null !== $patch) {
            $patch();
        }

        $result = $this->failedJobs()->resultOf('widget', new ChangeId(self::PULL), $this->ci());

        self::assertSame([1, null], [$result->count, $result->excerpt]);
        self::assertSame([[], 0], [array_values(array_filter($this->requests, static fn (string $request): bool => str_contains($request, '/logs'))), $this->downloads]);
    }

    private static function keyEdge(string $edge): string
    {
        return str_repeat('-', 5).$edge.' RSA PRIVATE KEY'.str_repeat('-', 5);
    }

    // In the shape of a pinned action's commit, because real logs name such commits and the bound must hold before git is asked.
    /**
     * @return list<string>
     */
    private static function unknownCommitIds(int $count): array
    {
        return array_map(static fn (int $id): string => sprintf('%040x', $id), range(1, $count));
    }

    // Searched at run time, because two blob contents whose IDs share seven hex digits turn up after some ten thousand tries.
    /**
     * @return array{string, string, string}
     */
    private static function twoBlobsSharingAnAbbreviation(): array
    {
        $seen = [];
        for ($index = 0; $index < 1_000_000; ++$index) {
            $content = $index."\n";
            $abbreviation = substr(sha1('blob '.strlen($content)."\0".$content), 0, 7);
            if (isset($seen[$abbreviation])) {
                return [$abbreviation, $seen[$abbreviation], $content];
            }
            $seen[$abbreviation] = $content;
        }

        throw new LogicException('No two blobs share an abbreviation.');
    }

    private static function keyEdgeWith(string $control): string
    {
        return str_repeat('-', 5).'BEGIN RSA'.$control.' PRIVATE KEY'.str_repeat('-', 5);
    }

    private static function keyEdgeSplitBy(string $edge, string $control): string
    {
        return str_repeat('-', 5).$edge.' RSA PRIV'.$control.'ATE KEY'.str_repeat('-', 5);
    }

    // Plain filler, because the secret gate refuses key-shaped body lines in a committed file.
    private static function keyBody(): string
    {
        return str_repeat('QUJD', 8);
    }
}
