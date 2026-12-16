<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\CiDefinition;
use Intakt\Plugin\GitHubForge\Domain\CiFinding;
use Intakt\Plugin\GitHubForge\Domain\CiRunRevisions;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\CiWorkflows;
use Intakt\Plugin\GitHubForge\Domain\CommitNotRead;
use Intakt\Plugin\GitHubForge\Domain\ContainedTrigger;
use Intakt\Plugin\GitHubForge\Domain\DecidingWorkflowRun;
use Intakt\Plugin\GitHubForge\Domain\EligibleJobLog;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\HostedRunnerLabel;
use Intakt\Plugin\GitHubForge\Domain\LogCommitIds;
use Intakt\Plugin\GitHubForge\Domain\SecretReferences;
use Intakt\Plugin\GitHubForge\Domain\TokenPermissions;
use Intakt\Plugin\GitHubForge\Domain\WorkflowBlockValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowEntry;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFile;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFileScan;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFinding;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFormNotRead;
use Intakt\Plugin\GitHubForge\Domain\WorkflowInlineValue;
use Intakt\Plugin\GitHubForge\Domain\WorkflowLine;
use Intakt\Plugin\GitHubForge\Domain\WorkflowMapping;
use Intakt\Plugin\GitHubForge\Domain\WorkflowReader;
use Intakt\Plugin\GitHubForge\Domain\WorkflowRisk;
use Intakt\Plugin\GitHubForge\Domain\WorkflowScalar;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSequence;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSide;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\CiExcerptEligibility;
use Intakt\Plugin\GitHubForge\Infrastructure\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\FailedJobOfChange;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubFailedJobs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubRunBases;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\IssueRead;
use Intakt\Plugin\GitHubForge\Infrastructure\LoggedRunMerge;
use Intakt\Plugin\GitHubForge\Infrastructure\LogMoment;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
use Intakt\Plugin\GitHubForge\Infrastructure\MainWorkflowHistory;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Plugin\GitHubForge\Infrastructure\NextLinks;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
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

#[CoversClass(GitHubCiExcerpt::class)]
#[CoversClass(LoggedRunMerge::class)]
#[CoversClass(EligibleJobLog::class)]
#[CoversClass(MirrorCommits::class)]
#[CoversClass(GitHubFailedJobs::class)]
#[CoversClass(GitHubRunBases::class)]
#[UsesClass(GitHubCiJobs::class)]
#[UsesClass(LogCommitIds::class)]
#[UsesClass(LogStamps::class)]
#[UsesClass(LogMoment::class)]
#[UsesClass(GitHubJobLogs::class)]
#[UsesClass(CiExcerptEligibility::class)]
#[UsesClass(MirrorWorkflows::class)]
#[UsesClass(MainWorkflowHistory::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(CommitIdMalformed::class)]
#[UsesClass(CommitNotRead::class)]
#[UsesClass(CiRunRevisions::class)]
#[UsesClass(CiScan::class)]
#[UsesClass(CiScanResult::class)]
#[UsesClass(CiWorkflows::class)]
#[UsesClass(CiFinding::class)]
#[UsesClass(CiDefinition::class)]
#[UsesClass(WorkflowFile::class)]
#[UsesClass(WorkflowFileScan::class)]
#[UsesClass(WorkflowReader::class)]
#[UsesClass(WorkflowInlineValue::class)]
#[UsesClass(WorkflowBlockValue::class)]
#[UsesClass(TokenPermissions::class)]
#[UsesClass(SecretReferences::class)]
#[UsesClass(WorkflowLine::class)]
#[UsesClass(WorkflowEntry::class)]
#[UsesClass(WorkflowMapping::class)]
#[UsesClass(WorkflowScalar::class)]
#[UsesClass(WorkflowSequence::class)]
#[UsesClass(WorkflowFinding::class)]
#[UsesClass(WorkflowFormNotRead::class)]
#[UsesClass(WorkflowRisk::class)]
#[UsesClass(WorkflowSide::class)]
#[UsesClass(HostedRunnerLabel::class)]
#[UsesClass(ContainedTrigger::class)]
#[UsesClass(DecidingWorkflowRun::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(IssueRead::class)]
#[UsesClass(NextLinks::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
final class GitHubCiExcerptTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widget/pull/7';
    // Made up in the shape of GitHub's signed storage address, because a real one would be a credential.
    private const string SIGNED = 'https://logs.example.com/actions-results/job-42/logs.txt?sig=signed-part';

    private TemporaryRepository $repository;
    private string $base;
    private string $mirror;
    private int $jobAttempt = 1;
    private ?string $runBase = null;

    private string $pullEntries = 'one';
    private string $log = '';
    private bool $logReadable = true;
    private string $headOfTheRun = '';

    public function testTheFailedJobOfARunTiedToContainedWorkflowsIsEligibleWithTheLinesItWasCheckedOn(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped('Error: a test failed');

        $eligible = $this->eligibleLogOf($head);

        self::assertNotNull($eligible);
        self::assertSame(42, $eligible->job['id']);
        self::assertSame(explode("\n", $this->log), $eligible->lines);
    }

    public function testARiskyWorkflowOnTheHeadWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testARiskyWorkflowOnMainWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkout('main');
        $this->base = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testARiskyWorkflowOnlyTheScannedMergeHoldsWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->repository->checkoutDetached($this->base);
        $merge = $this->repository->craftMerge($head, '.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->repository->checkout('main');
        $this->log = $this->checkoutLog($merge, $head);

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAnUnreadableWorkflowWithholdsEligibility(): void
    {
        symlink('ci.yml', $this->repository->path.'/.github/workflows/linked.yml');
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAScanThatCannotReadTheMirrorWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->mirror = $this->repository->path.'/missing';

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAMirrorTheCheckoutCannotNameWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $checkouts = self::createStub(BuildCheckout::class);
        $checkouts->method('mirrorOf')->willThrowException(BuildCheckoutFailed::because(new LogicException('no such project')));

        self::assertNull($this->eligibleLogWith($checkouts, $head));
    }

    public function testAnAbbreviatedMergeIdMissingFromTheMirrorWithholdsEligibilityThoughTheScannedMergeClears(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $missing = $this->absentAbbreviation(range(10, 15));
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped(sprintf('HEAD is now at %s Merge %s into %s', $missing, $head, $this->base));

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testALongDecimalNumberNoObjectOfTheMirrorStartsWithWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head)."\n".$this->stamped('Version: '.$this->absentAbbreviation(range(0, 9)).'.1');

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAnAbbreviationOfTheScannedMergeKeepsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped(sprintf('HEAD is now at %s Merge %s into %s', substr($merge, 0, 7), $head, $this->base));

        self::assertNotNull($this->eligibleLogOf($head));
    }

    public function testAnotherMergeOfTheRunBaseAndHeadInTheLogWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->repository->checkoutDetached($this->base);
        $other = $this->repository->craftMerge($head, 'README.md', "other\n");
        $this->repository->checkout('main');
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped('HEAD is now at '.substr($other, 0, 9));

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testALogNamingOnlyTheClearedMergeWithholdsEligibilityWhileTheMirrorHoldsARiskyMergeOfTheSameBaseAndHead(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->repository->checkoutDetached($this->base);
        $this->repository->craftMerge($head, '.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->repository->checkout('main');
        $this->log = $this->checkoutLog($merge, $head);

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAStoredCommitGitCannotReadWithholdsEligibilityBecauseItCouldBeAnotherMergeOfTheRun(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->repository->checkoutDetached($this->base);
        $crafted = $this->repository->craftMerge($head, '.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->repository->checkout('main');
        $this->repository->corruptObject($crafted);
        $this->log = $this->checkoutLog($merge, $head);

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAMergeOfTheHeadIntoAnOlderBaseInTheLogWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->repository->checkoutDetached($this->base.'^');
        $older = $this->repository->merge($head);
        $this->repository->checkout('main');
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped('HEAD is now at '.substr($older, 0, 7));

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testALogThatNamesNoMergeWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->forgeMerge($head);
        $this->log = $this->stamped(sprintf('Merge %s into %s', $head, $this->base));

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAnAmbiguousAbbreviationWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $prefix = $this->twoBlobsSharingAPrefix();
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped('object '.$prefix);

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAnObjectThatIsNoCommitWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $tree = $this->repository->objectAt($merge.'^{tree}');
        $tag = $this->repository->annotatedTag('v1', $this->base);

        foreach ([$tree, $tag] as $object) {
            $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped('object '.$object);
            self::assertNull($this->eligibleLogOf($head), $object);
        }
    }

    public function testAnUnrelatedCommitTheLogNamesKeepsEligibility(): void
    {
        $older = $this->repository->objectAt($this->base.'^');
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped('Compared with '.strtoupper(substr($older, 0, 10)));

        self::assertNotNull($this->eligibleLogOf($head));
    }

    public function testAJobOfANewerAttemptCannotBorrowTheScanOfTheRunsAttempt(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->jobAttempt = 2;

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testARunBaseThatIsNotTheMergesFirstParentWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->runBase = $this->repository->objectAt($this->base.'^');

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testARunWhosePullRequestEntryNamesNoBaseWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->runBase = '';

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testARunListingThePullRequestTwiceWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->pullEntries = 'twice';

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testARunWhosePullRequestEntryNamesAnotherHeadWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->pullEntries = 'naming another head';

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testAnEntryForAnotherPullRequestBesideTheRunsOwnKeepsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->pullEntries = 'with another pull request';

        self::assertNotNull($this->eligibleLogOf($head));
    }

    public function testALogThatCannotBeReadWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $this->log = $this->checkoutLog($this->forgeMerge($head), $head);
        $this->logReadable = false;

        self::assertNull($this->eligibleLogOf($head));
    }

    public function testALogNamingAsManyCommitIdsAsTheCapStaysEligible(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped(implode(' ', $this->abbreviationsBesides($merge, LoggedRunMerge::MOST_COMMIT_IDS - 1)));

        self::assertNotNull($this->eligibleLogOf($head));
    }

    public function testALogNamingMoreCommitIdsThanTheCapWithholdsEligibility(): void
    {
        $head = $this->repository->commitFile('src/app.php', "<?php\n");
        $merge = $this->forgeMerge($head);
        $this->log = $this->checkoutLog($merge, $head)."\n".$this->stamped(implode(' ', $this->abbreviationsBesides($merge, LoggedRunMerge::MOST_COMMIT_IDS)));

        self::assertNull($this->eligibleLogOf($head));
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

    private function stamped(string $text): string
    {
        return '2026-11-02T09:00:01.1234567Z '.$text;
    }

    /**
     * @param list<int> $digits
     */
    private function absentAbbreviation(array $digits): string
    {
        foreach ($digits as $digit) {
            $candidate = str_repeat(dechex($digit), 8);
            if ('' === trim(new MirrorCommits(new HardenedGit())->run($this->mirror, ['rev-parse', '--disambiguate='.$candidate])->getOutput())) {
                return $candidate;
            }
        }

        throw new LogicException('Every repeated digit names an object.');
    }

    // Two blobs whose names share seven digits, found by hashing as git does, so the abbreviation names two objects.
    private function twoBlobsSharingAPrefix(): string
    {
        $seen = [];
        for ($i = 0;; ++$i) {
            $content = 'blob '.$i."\n";
            $prefix = substr(sha1('blob '.strlen($content)."\0".$content), 0, 7);
            if (isset($seen[$prefix])) {
                $this->repository->checkoutNewBranch('blobs');
                $this->repository->commitFile('a.txt', $seen[$prefix]);
                $this->repository->commitFile('b.txt', $content);
                $this->repository->checkout('main');

                return $prefix;
            }
            $seen[$prefix] = $content;
        }
    }

    /**
     * @return list<string>
     */
    private function abbreviationsBesides(string $merge, int $count): array
    {
        $commits = array_filter(explode("\n", $this->repository->log('--format=%H', $this->base.'^')), static fn (string $commit): bool => '' !== $commit);
        $ids = [];
        foreach ([$merge, ...$commits] as $commit) {
            foreach (range(8, 40) as $length) {
                $ids[] = substr($commit, 0, $length);
            }
        }

        return array_slice($ids, 0, $count);
    }

    private function eligibleLogOf(string $head): ?EligibleJobLog
    {
        $checkouts = self::createStub(BuildCheckout::class);
        $checkouts->method('mirrorOf')->willReturn($this->mirror);

        return $this->eligibleLogWith($checkouts, $head);
    }

    private function eligibleLogWith(BuildCheckout $checkouts, string $head): ?EligibleJobLog
    {
        [$failedJobs, $excerpt] = $this->wired($checkouts);
        $ci = $this->ciOf($head);
        $change = new ChangeId(self::PULL);
        try {
            $first = array_first($failedJobs->failedJobsOfChange(new RepositoryAddress('acme', 'widget'), $change, $ci));
        } catch (ForgeReadFailed) {
            return null;
        }
        self::assertNotNull($first);

        return $excerpt->eligibleLogOf(new FailedJobOfChange('widget', $change, $ci, $first['run'], $first['job']));
    }

    /**
     * @return array{GitHubFailedJobs, GitHubCiExcerpt}
     */
    private function wired(BuildCheckout $checkouts): array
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

        return [new GitHubFailedJobs($listing, $repositories, $moments, new GitHubCiRuns($moments, $clock)), new GitHubCiExcerpt(
            $repositories,
            $listing,
            new GitHubRunBases(),
            new GitHubJobLogs($calls, $checkedTokens, new MockHttpClient(fn (): MockResponse => new MockResponse($this->log))),
            $checkouts,
            new LoggedRunMerge(new LogStamps($moments), $commits),
            new CiExcerptEligibility(new MirrorWorkflows($commits), $commits, new MainWorkflowHistory($commits), $scan),
            new CiLogExcerpt(new LogStamps($moments)),
            new HeldCredentialRedactor(new Redaction(), new HeldCredentials([])),
        )];
    }

    private function answer(string $method, string $url): ResponseInterface
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match ($method.' '.$path) {
            'GET /repos/acme/widget/actions/runs' => new MockResponse($this->listing('workflow_runs', [$this->workflowRun()])),
            'GET /repos/acme/widget/actions/runs/701/jobs' => new MockResponse($this->listing('jobs', [
                ['id' => 41, 'run_id' => 701, 'run_attempt' => $this->jobAttempt, 'status' => 'completed', 'conclusion' => 'success'],
                ['id' => 42, 'run_id' => 701, 'run_attempt' => $this->jobAttempt, 'status' => 'completed', 'conclusion' => 'failure'],
            ])),
            'GET /repos/acme/widget/actions/jobs/42/logs' => $this->logReadable ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: '.self::SIGNED]]) : new MockResponse('{"message":"Not Found"}', ['http_code' => 404]),
            default => throw new LogicException('No recorded answer for '.$method.' '.$url),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function workflowRun(): array
    {
        $head = $this->headOfTheRun;
        $base = $this->runBase ?? $this->base;
        $entry = ['number' => 7, 'head' => ['sha' => $head], 'base' => '' === $base ? [] : ['sha' => $base]];

        return [
            'id' => 701, 'workflow_id' => 10, 'run_number' => 8, 'run_attempt' => 1, 'event' => 'pull_request', 'head_sha' => $head,
            'status' => 'completed', 'conclusion' => 'failure', 'created_at' => '2026-11-02T09:00:00Z',
            'pull_requests' => match ($this->pullEntries) {
                'twice' => [$entry, $entry],
                'with another pull request' => [$entry, ['number' => 8, 'head' => ['sha' => $this->base], 'base' => ['sha' => $this->base]]],
                'naming another head' => [['head' => ['sha' => $this->base]] + $entry],
                default => [$entry],
            },
        ];
    }

    /**
     * @param list<array<mixed>> $entries
     */
    private function listing(string $key, array $entries): string
    {
        return json_encode(['total_count' => count($entries), $key => $entries], JSON_THROW_ON_ERROR);
    }

    private function ciOf(string $head): CiState
    {
        $this->headOfTheRun = $head;

        return new CiState(new CommitId($head), [new CiRun(new CiRunOrigin('ci', 'pull_request', null), CiRunState::Failed, new DateTimeImmutable('2026-11-02T09:00:00Z'), 8)]);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/workflows/'.$name);
    }
}
