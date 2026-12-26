<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Outage\Contract\Reachability;
use Intakt\Core\Review\Contract\Reviewer;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Contract\VerdictStep;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\HeadClones;
use Intakt\Core\Review\Infrastructure\JobPrompt;
use Intakt\Core\Review\Infrastructure\ReviewerInJob;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\ReviewJobImages;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Core\Review\Infrastructure\UnreadableJobAnswer;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Core\Job\OutputFiles;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Core\Review\Infrastructure\ScriptedReviewRun;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Process\Process;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;
use Symfony\Component\Validator\Validation;

// Only the job runner is scripted, because the build sandbox has no container engine; the handler, the vendor, the clone of the head and the job around the runner are the real ones.
#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewJobFailure::class)]
#[UsesClass(ReviewerInJob::class)]
#[UsesClass(HeadClones::class)]
#[UsesClass(ReviewJob::class)]
#[UsesClass(UnreadableJobAnswer::class)]
#[UsesClass(SymfonyAiVendor::class)]
final class FailedReviewJobTest extends KernelTestCase
{
    // Because CI runs as a user without a git identity, and git refuses a commit without one.
    private const array IDENTITY = ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false'];

    private const string LOG_TEXT = 'LOG-TEXT-THAT-MUST-STAY-IN-THE-LOG';

    private string $folder = '';

    private string $head = '';

    /** @var list<array{head: string, hosts: list<string>}> */
    private array $jobs = [];

    public function testAReviewJobThatTimesOutRecordsItsReviewerAsFailedInFixedWords(): void
    {
        $reviewer = $this->reviewedIn($this->endingWith(JobCause::TimedOut, "claude_code started\n"));

        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame('the review job ran out of time', $reviewer->failure());
    }

    public function testAReviewJobThatTimesOutWhileOfflineIsStillAFailureAndNotAnInterruption(): void
    {
        $reviewer = $this->reviewedIn($this->endingWith(JobCause::TimedOut, "claude_code started\n"), Reachability::Offline);

        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame('the review job ran out of time', $reviewer->failure());
    }

    public function testATimedOutReviewJobRunsOnceAndIsNeverRetried(): void
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::once())->method('run')->willReturnCallback($this->recorded(new JobResult(new JobEnd(JobCause::TimedOut, 137), OutputFiles::of([ReviewJob::LOG => "claude_code started\n"]))));

        self::assertSame(ReviewerState::Failed, $this->reviewedIn($runner)->state());
    }

    public function testAReviewJobWhoseCliFailedRecordsItsReviewerAsFailedInFixedWords(): void
    {
        $reviewer = $this->reviewedIn($this->endingWith(JobCause::Exited, "claude_code started\n".self::LOG_TEXT."\nclaude_code exited with 1\n"));

        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame('the reviewer\'s CLI in the review job failed', $reviewer->failure());
    }

    public function testARefusedReviewJobRecordsNoneOfItsLogText(): void
    {
        $reviewer = $this->reviewedIn($this->endingWith(JobCause::Exited, 'refused: '.self::LOG_TEXT."\n", 1));

        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame('the review job refused to run the reviewer', $reviewer->failure());
    }

    public function testACliThatExitedCleanlyWithAnEmptyAnswerIsTriedAgainInANewJob(): void
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects(self::exactly(2))->method('run')->willReturnCallback($this->recorded(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::LOG => "claude_code started\nclaude_code exited with 0\n"]))));

        $reviewer = $this->reviewedIn($runner);

        self::assertSame(ReviewerState::Failed, $reviewer->state());
        self::assertSame(VerdictUnreadable::IN_WORDS.': the CLI claude_code in the review job exited without an answer it could read.', $reviewer->failure());
    }

    // Not asked of the network, because the CLI ended on its own and Intakt read what it left, so an empty answer is no outage.
    public function testACliThatExitedCleanlyWithAnEmptyAnswerWhileOfflineFailsAsUnreadable(): void
    {
        $reviewer = $this->reviewedIn($this->endingWith(JobCause::Exited, "claude_code started\nclaude_code exited with 0\n"), Reachability::Offline);

        self::assertSame(ReviewerState::Failed, $reviewer->state());
    }

    public function testASecondJobThatAnswersAfterAnEmptyFirstAnswerGivesTheVerdict(): void
    {
        // Shaped as Claude Code's stream-json events, because the approval counts only when the CLI's own events show a read of the checkout.
        $events = [
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Read', 'input' => ['file_path' => ReviewJob::CHECKOUT.'/src/Thing.php']]]]],
            ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => "1\t<?php\n"]]]],
            ['type' => 'result', 'is_error' => false, 'result' => "```json\n".ScriptedReviewRun::APPROVE."\n```", 'usage' => ['input_tokens' => 10, 'output_tokens' => 2]],
        ];
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnOnConsecutiveCalls(
            new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::LOG => "claude_code started\nclaude_code exited with 0\n"])),
            new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([
                ReviewJob::ANSWER => implode("\n", array_map(static fn (array $event): string => json_encode($event, JSON_THROW_ON_ERROR), $events))."\n",
                ReviewJob::LOG => "claude_code started\nclaude_code exited with 0\n",
            ])),
        );

        $reviewer = $this->reviewedIn($runner);

        self::assertSame(ReviewerState::Verdict, $reviewer->state());
        self::assertStringContainsString('"verdict":"approve"', (string) $reviewer->verdictJson());
    }

    public function testAFailingReviewJobIsGivenACheckoutOfTheExactHeadAndEgressToItsVendorOnly(): void
    {
        $this->reviewedIn($this->endingWith(JobCause::TimedOut, "claude_code started\n"));

        self::assertSame([['head' => $this->head, 'hosts' => ['api.anthropic.com']]], $this->jobs);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/intakt-failed-review-job-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir([$this->folder.'/checkout', $this->folder.'/prompts']);
        $this->git('init', '--quiet', '--initial-branch=main');
        $this->commit("<?php\n");
        $this->head = $this->commit("<?php\n// changed\n");
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        parent::tearDown();
    }

    private function git(string ...$arguments): string
    {
        return new Process(['git', ...$arguments], $this->folder.'/checkout')->mustRun()->getOutput();
    }

    private function commit(string $content): string
    {
        new Filesystem()->dumpFile($this->folder.'/checkout/src/Thing.php', $content);
        $this->git('add', '--all');
        $this->git(...self::IDENTITY, ...['commit', '--quiet', '-m', 'Change the thing']);

        return trim($this->git('rev-parse', 'HEAD'));
    }

    private function endingWith(JobCause $cause, string $log, int $exitCode = 0): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback($this->recorded(new JobResult(new JobEnd($cause, $exitCode), OutputFiles::of([ReviewJob::LOG => $log]))));

        return $runner;
    }

    // Read while the job runs, because the clone is removed once it ends.
    private function recorded(JobResult $result): callable
    {
        return function (JobSpec $spec) use ($result): JobResult {
            $clone = $spec->inputs[0]->hostPath;
            $this->jobs[] = ['head' => trim(new Process(['git', 'rev-parse', 'HEAD'], $clone)->mustRun()->getOutput()), 'hosts' => [...$spec->egress->hosts]];

            return $result;
        };
    }

    private function reviewedIn(JobRunner $runner, Reachability $network = Reachability::Online): RoundReviewer
    {
        $fixture = new RoundFixture(
            self::getContainer(),
            checkoutRoot: $this->folder.'/checkout',
            engine: new ContainerEngine('docker'),
            jobReviewer: $this->reviewerInJob($runner),
        );
        $fixture->connectivity->answer = $network;
        $fixture->startAtHead(RoundFixture::CHANGE, $this->head);
        $message = $fixture->bus->messages[0];

        $fixture->deliver($message, $this->claudeCodeVendor());

        return $fixture->reviewer($message->reviewerId);
    }

    private function reviewerInJob(JobRunner $runner): ReviewerInJob
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('claudeCode')->willReturn(new AccountLogin(new Account(Provider::ClaudeCode, 'team'), 'job-login'));

        return new ReviewerInJob(
            RemembersNothing::prompt(),
            new JobPrompt(new ResponseFormatFactory()),
            new HeadClones(new Filesystem(), $this->folder.'/clones'),
            new ReviewJob(new ReviewJobImages(['alpha' => 'intakt-job/alpha:review']), $runner, new Filesystem(), new MockClock('2026-12-06 10:00:00'), self::createStub(CodexAccountErrors::class), self::createStub(AccountCooldowns::class), __DIR__.'/../../../../../docker/job/review.sh', $this->folder.'/prompts', new ReviewProbes(new MessageBus())),
            $logins,
            new VerdictParser(),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            StoredSerializerFactory::create(),
        );
    }

    private function claudeCodeVendor(): SymfonyAiVendor
    {
        $clock = new MockClock('2026-12-06 10:00:00');
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('answering')->willReturn(new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'));
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => Provider::ClaudeCode->value, 'model' => 'claude-sonnet-5-5']]]], []);
        $usage = new UsageLedger(new InMemoryLedger(), $clock, new NullLogger(), StoredSerializerFactory::create());
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

        return new SymfonyAiVendor($tiers, $resolver, self::createStub(Reviewer::class), self::createStub(VerdictStep::class), $usage, $limit, $clock, self::createStub(ReviewServerAccesses::class));
    }
}
