<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Git\Contract\RevisedCommit;
use Intakt\Core\Git\Domain\ApprovalFloors;
use Intakt\Core\Git\Domain\ChangedPath;
use Intakt\Core\Git\Domain\ChangeNotRead;
use Intakt\Core\Git\Domain\ProtectedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\UnchangedFloorPathsOfRepository;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Plugin\Forge\Contract\BinaryFiles;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\GitHubForgeServices;
use Intakt\Plugin\GitHubForge\Domain\ChangeNotShown;
use Intakt\Plugin\GitHubForge\Domain\CiDefinition;
use Intakt\Plugin\GitHubForge\Domain\CiFinding;
use Intakt\Plugin\GitHubForge\Domain\CiScan;
use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\CiWorkflows;
use Intakt\Plugin\GitHubForge\Domain\ContainedTrigger;
use Intakt\Plugin\GitHubForge\Domain\HeldChange;
use Intakt\Plugin\GitHubForge\Domain\HostedRunnerLabel;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\OwnerSendBack;
use Intakt\Plugin\GitHubForge\Domain\PushApproval;
use Intakt\Plugin\GitHubForge\Domain\PushRequest;
use Intakt\Plugin\GitHubForge\Domain\SecretReferences;
use Intakt\Plugin\GitHubForge\Domain\TaskIssue;
use Intakt\Plugin\GitHubForge\Domain\TokenPermissions;
use Intakt\Plugin\GitHubForge\Domain\UnchangedFloors;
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
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCommentEdits;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubIssueComments;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorChange;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorCommits;
use Intakt\Plugin\GitHubForge\Infrastructure\MirrorWorkflows;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\HeldRevision;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\OwnerPushAnswer;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\PushApprovalCommand;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\PushApprovalInput;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\PushDecision;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\PushGate;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\PushOutcome;
use Intakt\Plugin\GitHubForge\UseCase\ApprovePush\RequestOnIssue;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Core\Build\UseCase\SizeTask\KindRefusingLedger;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Watchdog\BeforeTheLock;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(PushApprovalCommand::class)]
#[CoversClass(PushGate::class)]
#[CoversClass(PushDecision::class)]
#[CoversClass(PushOutcome::class)]
#[CoversClass(PushApprovalInput::class)]
#[CoversClass(OwnerPushAnswer::class)]
#[CoversClass(RequestOnIssue::class)]
#[UsesClass(HeldRevision::class)]
#[UsesClass(UnchangedFloors::class)]
#[UsesClass(UnchangedFloorPathsOfRepository::class)]
#[UsesClass(ChangedPaths::class)]
#[UsesClass(ChangedPath::class)]
#[UsesClass(ChangeNotRead::class)]
#[UsesClass(ApprovalFloors::class)]
#[UsesClass(ProtectedPaths::class)]
#[UsesClass(FloorHit::class)]
#[UsesClass(Paths::class)]
#[UsesClass(RevisedCommit::class)]
#[UsesClass(RepositoryAttributesRefused::class)]
#[UsesClass(OwnerSendBack::class)]
#[UsesClass(GitHubCommentEdits::class)]
#[UsesClass(HeldPush::class)]
#[UsesClass(HeldPushWaits::class)]
#[UsesClass(HeldPushNotRecorded::class)]
#[UsesClass(TaskIssue::class)]
#[UsesClass(MirrorChange::class)]
#[UsesClass(BinaryFiles::class)]
#[UsesClass(MirrorWorkflows::class)]
#[UsesClass(MirrorCommits::class)]
#[UsesClass(GitHubIssueComments::class)]
#[UsesClass(SecretScan::class)]
#[UsesClass(PushApproval::class)]
#[UsesClass(PushRequest::class)]
#[UsesClass(ChangeNotShown::class)]
#[UsesClass(HeldChange::class)]
#[UsesClass(IssueComment::class)]
#[UsesClass(ForgeReadFailed::class)]
#[UsesClass(ForgeWriteFailed::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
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
final class PushApprovalCommandTest extends TestCase
{
    private const string VARIABLE_RUNNER = "name: checks\non: push\npermissions:\n  contents: read\njobs:\n  check:\n    runs-on: \${{ vars.RUNNER }}\n    steps:\n      - run: bin/check\n";

    private TemporaryRepository $repository;
    private ScriptedIssue $issue;
    private LockFactory $locks;
    private KindRefusingLedger $ledger;

    /** @var array<string, list<string>> */
    private array $floors = [];

    public function testACiChangeInsideTheEnvelopePushesWithoutAskingTheOwner(): void
    {
        $this->repository->commitFile('bin/check', "#!/bin/sh\nexit 0\n");

        $tester = $this->execute();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("ci bin/check\npush: free (no risky CI change)\n", $tester->getDisplay());
        self::assertSame([], $this->issue->requests);
    }

    public function testARiskyWorkflowChangeStaysLocalAndTheIssueShowsItsCompleteDiff(): void
    {
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $head = $this->repository->commitFile('deploy.sh', "#!/bin/sh\ncurl example.invalid\n");

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringEndsWith(sprintf("push: held, the owner was asked on issue #7 to approve %s\n", $head), $tester->getDisplay());
        self::assertCount(1, $this->issue->posted());
        self::assertStringContainsString("```diff\ndiff --git a/.github/workflows/deploy.yml b/.github/workflows/deploy.yml\n", $this->issue->posted()[0]);
        self::assertStringContainsString("\n+".str_replace("\n", "\n+", rtrim($this->fixture('risky.yml')))."\n", $this->issue->posted()[0]);
        self::assertStringContainsString("diff --git a/deploy.sh b/deploy.sh\n", $this->issue->posted()[0]);
        self::assertStringContainsString("+#!/bin/sh\n+curl example.invalid\n```", $this->issue->posted()[0]);
        self::assertStringContainsString('    approve '.$head, $this->issue->posted()[0]);
    }

    public function testARunWhileTheRequestStandsPostsNoSecondOne(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->execute();

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringEndsWith(sprintf("push: held, still waiting for the owner's approve %s on issue #7\n", $head), $tester->getDisplay());
        self::assertCount(1, $this->issue->posted());
    }

    public function testTheOwnersApproveOfExactlyThisHeadLetsItPush(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->execute();
        $this->issue->byPerson('approve '.$head);

        $tester = $this->execute();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringEndsWith(sprintf("push: approved by the owner for %s\n", $head), $tester->getDisplay());
    }

    public function testAnApprovalOfAnEarlierHeadDoesNotLetANewHeadPush(): void
    {
        $earlier = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->issue->byPerson('approve '.$earlier);
        $this->repository->commitFile('deploy.sh', "#!/bin/sh\n");

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(1, $this->issue->posted());
    }

    public function testAnApproveGivenBeforeTheRequestWasPostedLeavesTheHeadHeld(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->issue->byPerson('approve '.$head);
        $this->execute();

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringEndsWith(sprintf("push: held, still waiting for the owner's approve %s on issue #7\n", $head), $tester->getDisplay());
    }

    public function testAHeadsMarkerInsideAnotherHeadsDiffIsNoRequestForIt(): void
    {
        $target = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $later = $this->repository->commitFile('notes.txt', new PushRequest()->marker($target)."\n");
        $this->execute($later);
        $this->issue->byPerson('approve '.$target);

        $tester = $this->execute($target);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringEndsWith(sprintf("push: held, the owner was asked on issue #7 to approve %s\n", $target), $tester->getDisplay());
        self::assertCount(2, $this->issue->posted());
    }

    public function testARequestWhoseTextWasReplacedIsNoRequestForTheHead(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->execute();
        $this->issue->comments[0]['body'] = "Only a harmless README edit.\n".new PushRequest()->marker($head);
        $this->issue->comments[0]['updated_at'] = '2026-11-25T10:05:00Z';
        $this->issue->byPerson('approve '.$head);

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringEndsWith(sprintf("push: held, the owner was asked on issue #7 to approve %s\n", $head), $tester->getDisplay());
        self::assertCount(2, $this->issue->posted());
    }

    public function testARequestEditedBackToItsTextIsNoRequestForTheHead(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->execute();
        $this->issue->comments[0]['updated_at'] = '2026-11-25T10:05:00Z';
        $this->issue->byPerson('approve '.$head);

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringEndsWith(sprintf("push: held, the owner was asked on issue #7 to approve %s\n", $head), $tester->getDisplay());
        self::assertCount(2, $this->issue->posted());
    }

    public function testARiskyChangeThatAddsAPngIsAskedForWithThePngNamedByItsSizeAndBlobIds(): void
    {
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $head = $this->repository->commitFile('assets/logo.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\xff\xd8");
        $blob = $this->repository->objectAt($head.':assets/logo.png');

        $tester = $this->execute();

        self::assertStringEndsWith(sprintf("push: held, the owner was asked on issue #7 to approve %s\n", $head), $tester->getDisplay());
        self::assertStringContainsString("diff --git a/assets/logo.png b/assets/logo.png\nnew file mode 100644\nindex 0000000000000000000000000000000000000000..".$blob."\nBinary file, not shown: absent at the base, 18 bytes at the head\n", $this->issue->posted()[0]);
    }

    public function testAnApprovedChangeTheIssueCannotShowStaysHeldAndPostsNothing(): void
    {
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $head = $this->repository->commitFile('notes.txt', "caf\xe9\n");
        $this->issue->byPerson('approve '.$head);

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringStartsWith('push: held, the change cannot be shown in full and goes back to be split', $tester->getDisplay());
        self::assertSame([], $this->issue->posted());
    }

    public function testARiskyChangeThatAddsAScriptWithANulByteStaysHeldAndPostsNothing(): void
    {
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->repository->commitFile('tools/run.sh', "echo payload-ran\n# \0\n");

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringStartsWith('push: held, the change cannot be shown in full and goes back to be split: the diff holds a NUL byte', $tester->getDisplay());
        self::assertSame([], $this->issue->posted());
    }

    public function testAnotherAccountsApprovalLeavesTheHeadHeld(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->issue->byPerson('approve '.$head, 'maintainer');

        self::assertSame(Command::FAILURE, $this->execute()->getStatusCode());
    }

    public function testAnApproveAnAppPostedWithTheOwnersTokenLeavesTheHeadHeld(): void
    {
        $head = $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->issue->byOwnerThroughAnApp('approve '.$head, (int) ScriptedIssue::APP_ID);
        $this->issue->byOwnerThroughAnApp('approve '.$head, 999);

        self::assertSame(Command::FAILURE, $this->execute()->getStatusCode());
    }

    public function testAScriptChangeUnderARunnerFromAVariableIsHeldWithNoWorkflowChanged(): void
    {
        $this->repository->checkout('main');
        $this->repository->commitFile('.github/workflows/checks.yml', self::VARIABLE_RUNNER);
        $this->repository->checkout('head');
        $head = $this->repository->commitFile('bin/check', "#!/bin/sh\nexit 0\n");

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('main .github/workflows/checks.yml line 7: unreadable: the job check takes its runner from an expression the scan does not read', $tester->getDisplay());
        self::assertStringContainsString("ci bin/check\n", $tester->getDisplay());
        self::assertStringEndsWith(sprintf("push: held, the owner was asked on issue #7 to approve %s\n", $head), $tester->getDisplay());
    }

    public function testAFailedCommentReadHoldsThePush(): void
    {
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->issue->refusal = 502;

        $tester = $this->execute();

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame("push: held, nothing was decided: GitHub answered 502 to a read of the comments.\n", $tester->getDisplay());
    }

    public function testARequestGitHubStoresWithoutThisAppsMarkHoldsThePushAndSaysSo(): void
    {
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->issue->storedOtherwise = ['performed_via_github_app' => null];

        $tester = $this->execute();

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame("push: held, nothing was decided: GitHub stored the comment without this App's mark, so no run would find it as the request.\n", $tester->getDisplay());
    }

    public function testAHeadThatIsNoCommitHoldsThePush(): void
    {
        $tester = $this->execute('missing');

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame("push: held, nothing was decided: missing names no commit of the repository\n", $tester->getDisplay());
    }

    public function testADiffWithASecretIsNotPostedAndGoesBack(): void
    {
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->repository->commitFile('deploy.pem', AppKey::generate()->private);

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame("push: held, the change cannot be shown in full and goes back to be split: the diff holds text the secret scan finds, so it is not posted\n", $tester->getDisplay());
        self::assertSame([], $this->issue->posted());
    }

    public function testAChangeTooLargeForOneCommentIsNotPostedAndGoesBack(): void
    {
        $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
        $this->repository->commitFile('data.txt', str_repeat("line\n", intdiv(PushRequest::MAX_CHARACTERS, 5)));

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('more than one comment holds (65536), so the change must be split', $tester->getDisplay());
        self::assertSame([], $this->issue->posted());
    }

    public function testASecondRunWhileOneAsksTheOwnerHoldsThePushAndPostsNothing(): void
    {
        $this->riskyHead();
        $busy = $this->locks->createLock(GitHubForgeServices::PUSH_REQUEST_LOCK_PREFIX.'6:widget.7');
        $busy->acquire();

        $tester = $this->execute();

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame("push: held, nothing was decided: Another run is deciding about a push of this issue.\n", $tester->getDisplay());
        self::assertSame([], $this->issue->requests);
    }

    /**
     * @return iterable<string, array{Closure(self): void, string}>
     */
    public static function newerRevisions(): iterable
    {
        yield 'needs no approval' => [static function (self $test): void {
            $test->repository->removeFile('.github/workflows/deploy.yml');
            $test->execute();
        }, 'push: free'];
        yield 'asked about and approved' => [static function (self $test): void {
            $newer = $test->repository->commitFile('deploy.sh', "#!/bin/sh\n");
            $test->execute();
            $test->issue->byPerson('approve '.$newer);
            $test->execute();
        }, 'push: approved by the owner'];
        yield 'asked about and waiting' => [static function (self $test): void {
            $test->repository->commitFile('deploy.sh', "#!/bin/sh\n");
            $test->execute();
        }, 'push: held, still waiting'];
    }

    // The newer revision decided right before the older run takes the lock, because only that order lets a run that read its commit without the lock ask about it when nothing waits any more.
    /**
     * @param Closure(self): void $decideNewer
     */
    #[DataProvider('newerRevisions')]
    public function testARunThatComesLateToTheLockDecidesAboutTheNewerRevision(Closure $decideNewer, string $said): void
    {
        $this->riskyHead();
        $store = new BeforeTheLock(new InMemoryStore());
        $this->locks = new LockFactory($store);
        $left = null;
        $store->runFirst(function () use ($decideNewer, &$left): void {
            $this->repository->checkout('head');
            $decideNewer($this);
            $this->repository->checkout('main');
            $left = [$this->lines(), $this->issue->posted()];
        });

        $late = $this->execute();

        self::assertStringContainsString($said, $late->getDisplay());
        self::assertSame($left, [$this->lines(), $this->issue->posted()]);
    }

    // The newer run forced into the older one's read of the issue, because the older one records its own wait only after that read.
    public function testANewerRunDecidesOnlyAfterTheOlderOneAndThenTakesOverItsWait(): void
    {
        $older = $this->riskyHead();
        $newer = $this->repository->commitFile('deploy.sh', "#!/bin/sh\n");
        $during = 'not tried';
        $this->issue->whileCommentsAreRead = function () use ($newer, &$during): void { $during = $this->execute($newer)->getDisplay(); };

        $this->execute($older);
        $this->execute($newer);

        self::assertSame("push: held, nothing was decided: Another run is deciding about a push of this issue.\n", $during);
        self::assertEquals([$this->held($newer)], $this->waits()->standing());
    }

    public function testARequestWaitsForTheOwnerOnceHoweverOftenThePushIsLookedAt(): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $this->execute();

        self::assertSame(['push_approval_asked '.$head], $this->lines());
        self::assertEquals([$this->held($head)], $this->waits()->standing());
    }

    public function testARequestTheLedgerDoesNotKnowIsRecordedWithoutASecondComment(): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $this->ledger = self::emptyLedger();

        $this->execute();

        self::assertCount(1, $this->issue->posted());
        self::assertEquals([$this->held($head)], $this->waits()->standing());
    }

    public function testAChangeThatNeedsNoApprovalNeverWaits(): void
    {
        $this->repository->commitFile('bin/check', "#!/bin/sh\nexit 0\n");

        $this->execute();

        self::assertSame([], $this->lines());
    }

    public function testTheOwnersApproveEndsTheWait(): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $this->issue->byPerson('approve '.$head);
        $this->execute();
        $this->execute();

        self::assertSame(['push_approval_asked '.$head, 'push_approval_ended '.$head], $this->lines());
    }

    public function testAnApproveTheOwnerDeletesMakesThePushWaitAgain(): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $this->issue->byPerson('approve '.$head);
        $this->execute();
        array_pop($this->issue->comments);

        $this->execute();

        self::assertEquals([$this->held($head)], $this->waits()->standing());
    }

    public function testASendBackOfTheOwnerEndsTheWaitAndAsksNoSecondTime(): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $this->issue->byPerson('changes '.$head.' use a hosted runner');
        $sentBack = $this->execute();
        // The request edited away, because a missing request is otherwise posted again.
        $this->issue->comments[0]['updated_at'] = '2026-11-25T10:05:00Z';
        $again = $this->execute();

        self::assertSame([Command::FAILURE, Command::FAILURE], [$sentBack->getStatusCode(), $again->getStatusCode()]);
        self::assertStringEndsWith(sprintf("push: held, the owner sent %s back on issue #7\n", $head), $sentBack->getDisplay());
        self::assertStringEndsWith(sprintf("push: held, the owner sent %s back on issue #7\n", $head), $again->getDisplay());
        self::assertCount(1, $this->issue->posted());
        self::assertSame(['push_approval_asked '.$head, 'push_approval_ended '.$head], $this->lines());
    }

    /**
     * @return iterable<string, array{list<string>, string, int}>
     */
    public static function answersInOrder(): iterable
    {
        yield 'sent back, then approved' => [['changes', 'approve'], 'approved by the owner', 0];
        yield 'approved, then sent back' => [['approve', 'changes'], 'the owner sent', 0];
    }

    /**
     * @param list<string> $commands
     */
    #[DataProvider('answersInOrder')]
    public function testTheNewestAnswerOfTheOwnerDecides(array $commands, string $said, int $waiting): void
    {
        $head = $this->riskyHead();
        $this->execute();
        foreach ($commands as $command) {
            $this->issue->byPerson($command.' '.$head);
        }

        self::assertStringContainsString($said, $this->execute()->getDisplay());
        self::assertCount($waiting, $this->waits()->standing());
    }

    /**
     * @return iterable<string, array{Closure(ScriptedIssue, string): void}>
     */
    public static function wordsThatSendNothingBack(): iterable
    {
        yield 'of another account' => [static fn (ScriptedIssue $issue, string $head) => $issue->byPerson('changes '.$head, 'maintainer')];
        yield 'of an App with the owner\'s token' => [static fn (ScriptedIssue $issue, string $head) => $issue->byOwnerThroughAnApp('changes '.$head, 999)];
        yield 'edited' => [static fn (ScriptedIssue $issue, string $head) => $issue->editedByOwner('changes '.$head)];
        yield 'edited in the second of the posting' => [static function (ScriptedIssue $issue, string $head): void {
            $issue->byPerson('changes '.$head);
            $issue->editedUnseen = ['IC_1'];
        }];
        yield 'about another commit' => [static fn (ScriptedIssue $issue) => $issue->byPerson('changes '.str_repeat('a', 40))];
    }

    /**
     * @param Closure(ScriptedIssue, string): void $say
     */
    #[DataProvider('wordsThatSendNothingBack')]
    public function testWordsThatAreNotTheOwnersSendBackLeaveThePushWaiting(Closure $say): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $say($this->issue, $head);

        $tester = $this->execute();

        self::assertStringEndsWith(sprintf("push: held, still waiting for the owner's approve %s on issue #7\n", $head), $tester->getDisplay());
        self::assertEquals([$this->held($head)], $this->waits()->standing());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function answersBeforeAnEditedApprove(): iterable
    {
        yield 'none' => [[], 'still waiting for the owner\'s approve'];
        yield 'a send-back' => [['changes'], 'the owner sent'];
        yield 'an approve nobody edited' => [['approve'], 'approved by the owner'];
    }

    /**
     * @param list<string> $before
     */
    #[DataProvider('answersBeforeAnEditedApprove')]
    public function testAnApproveEditedInTheSecondOfItsPostingChangesNoAnswer(array $before, string $said): void
    {
        $head = $this->riskyHead();
        $this->execute();
        foreach ([...$before, 'approve'] as $command) {
            $this->issue->byPerson($command.' '.$head);
        }
        $this->issue->editedUnseen = ['IC_'.(count($this->issue->comments) - 1)];

        self::assertStringContainsString($said, $this->execute()->getDisplay());
    }

    public function testARevisedHeldChangeWaitsInPlaceOfTheEarlierCommit(): void
    {
        $this->riskyHead();
        $this->execute();
        $revised = $this->repository->commitFile('deploy.sh', "#!/bin/sh\n");

        $this->execute();

        self::assertEquals([$this->held($revised)], $this->waits()->standing());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function answers(): iterable
    {
        yield 'approved' => ['approve'];
        yield 'sent back' => ['changes'];
    }

    #[DataProvider('answers')]
    public function testGoingBackToACommitTheOwnerAnsweredEndsTheWaitOfTheLaterOne(string $answer): void
    {
        $answered = $this->riskyHead();
        $this->execute();
        $this->repository->commitFile('deploy.sh', "#!/bin/sh\n");
        $this->execute();
        $this->issue->byPerson($answer.' '.$answered);

        $this->execute($answered);

        self::assertSame([], $this->waits()->standing());
    }

    public function testARevisionThatNeedsNoApprovalEndsTheEarlierWait(): void
    {
        $this->riskyHead();
        $this->execute();
        $this->repository->removeFile('.github/workflows/deploy.yml');

        $tester = $this->execute();

        self::assertStringEndsWith("push: free (no risky CI change)\n", $tester->getDisplay());
        self::assertSame([], $this->waits()->standing());
    }

    public function testARevisionThatGoesBackToBeSplitEndsTheEarlierWait(): void
    {
        $this->riskyHead();
        $this->execute();
        $this->repository->commitFile('data.txt', str_repeat("line\n", intdiv(PushRequest::MAX_CHARACTERS, 5)));

        $tester = $this->execute();

        self::assertStringStartsWith('push: held, the change cannot be shown in full and goes back to be split', $tester->getDisplay());
        self::assertSame([], $this->waits()->standing());
    }

    public function testAnIssueThatCannotBeReadLeavesTheWaitStanding(): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $this->issue->refusal = 502;

        self::assertSame(Command::INVALID, $this->execute()->getStatusCode());
        self::assertEquals([$this->held($head)], $this->waits()->standing());
    }

    /**
     * @return iterable<string, array{Closure(ScriptedIssue): void, int}>
     */
    public static function failedPosts(): iterable
    {
        yield 'refused' => [static function (ScriptedIssue $issue): void { $issue->postRefusal = 503; }, 0];
        yield 'kept as another App\'s, which no approve would answer' => [static function (ScriptedIssue $issue): void { $issue->storedOtherwise = ['performed_via_github_app' => null]; }, 0];
        yield 'stored while its answer was lost' => [static function (ScriptedIssue $issue): void { $issue->answerToAStoredPost = 502; }, 1];
        yield 'refused by an issue that cannot be read afterwards' => [static function (ScriptedIssue $issue): void { [$issue->postRefusal, $issue->refusalAfterAPost] = [503, 502]; }, 1];
    }

    /**
     * @param Closure(ScriptedIssue): void $fail
     */
    #[DataProvider('failedPosts')]
    public function testAFailedRequestWaitsOnlyWhereTheOwnerMayHaveBeenAsked(Closure $fail, int $waiting): void
    {
        $this->riskyHead();
        $fail($this->issue);

        self::assertSame(Command::INVALID, $this->execute()->getStatusCode());
        self::assertCount($waiting, $this->waits()->standing());
    }

    public function testAWaitThatCannotBeRecordedAsksNobodyAndHoldsThePush(): void
    {
        $head = $this->riskyHead();
        $this->ledger->refused = LedgerEventKind::PushApprovalAsked;

        $tester = $this->execute();

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame(sprintf("push: held, nothing was decided: The wait for the push approval of %s could not be recorded: the ledger is down\n", $head), $tester->getDisplay());
        self::assertSame([], $this->issue->posted());
    }

    // Held although the owner approved, because nobody looks at a pushed head's request again and its place would stay taken.
    public function testAnApprovedPushStaysHeldUntilTheEndOfItsWaitIsRecorded(): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $this->issue->byPerson('approve '.$head);
        $this->ledger->refused = LedgerEventKind::PushApprovalEnded;
        $refused = $this->execute()->getStatusCode();
        $this->ledger->refused = null;

        self::assertSame([Command::INVALID, Command::SUCCESS], [$refused, $this->execute()->getStatusCode()]);
        self::assertSame([], $this->waits()->standing());
    }

    public function testARevisedHeldRequestNamesTheFloorFileThatStayedAndNotTheOneThatChanged(): void
    {
        $answered = $this->answeredHead('approve');
        $revised = $this->repository->commitFile('gates/rule', "two\n");

        $tester = $this->execute();

        $request = $this->issue->posted()[1];
        self::assertStringEndsWith(sprintf("push: held, the owner was asked on issue #7 to approve %s\n", $revised), $tester->getDisplay());
        self::assertSame(['.github/workflows/deploy.yml'], self::namedUnchangedIn($request));
        self::assertStringContainsString(sprintf('as in `%s`, the commit of your last answer before this request', $answered), $request);
        self::assertStringContainsString('    approve '.$revised, $request);
        self::assertStringContainsString("\n+".str_replace("\n", "\n+", rtrim($this->fixture('risky.yml')))."\n", $request);
        self::assertStringContainsString("diff --git a/gates/rule b/gates/rule\n", $request);
        self::assertStringContainsString("\n+two\n", $request);
    }

    /**
     * @return iterable<string, array{Closure(TemporaryRepository): string}>
     */
    public static function reworksOfTheRule(): iterable
    {
        yield 'the executable bit' => [static fn (TemporaryRepository $repository): string => $repository->makeExecutable('gates/rule')];
        yield 'deleted' => [static fn (TemporaryRepository $repository): string => $repository->removeFile('gates/rule')];
        yield 'renamed' => [static function (TemporaryRepository $repository): string {
            rename($repository->path.'/gates/rule', $repository->path.'/gates/other');

            return $repository->commitFile('notes.txt', "renamed\n");
        }];
    }

    /**
     * @param Closure(TemporaryRepository): string $rework
     */
    #[DataProvider('reworksOfTheRule')]
    public function testAFloorFileThatChangedSinceTheAnswerIsNotNamed(Closure $rework): void
    {
        $this->answeredHead('approve');
        $rework($this->repository);

        $this->execute();

        self::assertSame(['.github/workflows/deploy.yml'], self::namedUnchangedIn($this->issue->posted()[1]));
    }

    /**
     * @return iterable<string, array{list<array{string, int}>, list<string>}>
     */
    public static function answersToEarlierCommits(): iterable
    {
        yield 'the second sent back after the first was approved' => [[['approve', 0], ['changes', 1]], ['.github/workflows/deploy.yml', 'gates/rule']];
        yield 'the first approved after the second was sent back' => [[['changes', 1], ['approve', 0]], ['.github/workflows/deploy.yml']];
    }

    /**
     * @param list<array{string, int}> $answers
     * @param list<string>             $named
     */
    #[DataProvider('answersToEarlierCommits')]
    public function testTheOwnersNewestAnswerToAnEarlierCommitIsTheOneTheListIsReadFrom(array $answers, array $named): void
    {
        $this->riskyHead();
        $commits = [$this->repository->commitFile('gates/rule', "one\n")];
        $this->execute();
        $commits[] = $this->repository->commitFile('gates/rule', "two\n");
        $this->execute();
        foreach ($answers as [$command, $commit]) {
            $this->issue->byPerson($command.' '.$commits[$commit]);
        }
        $this->repository->commitFile('notes.txt', "reworked\n");

        $this->execute();

        self::assertSame($named, self::namedUnchangedIn($this->issue->posted()[2]));
    }

    /**
     * @return iterable<string, array{Closure(ScriptedIssue, string): void, list<string>}>
     */
    public static function wordsOnAnEarlierCommit(): iterable
    {
        yield 'another account\'s' => [static fn (ScriptedIssue $issue, string $head) => $issue->byPerson('approve '.$head, 'maintainer'), []];
        yield 'an App\'s with the owner\'s token' => [static fn (ScriptedIssue $issue, string $head) => $issue->byOwnerThroughAnApp('changes '.$head, 999), []];
        yield 'an edited one' => [static fn (ScriptedIssue $issue, string $head) => $issue->editedByOwner('changes '.$head), []];
        yield 'one edited in the second of its posting' => [static function (ScriptedIssue $issue, string $head): void {
            $issue->byPerson('approve '.$head);
            $issue->editedUnseen = ['IC_1'];
        }, []];
        yield 'one about a commit nobody was asked about' => [static fn (ScriptedIssue $issue) => $issue->byPerson('changes '.str_repeat('a', 40)), []];
        yield 'the owner\'s send-back' => [static fn (ScriptedIssue $issue, string $head) => $issue->byPerson('changes '.$head.' narrow the runner'), ['.github/workflows/deploy.yml']];
    }

    /**
     * @param Closure(ScriptedIssue, string): void $say
     * @param list<string>                         $named
     */
    #[DataProvider('wordsOnAnEarlierCommit')]
    public function testOnlyAnAnswerOfTheOwnerThatCountsNamesFiles(Closure $say, array $named): void
    {
        $head = $this->riskyHead();
        $this->execute();
        $say($this->issue, $head);
        $this->repository->commitFile('notes.txt', "reworked\n");

        $this->execute();

        self::assertSame($named, self::namedUnchangedIn($this->issue->posted()[1]));
    }

    public function testAnApproveGivenBeforeItsRequestNamesNoFile(): void
    {
        $head = $this->riskyHead();
        $this->issue->byPerson('approve '.$head);
        $this->execute();
        $this->repository->commitFile('notes.txt', "reworked\n");

        $this->execute();

        self::assertSame([], self::namedUnchangedIn($this->issue->posted()[1]));
    }

    public function testWithoutAFloorFileInTheChangeNoFileIsNamed(): void
    {
        $this->floors = [];
        $this->answeredHead('approve');
        $this->repository->commitFile('gates/rule', "two\n");

        $this->execute();

        self::assertSame([], self::namedUnchangedIn($this->issue->posted()[1]));
    }

    // Rewritten from main, because a commit the branch still holds cannot be lost while the branch can be read.
    public function testAnAnsweredCommitTheRepositoryLostNamesNoFile(): void
    {
        $answered = $this->answeredHead('approve');
        $this->rewriteWithTheSameFloors();
        $this->repository->removeObject($answered);

        $this->execute();

        self::assertCount(2, $this->issue->posted());
        self::assertSame([], self::namedUnchangedIn($this->issue->posted()[1]));
    }

    public function testLosingTheAnsweredCommitAfterPostingRequiresApprovalOfTheNewRequest(): void
    {
        $answered = $this->answeredHead('approve');
        $revised = $this->rewriteWithTheSameFloors();
        $this->execute();
        self::assertSame(['.github/workflows/deploy.yml', 'gates/rule'], self::namedUnchangedIn($this->issue->posted()[1]));
        $this->issue->byPerson('approve '.$revised);
        $this->repository->removeObject($answered);

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertCount(3, $this->issue->posted());
        self::assertSame([], self::namedUnchangedIn($this->issue->posted()[2]));
        self::assertSame(Command::FAILURE, $this->execute()->getStatusCode());
        self::assertCount(3, $this->issue->posted());

        $this->issue->byPerson('approve '.$revised);
        $approved = $this->execute();
        self::assertSame(Command::SUCCESS, $approved->getStatusCode());
        self::assertStringEndsWith(sprintf("push: approved by the owner for %s\n", $revised), $approved->getDisplay());
    }

    /**
     * @return iterable<string, array{Closure(ScriptedIssue, string): void}>
     */
    public static function wordsAfterTheRequest(): iterable
    {
        yield 'a send-back of the earlier commit' => [static fn (ScriptedIssue $issue, string $answered) => $issue->byPerson('changes '.$answered)];
        yield 'another approve of the earlier commit' => [static fn (ScriptedIssue $issue, string $answered) => $issue->byPerson('approve '.$answered)];
        yield 'the earlier answer deleted' => [static function (ScriptedIssue $issue, string $answered): void {
            $issue->comments = array_values(array_filter($issue->comments, static fn (array $comment): bool => 'approve '.$answered !== $comment['body']));
        }];
    }

    /**
     * @param Closure(ScriptedIssue, string): void $say
     */
    #[DataProvider('wordsAfterTheRequest')]
    public function testARequestKeepsItsTextSoItsOwnApprovalIsFound(Closure $say): void
    {
        $answered = $this->answeredHead('approve');
        $revised = $this->repository->commitFile('gates/rule', "two\n");
        $this->execute();
        $say($this->issue, $answered);
        $this->issue->byPerson('approve '.$revised);

        $tester = $this->execute();

        self::assertStringEndsWith(sprintf("push: approved by the owner for %s\n", $revised), $tester->getDisplay());
        self::assertCount(2, $this->issue->posted());
    }

    public function testARequestWithoutAListKeepsItsTextWhenTheEarlierCommitIsAnsweredAfterIt(): void
    {
        $earlier = $this->riskyHead();
        $this->execute();
        $revised = $this->repository->commitFile('notes.txt', "reworked\n");
        $this->execute();
        $this->issue->byPerson('approve '.$earlier);
        $this->issue->byPerson('approve '.$revised);

        $tester = $this->execute();

        self::assertStringEndsWith(sprintf("push: approved by the owner for %s\n", $revised), $tester->getDisplay());
        self::assertCount(2, $this->issue->posted());
    }

    public function testAnApproveOfARevisedCommitIsNeededThoughTheFloorFilesStayed(): void
    {
        $this->answeredHead('approve');
        $revised = $this->repository->commitFile('notes.txt', "reworked\n");
        $this->execute();

        $tester = $this->execute();

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertSame(['.github/workflows/deploy.yml', 'gates/rule'], self::namedUnchangedIn($this->issue->posted()[1]));
        self::assertStringEndsWith(sprintf("push: held, still waiting for the owner's approve %s on issue #7\n", $revised), $tester->getDisplay());
    }

    protected function setUp(): void
    {
        $this->floors = ['approval_system' => ['gates'], 'permissions' => ['.github']];
        $this->ledger = self::emptyLedger();
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('.github/workflows/checks.yml', $this->fixture('contained.yml'));
        $this->repository->commitFile('bin/check', "#!/bin/sh\n");
        $this->repository->checkoutNewBranch('head');
        $this->issue = new ScriptedIssue();
        $this->locks = new LockFactory(new InMemoryStore());
    }

    protected function tearDown(): void
    {
        $this->repository->remove();
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/workflows/'.$name);
    }

    private function rewriteWithTheSameFloors(): string
    {
        $this->repository->resetTo('main');
        // Another first commit, because the same commits made again within one second get the same names, and the answered one would still be needed.
        $this->repository->commitFile('notes.txt', "rewritten\n");
        $this->riskyHead();

        return $this->repository->commitFile('gates/rule', "one\n");
    }

    private function riskyHead(): string
    {
        return $this->repository->commitFile('.github/workflows/deploy.yml', $this->fixture('risky.yml'));
    }

    // A file on each floor, so a test sees that one can stay while the other changes.
    private function answeredHead(string $command): string
    {
        $this->riskyHead();
        $head = $this->repository->commitFile('gates/rule', "one\n");
        $this->execute();
        $this->issue->byPerson($command.' '.$head);
        $this->execute();

        return $head;
    }

    /**
     * @return list<string>
     */
    private static function namedUnchangedIn(string $request): array
    {
        return 1 === preg_match('/\nFloor files that are the same[^\n]*\n\n```text\n(.*?)\n```\n/s', $request, $list) ? explode("\n", $list[1]) : [];
    }

    private static function emptyLedger(): KindRefusingLedger
    {
        return new KindRefusingLedger(new ReadBackLedger(new InMemoryLedger()));
    }

    /**
     * @return list<string>
     */
    private function lines(): array
    {
        return array_map(static fn (RecordedEvent $line): string => $line->event->kind->value.' '.PayloadFields::of($line)->text('head'), iterator_to_array($this->ledger->readInOrder(), false));
    }

    private function held(string $commit): HeldPush
    {
        return new HeldPush(ScriptedIssue::PROJECT, ScriptedIssue::NUMBER, $commit);
    }

    private function waits(): HeldPushWaits
    {
        return new HeldPushWaits($this->ledger);
    }

    private function execute(string $head = 'head'): CommandTester
    {
        $reader = new WorkflowReader(new WorkflowInlineValue(), new WorkflowBlockValue());
        $scan = new CiScan(new WorkflowFileScan($reader, new TokenPermissions(), new SecretReferences()), new CiDefinition($reader));
        $answer = new OwnerPushAnswer(new PushApproval(), new OwnerSendBack(), $this->issue->edits(), 'owner');
        $unchanged = new UnchangedFloorPathsOfRepository(new ChangedPaths(new HardenedGit()), [ScriptedIssue::PROJECT => $this->floors]);
        $gate = new PushGate(
            new MirrorChange(new HardenedGit(), new BinaryFiles()),
            new MirrorWorkflows(new MirrorCommits(new HardenedGit())),
            $scan,
            $this->issue->comments(),
            $answer,
            new RequestOnIssue(new PushRequest(), $answer, $unchanged, new SecretScan(dirname(__DIR__, 3), 'gitleaks')),
            $this->waits(),
            $this->locks,
        );
        $application = new Application();
        $application->addCommand(new PushApprovalCommand($gate));
        $tester = new CommandTester($application->find('intakt:forge:push-approval'));
        $this->repository->checkout('main');
        $tester->execute(['repository' => $this->repository->path.'/.git', 'head' => $head, '--project' => ScriptedIssue::PROJECT, '--issue' => ScriptedIssue::NUMBER]);
        // Back on the head's branch, because the next commit of a test is a revision of the change and not of main.
        $this->repository->checkout('head');

        return $tester;
    }
}
