<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\ClaudeCodeErrorReason;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\EgressRefusal;
use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Intakt\Core\Review\Infrastructure\ClaudeCodeJobEvents;
use Intakt\Core\Review\Infrastructure\CodexTokenExpired;
use Intakt\Core\Review\Infrastructure\JobAccountErrors;
use Intakt\Core\Review\Infrastructure\ReportedUsage;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobAnswer;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\ReviewJobImages;
use Intakt\Core\Review\Infrastructure\ReviewJobStage;
use Intakt\Core\Review\Infrastructure\ReviewJobWarnings;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Core\Review\Infrastructure\UnreadableJobAnswer;
use Intakt\Tests\Core\Job\EngineFailureInCleanup;
use Intakt\Tests\Core\Job\OutputFiles;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use SensitiveParameter;
use SplFileObject;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBus;
use Throwable;

#[CoversClass(ReviewJob::class)]
#[CoversClass(ReviewJobFailure::class)]
#[CoversClass(ReviewJobWarnings::class)]
#[CoversClass(JobAccountErrors::class)]
#[CoversClass(CodexTokenExpired::class)]
#[UsesClass(ReviewJobRequest::class)]
#[UsesClass(ReviewJobAnswer::class)]
#[UsesClass(ClaudeCodeErrorReason::class)]
#[UsesClass(ClaudeCodeJobEvents::class)]
#[UsesClass(ReportedUsage::class)]
#[UsesClass(ReviewJobImages::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(JobSpec::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobResult::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(JobOutputFile::class)]
#[CoversClass(DockerEngineFailed::class)]
#[UsesClass(JobEventNotRecorded::class)]
#[UsesClass(JobRefused::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(EgressRefusal::class)]
#[UsesClass(EgressLogin::class)]
#[UsesClass(HeldLogin::class)]
final class ReviewJobTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../../../docker/job/review.sh';

    private const string NOW = '2026-11-25 10:00:00';

    private const string HEAD = '0123456789abcdef0123456789abcdef01234567';

    private const string CLAUDE_ANSWER = '{"type":"result","subtype":"success","is_error":false,"result":"{\"verdict\":\"approve\"}"}';

    private const string CLAUDE_ERROR = '{"type":"result","subtype":"success","is_error":true,"result":"Not logged in · Please run /login"}';

    private const string CODEX_ANSWER = "{\"type\":\"item.completed\",\"item\":{\"type\":\"agent_message\",\"text\":\"done\"}}\n{\"type\":\"turn.completed\",\"usage\":{}}\n";

    private const string CODEX_LOGIN = '{"OPENAI_API_KEY":null,"tokens":{"id_token":"PLANT-codex-id","access_token":"PLANT-codex-access","refresh_token":"PLANT-codex-refresh","account_id":"acc-1"},"last_refresh":"2026-12-01T00:00:00Z"}';

    private const string REFRESH_TARGET = 'auth.example:443';

    // Worded as a lost login on purpose, because only the refusal may keep such a message from taking the account out.
    private const string REFRESH_NOT_REACHED = 'Your access token could not be refreshed because the token endpoint could not be reached.';

    private string $folder = '';

    private ?JobSpec $ran = null;

    private string $promptSeen = '';

    private ?CodexAccountErrors $accountErrors = null;

    private ?AccountCooldowns $cooldowns = null;

    private ?LoggerInterface $logger = null;

    public function testAJobThatExitedWithTheCliAnswerGivesTheAnswersText(): void
    {
        $answer = $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($this->request());

        self::assertSame('{"verdict":"approve"}', $answer->text);
    }

    public function testACodexJobWhoseCliReportedAnAccountErrorCoolsTheAccountOfItsLoginDown(): void
    {
        $limit = 'You\'ve hit your usage limit. Try again later.';
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->expects(self::once())->method('coolDownAfter')->with(new Account(Provider::Codex, Account::DEFAULT), $limit)->willReturn(new RateLimitExceededException());
        $events = ['{"type":"turn.started"}', json_encode(['type' => 'error', 'message' => $limit], JSON_THROW_ON_ERROR), json_encode(['type' => 'turn.failed', 'error' => ['message' => $limit]], JSON_THROW_ON_ERROR)];

        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The reviewer\'s CLI codex exited with 1.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => implode("\n", $events)."\n", ReviewJob::LOG => "codex started\ncodex exited with 1\n"])))->run($this->requestWithCodexLogin());
    }

    // No cooldown here, because CompletedCodexTurn asks only of a turn that never completed in the app's own process.
    public function testACodexJobWhoseTurnCompletedAfterAnErrorCoolsNothingDown(): void
    {
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->expects(self::never())->method('coolDownAfter');
        $events = "{\"type\":\"error\",\"message\":\"You've hit your usage limit. Try again later.\"}\n{\"type\":\"turn.completed\",\"usage\":{\"input_tokens\":8,\"output_tokens\":2}}\n";

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $events, ReviewJob::LOG => "codex started\ncodex exited with 1\n"])))->run($this->requestWithCodexLogin());
    }

    public function testAMessageTheCliWroteTwiceIsHandedOverOnceThoughItsCooldownWasNotStored(): void
    {
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->expects(self::once())->method('coolDownAfter')->willReturn(null);
        $events = [['type' => 'error', 'message' => 'You\'ve hit your usage limit.'], ['type' => 'turn.failed', 'error' => ['message' => 'You\'ve hit your usage limit.']]];
        $answer = implode("\n", array_map(static fn (array $event): string => json_encode($event, JSON_THROW_ON_ERROR), $events))."\n";

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $answer, ReviewJob::LOG => "codex started\ncodex exited with 1\n"])))->run($this->requestWithCodexLogin());
    }

    public function testARefusedRefreshWhoseRejectionCannotBeReadGivesTheJobsOwnFailure(): void
    {
        $this->accountErrors = self::createStub(CodexAccountErrors::class);
        $this->accountErrors->method('rejectionOfTakenOut')->willThrowException(new RuntimeException('The cooldown store is unavailable.'));
        $failure = ReviewJobFailure::cliFailed(Provider::Codex, 1, []);
        $expired = new CodexTokenExpired($failure, new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), self::CODEX_LOGIN), [], new MockClock(self::NOW)->now());

        self::assertSame($failure, $this->reviews($this->expiredCodexJob())->failureAfterARefusedRefresh($expired));
    }

    public function testACodexJobsFailureSurvivesACooldownThatCannotBeWritten(): void
    {
        $this->accountErrors = self::createStub(CodexAccountErrors::class);
        $this->accountErrors->method('coolDownAfter')->willThrowException(new RuntimeException('The cooldown store is unavailable.'));
        $events = "{\"type\":\"error\",\"message\":\"You've hit your usage limit.\"}\n";

        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The reviewer\'s CLI codex exited with 1.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $events, ReviewJob::LOG => "codex started\ncodex exited with 1\n"])))->run($this->requestWithCodexLogin());
    }

    public function testACooldownThatCannotBeWrittenIsLoggedAsAWarning(): void
    {
        $this->accountErrors = self::createStub(CodexAccountErrors::class);
        $this->accountErrors->method('coolDownAfter')->willThrowException(new RuntimeException('The cooldown store is unavailable.'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('warning')->with(self::stringContains('was not written'), self::callback(static fn (array $context): bool => 'codex.default' === $context['account'] && $context['exception'] instanceof RuntimeException));

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => "{\"type\":\"error\",\"message\":\"You've hit your usage limit.\"}\n", ReviewJob::LOG => "codex started\ncodex exited with 1\n"])))->run($this->requestWithCodexLogin());
    }

    public function testACodexJobsFailureKeepsItsUsageAndStageWhenTheCooldownAndItsWarningBothFail(): void
    {
        $this->accountErrors = self::createStub(CodexAccountErrors::class);
        $this->accountErrors->method('coolDownAfter')->willThrowException(new RuntimeException('The cooldown store is unavailable.'));
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('warning')->willThrowException(new RuntimeException('The log storage is full.'));
        $events = "{\"type\":\"error\",\"message\":\"You've hit your usage limit.\"}\n";

        try {
            (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $events, ReviewJob::LOG => "codex started\ncodex exited with 1\n"])))->run($this->requestWithCodexLogin());
            self::fail('A failed codex job was taken as an answer.');
        } catch (ReviewJobFailure $failure) {
            // Without the limit, because a reviewer that starts again would meet the same account at once.
            self::assertSame([[], ReviewJobStage::AfterTheCli, null], [$failure->usage, $failure->stage, $failure->accountError()]);
        }
    }

    // The app's own process skips a line that is no event, so a diagnostic among the events hides no account error.
    public function testACodexJobsAccountErrorCoolsTheAccountDownThoughALineIsNoEvent(): void
    {
        $limit = 'You\'ve hit your usage limit.';
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->expects(self::once())->method('coolDownAfter')->with(new Account(Provider::Codex, Account::DEFAULT), $limit)->willReturn(new RateLimitExceededException());
        $events = json_encode(['type' => 'error', 'message' => $limit], JSON_THROW_ON_ERROR)."\nnot an event\n";

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $events, ReviewJob::LOG => "codex started\ncodex exited with 1\n"])))->run($this->requestWithCodexLogin());
    }

    public function testACodexJobWhoseAccessTokenExpiredAsksForARefreshAndCoolsNothingDown(): void
    {
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->expects(self::never())->method('coolDownAfter');
        $request = $this->requestWithCodexLogin();

        try {
            (void) $this->reviews($this->expiredCodexJob())->run($request);
            self::fail('A job whose access token expired was taken as an answer.');
        } catch (CodexTokenExpired $expired) {
            self::assertSame($request->login, $expired->login);
            self::assertInstanceOf(ReviewJobFailure::class, $expired->failure);
            self::assertSame('The reviewer\'s CLI codex exited with 1.', $expired->failure->getMessage());
        }
    }

    public function testACodexJobWhoseLoginWasRefusedWithAnother401CoolsTheAccountDownAsBefore(): void
    {
        $refused = 'unexpected status 401 Unauthorized: {"error":{"message":"Missing bearer authentication.","code":"invalid_api_key"}}';
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->expects(self::once())->method('coolDownAfter')->with(new Account(Provider::Codex, Account::DEFAULT), $refused)->willReturn(new RateLimitExceededException());

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => json_encode(['type' => 'error', 'message' => $refused], JSON_THROW_ON_ERROR)."\n", ReviewJob::LOG => "codex started\ncodex exited with 1\n"])))->run($this->requestWithCodexLogin());
    }

    // Only the CLI's own events count, so a reviewer that writes the expiry asks for no refresh.
    public function testACodexAnswerQuotingAnExpiredTokenAsksForNoRefresh(): void
    {
        $quoted = json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => ReviewJobAnswerTest::EXPIRED]], JSON_THROW_ON_ERROR);

        $this->expectException(UnreadableJobAnswer::class);

        (void) $this->reviews($this->answered($quoted."\n", 'codex'))->run($this->requestWithCodexLogin());
    }

    public function testAnExpiryAfterTheRefreshCoolsTheAccountDownAndGivesTheJobsOwnFailure(): void
    {
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->expects(self::once())->method('coolDownAfter')->with(new Account(Provider::Codex, Account::DEFAULT), ReviewJobAnswerTest::EXPIRED)->willReturn($rejected = new AuthenticationException('rejected'));
        $failure = ReviewJobFailure::cliFailed(Provider::Codex, 1, []);

        $expired = new CodexTokenExpired($failure, new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), self::CODEX_LOGIN), [ReviewJobAnswerTest::EXPIRED], new MockClock(self::NOW)->now());

        $given = $this->reviews($this->expiredCodexJob())->failureAfterARepeatedExpiry($expired);

        self::assertSame([$failure->getMessage(), $rejected], [$given->getMessage(), $given->accountError()]);
    }

    public function testACodexJobThatEndedOnAUsageLimitKeepsItsWordsItsUsageAndItsStageBesideTheLimit(): void
    {
        $limit = new RateLimitExceededException();
        $failure = $this->failureOfACodexJobOnALimit($limit, JobCause::TimedOut, '');

        self::assertSame(['the review job ran out of time', ReviewJobStage::AfterTheCli, $limit], [$failure->keySafeInWords(), $failure->stage, $failure->accountError()]);
    }

    // A failure, because the vendor tries an unreadable answer again in a new job, which would meet the same spent plan.
    public function testACodexJobThatExitedCleanlyOnAUsageLimitIsAFailureAndNoUnreadableAnswer(): void
    {
        $limit = new RateLimitExceededException();
        $failure = $this->failureOfACodexJobOnALimit($limit, JobCause::Exited, "codex exited with 0\n");

        self::assertSame(['the reviewer\'s CLI in the review job ended on an account error', ReviewJobStage::AfterTheCli, $limit], [$failure->keySafeInWords(), $failure->stage, $failure->accountError()]);
    }

    public function testACodexJobWhoseErrorIsNoAccountErrorCarriesNone(): void
    {
        $failure = $this->failureOfACodexJobOnALimit(null, JobCause::Exited, "codex exited with 1\n");

        self::assertSame(['the reviewer\'s CLI in the review job failed', null], [$failure->keySafeInWords(), $failure->accountError()]);
    }

    // The CLI's message after its refused refresh reads as a lost login, which would take the account out, so the refusal decides first (#5272).
    public function testACodexJobWhoseRefreshTheEgressRefusedAsksForARefreshAndCoolsNothingDown(): void
    {
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->method('refreshTarget')->willReturn(self::REFRESH_TARGET);
        $this->accountErrors->expects(self::never())->method('coolDownAfter');
        $request = $this->requestWithCodexLogin();

        try {
            (void) $this->reviews($this->codexJobRefusedOn(new EgressRefusal('CONNECT', self::REFRESH_TARGET)))->run($request);
            self::fail('A job whose refresh the egress refused was taken as an answer.');
        } catch (CodexTokenExpired $expired) {
            self::assertSame([$request->login, [self::REFRESH_NOT_REACHED]], [$expired->login, $expired->errors]);
            self::assertSame('The reviewer\'s CLI codex exited with 1.', $expired->failure->getMessage());
        }
    }

    public function testARefusedRefreshIsRecognizedWhateverTheCaseOfItsHost(): void
    {
        $this->accountErrors = self::createStub(CodexAccountErrors::class);
        $this->accountErrors->method('refreshTarget')->willReturn(self::REFRESH_TARGET);

        $this->expectException(CodexTokenExpired::class);

        (void) $this->reviews($this->codexJobRefusedOn(new EgressRefusal('CONNECT', strtoupper(self::REFRESH_TARGET))))->run($this->requestWithCodexLogin());
    }

    /**
     * @return iterable<string, array{EgressRefusal}>
     */
    public static function refusalsOfNoRefresh(): iterable
    {
        yield 'another host' => [new EgressRefusal('CONNECT', 'outside.example:443')];
        yield 'another port' => [new EgressRefusal('CONNECT', 'auth.example:80')];
        yield 'a plain request' => [new EgressRefusal('GET', 'auth.example:443')];
    }

    #[DataProvider('refusalsOfNoRefresh')]
    public function testACodexJobWhoseEgressRefusedAnythingElseCoolsTheAccountDownAsBefore(EgressRefusal $refusal): void
    {
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->method('refreshTarget')->willReturn(self::REFRESH_TARGET);
        $this->accountErrors->expects(self::once())->method('coolDownAfter')->with(new Account(Provider::Codex, Account::DEFAULT), self::REFRESH_NOT_REACHED)->willReturn(new RateLimitExceededException());

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews($this->codexJobRefusedOn($refusal))->run($this->requestWithCodexLogin());
    }

    public function testACodexJobWithoutALoginWhoseEgressRefusedTheRefreshFailsAsBefore(): void
    {
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->method('refreshTarget')->willReturn(self::REFRESH_TARGET);
        $this->accountErrors->expects(self::never())->method('coolDownAfter');

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews($this->codexJobRefusedOn(new EgressRefusal('CONNECT', self::REFRESH_TARGET)))->run($this->request(new ResolvedModel(Provider::Codex, 'gpt-5.5')));
    }

    public function testAClaudeCodeJobWhoseEgressRefusedTheCodexRefreshFailsAsBefore(): void
    {
        $this->accountErrors = self::createStub(CodexAccountErrors::class);
        $this->accountErrors->method('refreshTarget')->willReturn(self::REFRESH_TARGET);

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::LOG => "claude_code started\nclaude_code exited with 1\n"]), [], [new EgressRefusal('CONNECT', self::REFRESH_TARGET)]))->run($this->requestWithLogin());
    }

    // Only the CLI's own error events count, so a reviewer that writes an account error's text takes no account out.
    public function testACodexAnswerQuotingAnAccountErrorCoolsNothingDown(): void
    {
        $this->accountErrors = $this->createMock(CodexAccountErrors::class);
        $this->accountErrors->expects(self::never())->method('coolDownAfter');
        $quoted = json_encode(['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => 'You\'ve hit your usage limit.']], JSON_THROW_ON_ERROR);

        $this->expectException(UnreadableJobAnswer::class);

        (void) $this->reviews($this->answered($quoted."\n", 'codex'))->run($this->requestWithCodexLogin());
    }

    public function testTheCheckoutAndThePromptAreTheJobsOnlyInputs(): void
    {
        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($this->request());

        self::assertNotNull($this->ran);
        self::assertSame([$this->folder.'/checkout', ReviewJob::CHECKOUT], [$this->ran->inputs[0]->hostPath, $this->ran->inputs[0]->containerPath]);
        self::assertSame(ReviewJob::PROMPT, $this->ran->inputs[1]->containerPath);
        self::assertCount(2, $this->ran->inputs);
    }

    public function testTheHeadTheProviderAndTheModelReachTheReviewScript(): void
    {
        // With the tier's output limit, because no subscription CLI takes one (Provider::limitsOutput()), in a job or in the app's own process.
        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($this->request(new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5', 8000)));

        self::assertNotNull($this->ran);
        self::assertSame(
            ['/bin/sh', '-c', (string) file_get_contents(self::SCRIPT), 'intakt-review', ReviewJob::CHECKOUT, self::HEAD, ReviewJob::PROMPT, 'claude_code', 'claude-sonnet-5-5'],
            [...$this->ran->command],
        );
    }

    public function testAClaudeCodeReviewsDiffFileNameKeepsItsSlotInFrontOfTheLoginGateway(): void
    {
        $request = new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'PLANT-prompt', new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'PLANT-login-token'), 900, 'intakt-diff-0.diff');

        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($request);

        self::assertNotNull($this->ran);
        self::assertSame([ReviewJob::PROMPT, 'claude_code', 'claude-sonnet-5-5', '', 'intakt-diff-0.diff', '', '', EgressLogin::GATEWAY, $this->ran->egress->login?->pass], array_slice([...$this->ran->command], 6));
    }

    public function testADiffFileNameWithoutALoginKeepsAnEmptyLoginSlotOnTheCommand(): void
    {
        $request = new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'PLANT-prompt', null, 900, 'intakt-diff-0.diff');

        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($request);

        self::assertNotNull($this->ran);
        self::assertSame([ReviewJob::PROMPT, 'claude_code', 'claude-sonnet-5-5', '', 'intakt-diff-0.diff'], array_slice([...$this->ran->command], 6));
        self::assertCount(2, $this->ran->inputs);
    }

    public function testACodexDiffFileNameIsFollowedByTheDiffReaderOnTheCommand(): void
    {
        (void) $this->reviews($this->answered(self::CODEX_ANSWER, 'codex'))->run($this->codexRequestWithTheDiffFile());

        self::assertNotNull($this->ran);
        self::assertSame([ReviewJob::PROMPT, 'codex', 'gpt-5.5', ReviewJob::LOGIN, 'intakt-diff-0.diff', ReviewJob::DIFF_READER], array_slice([...$this->ran->command], 6));
    }

    public function testACodexDiffFileMountsACopyOfTheDiffReaderReadOnlyWhileTheJobRunsAndRemovesItAfterwards(): void
    {
        $mounted = null;
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use (&$mounted): JobResult {
            $mounted = array_last($spec->inputs) ?? throw new RuntimeException('The job has no input.');
            self::assertSame(new Filesystem()->readFile(dirname(self::SCRIPT).'/read-review-diff.mjs'), new Filesystem()->readFile($mounted->hostPath));

            return $this->answered(self::CODEX_ANSWER, 'codex');
        });

        (void) $this->useCase($runner)->run($this->codexRequestWithTheDiffFile());

        self::assertInstanceOf(JobInput::class, $mounted);
        self::assertSame(ReviewJob::DIFF_READER, $mounted->containerPath);
        self::assertStringStartsWith($this->folder.'/prompts/reader-', $mounted->hostPath);
        self::assertFileDoesNotExist($mounted->hostPath);
    }

    public function testACodexRequestWithoutADiffFileMountsNoDiffReader(): void
    {
        (void) $this->reviews($this->answered(self::CODEX_ANSWER, 'codex'))->run($this->requestWithCodexLogin());

        self::assertNotNull($this->ran);
        self::assertSame([ReviewJob::CHECKOUT, ReviewJob::PROMPT, ReviewJob::LOGIN], array_map(static fn (JobInput $input): string => $input->containerPath, $this->ran->inputs));
        self::assertSame(ReviewJob::LOGIN, array_last([...$this->ran->command]));
    }

    public function testAClaudeCodeDiffFileMountsNoDiffReader(): void
    {
        $request = new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'PLANT-prompt', new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'PLANT-login-token'), 900, 'intakt-diff-0.diff');

        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($request);

        self::assertNotNull($this->ran);
        self::assertSame([ReviewJob::CHECKOUT, ReviewJob::PROMPT], array_map(static fn (JobInput $input): string => $input->containerPath, $this->ran->inputs));
    }

    public function testTheJobRunsWithTheTimeLimitOfItsRequest(): void
    {
        $request = new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'PLANT-prompt', null, 900);

        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($request);

        self::assertNotNull($this->ran);
        self::assertSame(900, $this->ran->limits->seconds);
    }

    public function testTheJobRunsInTheProjectsReviewImage(): void
    {
        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($this->request());

        self::assertNotNull($this->ran);
        self::assertSame('intakt-job/demo:review', $this->ran->image);
    }

    public function testThePromptFileHoldsThePromptWhileTheJobRunsAndIsRemovedAfterwards(): void
    {
        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($this->request());

        self::assertNotNull($this->ran);
        self::assertSame('PLANT-prompt', $this->promptSeen);
        self::assertFileDoesNotExist($this->ran->inputs[1]->hostPath);
    }

    public function testTheInputFilesAreReadableByTheirOwnerOnlyUnderAnOpenUmask(): void
    {
        $request = $this->requestWithCodexLogin();
        $runner = self::createStub(JobRunner::class);
        $modes = [];
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use (&$modes): JobResult {
            $modes = array_map(static fn (string $path): int => fileperms($path) & 0o777, [$spec->inputs[1]->hostPath, $spec->inputs[2]->hostPath, $this->folder.'/prompts']);

            return $this->answered(self::CODEX_ANSWER, 'codex');
        });

        $umask = umask(0o022);
        try {
            (void) $this->useCase($runner)->run($request);
        } finally {
            umask($umask);
        }

        self::assertSame([0o600, 0o600, 0o700], $modes);
    }

    public function testThePromptFileIsRemovedWhenTheJobFails(): void
    {
        $runner = self::createStub(JobRunner::class);
        $prompt = null;
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use (&$prompt): never {
            $prompt = $spec->inputs[1]->hostPath;

            throw new RuntimeException('engine gone');
        });

        try {
            (void) $this->useCase($runner)->run($this->request());
        } catch (RuntimeException) {
        }

        self::assertIsString($prompt);
        self::assertFileDoesNotExist($prompt);
    }

    public function testAClaudeCodeReviewerMayReachAnthropicsApiOnly(): void
    {
        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($this->request());

        self::assertNotNull($this->ran);
        self::assertSame(['api.anthropic.com'], [...$this->ran->egress->hosts]);
    }

    public function testACodexReviewerMayReachTheChatGptBackendOnly(): void
    {
        $answer = "{\"type\":\"item.completed\",\"item\":{\"type\":\"agent_message\",\"text\":\"done\"}}\n{\"type\":\"turn.completed\",\"usage\":{}}\n";

        (void) $this->reviews($this->answered($answer, 'codex'))->run($this->request(new ResolvedModel(Provider::Codex, 'gpt-5.3-codex')));

        self::assertNotNull($this->ran);
        self::assertSame(['chatgpt.com'], [...$this->ran->egress->hosts]);
    }

    public function testAReviewerOnAnApiProviderIsRefusedBeforeAnyJobStarts(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(new RuntimeException('no job may start'));

        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('No review job runs a reviewer on the provider anthropic');

        (void) $this->useCase($runner)->run($this->request(new ResolvedModel(Provider::Anthropic, 'claude-sonnet-5-5')));
    }

    public function testAProjectWithoutAReviewImageIsRefusedAndLeavesNoPromptFile(): void
    {
        try {
            (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($this->request(project: 'other'));
            self::fail('A project without a review image ran a job.');
        } catch (ReviewJobFailure $failure) {
            self::assertStringContainsString('The project "other" has no review job image', $failure->getMessage());
        }

        self::assertNull($this->ran);
        self::assertSame([], glob($this->folder.'/prompts/*'));
    }

    public function testACheckoutThatIsNoFolderIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $request = new ReviewJobRequest('demo', $this->folder.'/missing', self::HEAD, 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'PLANT-prompt');

        (void) $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($request);
    }

    public function testTheJobIdNamesTheProjectTheHeadAndTheReviewerSoASecondJobOfThemIsRefusedWhileOneRuns(): void
    {
        $ids = [];
        foreach ([$this->request(), $this->request(), $this->request(reviewer: 'security'), $this->request(project: 'demo2')] as $request) {
            (void) $this->reviews($this->answered(self::CLAUDE_ANSWER), ['demo' => 'image', 'demo2' => 'image'])->run($request);
            self::assertNotNull($this->ran);
            $ids[] = $this->ran->id->value;
        }

        self::assertSame($ids[0], $ids[1]);
        self::assertCount(3, array_unique($ids));
        self::assertMatchesRegularExpression('/^review-[0-9a-f]{40}$/', $ids[0]);
    }

    public function testTheJobIdKeepsTheBoundaryBetweenProjectAndReviewer(): void
    {
        $ids = [];
        foreach ([['ab', 'c'], ['a', 'bc']] as [$project, $reviewer]) {
            (void) $this->reviews($this->answered(self::CLAUDE_ANSWER), [$project => 'image'])->run($this->request(
                project: $project,
                reviewer: $reviewer,
            ));
            self::assertNotNull($this->ran);
            $ids[] = $this->ran->id->value;
        }

        self::assertNotSame($ids[0], $ids[1]);
    }

    public function testARefusedCheckoutFailsWithTheScriptsReason(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "fatal: some git error\nrefused: the checkout is writable\n"]);

        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The review job refused to run the reviewer: the checkout is writable.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 1), $output))->run($this->request());
    }

    public function testAJobThatFailedWithoutAReasonNamesItsExitCode(): void
    {
        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The review job refused to run the reviewer: it exited with 2.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 2), OutputFiles::of([])))->run($this->request());
    }

    public function testARefusedJobFailsWhateverItsAnswerSays(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "refused: the checkout differs from the head\n", ReviewJob::ANSWER => self::CLAUDE_ANSWER]);

        $this->expectException(ReviewJobFailure::class);

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 1), $output))->run($this->request());
    }

    public function testAJobTheEngineStoppedForMemoryFailsWhateverItsAnswerSays(): void
    {
        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The review job ran out of memory.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::MemoryKilled, 137), $this->answered(self::CLAUDE_ANSWER)->output))->run($this->request());
    }

    public function testAJobTheEngineStoppedForTimeFailsWhateverItsAnswerSays(): void
    {
        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The review job ran out of time.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::TimedOut, 137), $this->answered(self::CLAUDE_ANSWER)->output))->run($this->request());
    }

    /**
     * @return iterable<string, array{JobEnd}>
     */
    public static function endsWithoutAnExitLine(): iterable
    {
        yield 'timed out' => [new JobEnd(JobCause::TimedOut, 137)];
        yield 'out of memory' => [new JobEnd(JobCause::MemoryKilled, 137)];
        yield 'exited without an exit line' => [new JobEnd(JobCause::Exited, 0)];
    }

    #[DataProvider('endsWithoutAnExitLine')]
    public function testAJobCutOffAfterItsCliRanKeepsTheUsageItReported(JobEnd $end): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code started\n", ReviewJob::ANSWER => '{"type":"result","is_error":false,"result":"ok","usage":{"input_tokens":100,"output_tokens":20}}']);

        try {
            (void) $this->reviews(new JobResult($end, $output))->run($this->request());
            self::fail('A job that was cut off was taken as an answer.');
        } catch (ReviewJobFailure|UnreadableJobAnswer $failure) {
            self::assertSame(ReviewJobStage::AfterTheCli, $failure->stage);
            self::assertSame([100, 20], [$failure->usage[0]->getPromptTokens(), $failure->usage[0]->getCompletionTokens()]);
        }
    }

    // Because an exception from the removal of the inputs would replace the failure, and the usage it carries would never be settled.
    public function testAnInputThatCannotBeRemovedKeepsTheFailureAndTheUsageOfACutOffJob(): void
    {
        $filesystem = new class extends Filesystem {
            /**
             * @param string|iterable<mixed> $files
             */
            #[Override]
            public function remove(string|iterable $files): void
            {
                if ([] !== (is_string($files) ? [$files] : [...$files])) {
                    throw new IOException('The prompt folder is read-only.');
                }
            }
        };
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code started\n", ReviewJob::ANSWER => '{"type":"result","is_error":false,"result":"ok","usage":{"input_tokens":100,"output_tokens":20}}']);
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturn(new JobResult(new JobEnd(JobCause::TimedOut, 137), $output));

        try {
            (void) $this->useCase($runner, filesystem: $filesystem)->run($this->request());
            self::fail('A job that timed out was taken as an answer.');
        } catch (ReviewJobFailure $failure) {
            self::assertSame(ReviewJobStage::AfterTheCli, $failure->stage);
            self::assertSame([100, 20], [$failure->usage[0]->getPromptTokens(), $failure->usage[0]->getCompletionTokens()]);
        }
    }

    public function testAnInputThatCannotBeRemovedKeepsTheAnswer(): void
    {
        $filesystem = new class extends Filesystem {
            /**
             * @param string|iterable<mixed> $files
             */
            #[Override]
            public function remove(string|iterable $files): void
            {
                throw new IOException('The prompt folder is read-only.');
            }
        };
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturn(new JobResult(new JobEnd(JobCause::Exited, 0), new JobOutput(new JobOutputFile(ReviewJob::ANSWER, '{"type":"result","is_error":false,"result":"fine"}'), new JobOutputFile(ReviewJob::LOG, "claude_code exited with 0\n"))));

        self::assertSame('fine', $this->useCase($runner, filesystem: $filesystem)->run($this->request())->text);
    }

    // A timeout or out-of-memory kill must still settle what the job used: a killed CLI writes no result event, repeats a message's usage in each content block event and may cut off its last line mid-write.
    #[DataProvider('endsWithoutAnExitLine')]
    public function testAJobKilledBeforeItsResultKeepsTheUsageOfEachMessageOnce(JobEnd $end): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code started\n", ReviewJob::ANSWER => implode("\n", [
            '{"type":"system","subtype":"init"}',
            '{"type":"assistant","message":{"id":"msg_1","content":[{"type":"text","text":"Reading"}],"usage":{"input_tokens":100,"output_tokens":20,"cache_read_input_tokens":40}}}',
            '{"type":"assistant","message":{"id":"msg_1","content":[{"type":"tool_use","id":"toolu_1","name":"Read","input":{"file_path":"'.ReviewJob::CHECKOUT.'/src/Cart.php"}}],"usage":{"input_tokens":100,"output_tokens":20,"cache_read_input_tokens":40}}}',
            '{"type":"user","message":{"content":[{"type":"tool_result","tool_use_id":"toolu_1","content":"<?php"}]}}',
            '{"type":"assistant","message":{"id":"msg_2","content":[{"type":"text","text":"The cart"}],"usage":{"input_tokens":300,"output_tokens":7}}}',
            '{"type":"assistant","message":{"id":"msg_3","content":[{"type":"te',
        ])]);

        try {
            (void) $this->reviews(new JobResult($end, $output))->run($this->request());
            self::fail('A job that was cut off was taken as an answer.');
        } catch (ReviewJobFailure|UnreadableJobAnswer $failure) {
            self::assertSame([[100, 20, 40], [300, 7, null]], array_map(static fn (TokenUsageInterface $usage): array => [$usage->getPromptTokens(), $usage->getCompletionTokens(), $usage->getCachedTokens()], $failure->usage));
        }
    }

    // A signal from outside ends the job with a code the script never exits with, so the code alone does not tell a refusal from a CLI that ran.
    public function testAJobThatEndedWithAnotherCodeAfterItsCliStartedIsNoRefusal(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code started\nrefused: the CLI's own words\n", ReviewJob::ANSWER => '{"type":"result","is_error":false,"result":"ok","usage":{"input_tokens":100,"output_tokens":20}}']);

        try {
            (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 137), $output))->run($this->request());
            self::fail('A job that was cut off was taken as an answer.');
        } catch (ReviewJobFailure|UnreadableJobAnswer $failure) {
            self::assertSame('The review job ended with 137 and may have run the reviewer\'s CLI claude_code.', $failure->getMessage());
            self::assertSame(ReviewJobStage::AfterTheCli, $failure->stage);
            self::assertSame([100, 20], [$failure->usage[0]->getPromptTokens(), $failure->usage[0]->getCompletionTokens()]);
        }
    }

    /**
     * @return iterable<string, array{JobCause}>
     */
    public static function engineStops(): iterable
    {
        yield 'timed out' => [JobCause::TimedOut];
        yield 'out of memory' => [JobCause::MemoryKilled];
    }

    #[DataProvider('engineStops')]
    public function testAJobTheEngineStoppedBeforeTheScriptStartedTheCliIsBeforeTheCli(JobCause $cause): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "error: claude_code started\n"]);

        try {
            (void) $this->reviews(new JobResult(new JobEnd($cause, 137), $output))->run($this->request());
            self::fail('A stopped job was taken as an answer.');
        } catch (ReviewJobFailure $failure) {
            self::assertSame(ReviewJobStage::BeforeTheCli, $failure->stage);
            self::assertSame([], $failure->usage);
        }
    }

    /**
     * @return iterable<string, array{RuntimeException|InvalidArgumentException}>
     */
    public static function runnerFailures(): iterable
    {
        yield 'the job is refused' => [JobRefused::forLimits()];
        yield 'an event is not recorded' => [JobEventNotRecorded::for('job_ended', 'the disk is full')];
    }

    public function testAnEngineFailureIsLoggedWithItsReasonAndReachesTheCallerWithTheSameReason(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;
        $reason = 'The egress proxy intakt-egress-1 did not get ready, because it is unhealthy; the job was not started.';

        $failure = $this->engineFailureOf(DockerEngineFailed::proxyNotReady('intakt-egress-1', 'it is unhealthy'), $this->requestWithLogin());

        self::assertSame([$reason, $reason], [$failure->getMessage(), $failure->keySafeReason]);
        self::assertSame([['warning', 'The container engine failed the review job of {project}: {reason}', ['project' => 'demo', 'reviewer' => 'correctness', 'reason' => $reason, 'exception' => $failure]]], $logger->cleanLogs());
    }

    public function testAnEngineFailureThatEchoesTheLoginOrTheGatewaysPassIsLoggedAndThrownWithoutThem(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec): never {
            $this->ran = $spec;

            throw DockerEngineFailed::refused('containers/create', 400, sprintf('invalid environment: PASS=%s TOKEN=PLANT-login-token', (string) $spec->egress->login?->pass));
        });

        $failure = $this->engineFailureFrom($runner, $this->requestWithLogin());

        $reason = 'The Docker Engine refused containers/create with status 400: invalid environment: PASS=[redacted] TOKEN=[redacted]';
        self::assertSame([$reason, $reason, [$reason]], [$failure->getMessage(), $failure->keySafeReason, array_column(array_column($logger->cleanLogs(), 2), 'reason')]);
        self::assertNotSame('', (string) $this->ran?->egress->login?->pass);
        self::assertTrue($failure->refusedTheContainer());
    }

    public function testAnEngineFailureThatEchoesOneTokenOfACodexLoginIsThrownWithoutIt(): void
    {
        $failure = $this->engineFailureOf(DockerEngineFailed::refused('containers/create', 400, 'bad value PLANT-codex-access'), $this->requestWithCodexLogin());

        self::assertSame('The Docker Engine refused containers/create with status 400: bad value [redacted]', $failure->keySafeReason);
    }

    // Two refused removals, because the job's container and its proxy are each removed in a finally of their own.
    public function testAnEngineFailureKeepsTheReasonsOfTheEngineFailuresItsCleanupReplacedFirstOneFirst(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;
        $jobContainerKept = EngineFailureInCleanup::replacing(DockerEngineFailed::unexpected('wait'), DockerEngineFailed::refused('containers/job', 500, 'busy'));

        $failure = $this->engineFailureOf(EngineFailureInCleanup::replacing($jobContainerKept, DockerEngineFailed::refused('containers/proxy', 500, 'busy too')), $this->requestWithLogin());

        $reason = 'The Docker Engine answered wait with an unexpected body. Then: The Docker Engine refused containers/job with status 500: busy Then: The Docker Engine refused containers/proxy with status 500: busy too';
        self::assertSame([$reason, $reason, [$reason]], [$failure->getMessage(), $failure->keySafeReason, array_column(array_column($logger->cleanLogs(), 2), 'reason')]);
        self::assertNull($failure->getPrevious());
    }

    public function testAnEngineFailureLeavesTheWordsOfAReplacedFailureOfAnotherClassOutOfItsReason(): void
    {
        $replaced = EngineFailureInCleanup::replacing(DockerEngineFailed::unexpected('wait'), DockerEngineFailed::refused('containers/job', 500, 'busy'));
        $wrapped = new RuntimeException('words of no engine', previous: $replaced);

        $failure = $this->engineFailureOf(EngineFailureInCleanup::replacing($wrapped, DockerEngineFailed::refused('containers/proxy', 500, 'busy too')), $this->requestWithLogin());

        self::assertSame('The Docker Engine answered wait with an unexpected body. Then: The Docker Engine refused containers/job with status 500: busy Then: The Docker Engine refused containers/proxy with status 500: busy too', $failure->keySafeReason);
    }

    public function testAnEngineFailureIsThrownWithoutTheSecretsThatAnEarlierFailureOfItsChainEchoes(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec): never {
            $echoed = sprintf('PASS=%s TOKEN=PLANT-login-token at https://user:PLANT-password@registry.example', (string) $spec->egress->login?->pass);

            throw EngineFailureInCleanup::replacing(DockerEngineFailed::refused('containers/create', 400, $echoed), DockerEngineFailed::refused('containers/proxy', 500, 'busy'));
        });

        $failure = $this->engineFailureFrom($runner, $this->requestWithLogin());

        self::assertSame('The Docker Engine refused containers/create with status 400: PASS=[redacted] TOKEN=[redacted] at https://[redacted]@registry.example Then: The Docker Engine refused containers/proxy with status 500: busy', $failure->keySafeReason);
    }

    // A held value replaced first would end the bearer's shape at its marker and leave the rest of that credential in the reason.
    public function testAnEngineFailureHidesTheWholeOfASecretThatOnlyStartsWithTheLoginOrTheGatewaysPass(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec): never {
            $withPass = sprintf('Bearer %s-PLANT-rest refused', (string) $spec->egress->login?->pass);

            throw EngineFailureInCleanup::replacing(DockerEngineFailed::refused('containers/create', 400, 'Bearer PLANT-login-token-PLANT-rest refused'), DockerEngineFailed::refused('containers/proxy', 500, $withPass));
        });

        $failure = $this->engineFailureFrom($runner, $this->requestWithLogin());

        $reason = 'The Docker Engine refused containers/create with status 400: [redacted] refused Then: The Docker Engine refused containers/proxy with status 500: [redacted] refused';
        self::assertSame([$reason, $reason, [$reason]], [$failure->getMessage(), $failure->keySafeReason, array_column(array_column($logger->cleanLogs(), 2), 'reason')]);
    }

    public function testAnEngineFailureHidesTheWholeOfASecretThatOnlyStartsWithATokenOfACodexLogin(): void
    {
        $failure = $this->engineFailureOf(DockerEngineFailed::refused('containers/create', 400, 'Bearer PLANT-codex-access-PLANT-rest refused'), $this->requestWithCodexLogin());

        self::assertSame('The Docker Engine refused containers/create with status 400: [redacted] refused', $failure->keySafeReason);
    }

    // The last failure alone answers, as it did before its reason named the earlier ones, because a caller runs the job again on this answer.
    #[TestWith(['containers/create', 'containers/proxy', false])]
    #[TestWith(['containers/proxy', 'containers/create', true])]
    public function testAnEngineFailureRefusesTheContainerOnlyWhenTheLastOfItsChainDid(string $firstCall, string $lastCall, bool $refused): void
    {
        $failure = $this->engineFailureOf(EngineFailureInCleanup::replacing(DockerEngineFailed::refused($firstCall, 500, 'busy'), DockerEngineFailed::refused($lastCall, 500, 'busy')), $this->request());

        self::assertSame($refused, $failure->refusedTheContainer());
    }

    // Scrubbed, because a file name can hold any byte and the ledger's JSON takes only UTF-8.
    public function testAnEngineFailureWhoseWordsAreNoUtf8IsThrownWithAReasonThatIs(): void
    {
        $failure = $this->engineFailureOf(DockerEngineFailed::proxySourcesUnreadable('docker/egress-proxy', "caf\xE9 is a symbolic link"), $this->request());

        self::assertSame('The sources of the egress proxy image in docker/egress-proxy cannot be read: caf? is a symbolic link', $failure->keySafeReason);
    }

    // The original failure is no cause of the thrown one, because a log prints every cause with its message and its trace.
    public function testAnEngineFailureLeavesNeitherTheOriginalNorTheLoginNorTheGatewaysPassInItsCauseOrTrace(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec): never {
            $this->ran = $spec;

            throw DockerEngineFailed::refused('containers/create', 400, 'bad value PLANT-login-token');
        });
        $arguments = ini_set('zend.exception_ignore_args', '0');
        try {
            $failure = $this->engineFailureFrom($runner, $this->requestWithLogin());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $arguments);
        }

        self::assertNull($failure->getPrevious());
        $frames = array_filter($failure->getTrace(), static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'Intakt\\Core\\'));
        self::assertSame(['withKeySafeReason', 'loggedWithoutTheLogin', 'ranJob', 'run'], array_column($frames, 'function'));
        $pass = (string) $this->ran?->egress->login?->pass;
        self::assertNotSame('', $pass);
        $shown = print_r($frames, true);
        self::assertStringNotContainsString('PLANT-', $shown);
        self::assertStringNotContainsString($pass, $shown);
    }

    public function testAnEngineFailureStaysTheOneThrownWhenItsReasonCannotBeLogged(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('warning')->willThrowException(new RuntimeException('The log storage is full.'));

        self::assertSame('The Docker Engine answered wait with an unexpected body.', $this->engineFailureOf(DockerEngineFailed::unexpected('wait'), $this->request())->getMessage());
    }

    // Not a ReviewJobFailure with a stage, because only the runner knows how far the job came.
    #[DataProvider('runnerFailures')]
    public function testAFailureOfTheRunnerReachesTheCallerAsItIs(RuntimeException|InvalidArgumentException $failure): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException($failure);

        $this->expectExceptionObject($failure);

        (void) $this->useCase($runner)->run($this->request());
    }

    public function testAPromptFolderThatCannotBeListedDoesNotFailTheReview(): void
    {
        new Filesystem()->mkdir($this->folder.'/prompts', 0o700);
        chmod($this->folder.'/prompts', 0o300);

        try {
            $answer = $this->reviews($this->answered(self::CLAUDE_ANSWER))->run($this->request());
        } finally {
            chmod($this->folder.'/prompts', 0o700);
        }

        self::assertSame('{"verdict":"approve"}', $answer->text);
    }

    public function testInputFilesAKilledWorkerLeftBehindAreRemovedAndFreshOnesStay(): void
    {
        $files = new Filesystem();
        foreach (['login-old' => 1870, 'review-old.md' => 1870, 'reader-old.mjs' => 1870, 'build-login-old' => 1870, 'login-fresh' => 1700, 'review-fresh.md' => 1700, 'reader-fresh.mjs' => 1700, 'build-login-fresh' => 1700, 'other-old' => 1870] as $name => $age) {
            $files->dumpFile($this->folder.'/prompts/'.$name, 'PLANT');
            $files->touch($this->folder.'/prompts/'.$name, new MockClock(self::NOW)->now()->getTimestamp() - $age);
        }

        (void) $this->reviewsAnswering('fine')->run($this->requestWithLogin());

        self::assertSame(['build-login-fresh', 'login-fresh', 'other-old', 'reader-fresh.mjs', 'review-fresh.md'], array_values(array_diff((array) scandir($this->folder.'/prompts'), ['.', '..'])));
    }

    // A build job may run longer than the age a review removes files at, so only the lock keeps the login of a running build.
    public function testAnOldBuildLoginWhoseLockIsHeldStaysUntilTheLockIsFree(): void
    {
        $login = $this->folder.'/prompts/build-login-running';
        new Filesystem()->dumpFile($login, 'PLANT');
        new Filesystem()->touch($login, new MockClock(self::NOW)->now()->getTimestamp() - 1870);
        $build = new SplFileObject($login);
        self::assertTrue($build->flock(LOCK_EX));

        (void) $this->reviewsAnswering('fine')->run($this->request());
        self::assertFileExists($login);

        self::assertTrue($build->flock(LOCK_UN));
        (void) $this->reviewsAnswering('fine')->run($this->request());
        self::assertFileDoesNotExist($login);
    }

    // The engine can take longer to start a job than the age a killed worker's file is removed at, so only the lock tells the two apart.
    public function testTheInputsOfAJobThatIsStillStartingStayWhileAnotherReviewRemovesOldOnes(): void
    {
        $first = [];
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use (&$first, &$runner): JobResult {
            $first[] = [$spec->inputs[1]->hostPath, $spec->inputs[2]->hostPath];
            if (1 === count($first)) {
                new Filesystem()->touch($first[0], new MockClock(self::NOW)->now()->getTimestamp() - 1870);
                (void) $this->useCase($runner)->run($this->requestWithCodexLogin());
                self::assertSame([true, true], array_map(is_file(...), $first[0]));
            }

            return $this->answered(self::CODEX_ANSWER, 'codex');
        });

        (void) $this->useCase($runner)->run($this->requestWithCodexLogin());

        self::assertCount(2, $first);
        self::assertSame([], glob($this->folder.'/prompts/*'));
    }

    public function testAnOutputTheRunnerRefusesIsNoResult(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobOutputRefused::tooLarge('answer', 16));

        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The review job left an output the runner refuses to read.');

        (void) $this->useCase($runner)->run($this->request());
    }

    public function testAnOutputTheRunnerRefusesCountsAsAfterTheCli(): void
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException(JobOutputRefused::tooLarge('answer', 16));

        try {
            (void) $this->useCase($runner)->run($this->request());
            self::fail('A refused output was taken as an answer.');
        } catch (ReviewJobFailure $failure) {
            self::assertSame(ReviewJobStage::AfterTheCli, $failure->stage);
        }
    }

    public function testAFailedAnswerKeepsTheLoginOutOfItsTrace(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code exited with 0\n", ReviewJob::ANSWER => '{"type":"result","is_error":true,"result":"PLANT-login-token"}'."\n".'{"type":']);

        $failure = null;
        $arguments = ini_set('zend.exception_ignore_args', '0');
        try {
            (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), $output))->run($this->requestWithLogin());
        } catch (UnreadableJobAnswer $failure) {
        } finally {
            ini_set('zend.exception_ignore_args', (string) $arguments);
        }

        self::assertInstanceOf(UnreadableJobAnswer::class, $failure);
        self::assertStringNotContainsString('PLANT-login', print_r($failure->getTrace(), true));
    }

    public function testNoFailuresTraceHoldsThePrompt(): void
    {
        $wrongAccount = new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), 'PLANT-login-token');
        $model = new ResolvedModel(Provider::ClaudeCode, 'model');
        $request = new ReviewJobRequest('demo', $this->folder.'/checkout', str_repeat('0', 40), 'correctness', $model, 'PLANT-prompt');
        $calls = [static fn (): ReviewJobRequest => new ReviewJobRequest('demo', '/checkout', str_repeat('0', 40), 'correctness', $model, 'PLANT-prompt', $wrongAccount)];
        foreach ([new JobEnd(JobCause::Exited, 0), new JobEnd(JobCause::Exited, 1), new JobEnd(JobCause::TimedOut, 137)] as $end) {
            $job = $this->reviews(new JobResult($end, OutputFiles::of([])));
            $calls[] = static fn (): ReviewJobAnswer => $job->run($request);
        }
        // Thrown inside the runner, so its trace holds the probe watcher and the login redaction it keeps.
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(static fn (JobSpec $spec): never => throw JobRefused::alreadyRunning($spec->id));
        $probing = $this->useCase($runner);
        $calls[] = static fn (): ReviewJobAnswer => $probing->run(new ReviewJobRequest('demo', $request->checkout, self::HEAD, 'correctness', $model, 'PLANT-prompt', probes: new JobProbes()));

        foreach ($calls as $number => $call) {
            $shown = $this->shownByAFailureOf($call);

            self::assertStringStartsWith('told:', $shown, (string) $number);
            self::assertStringNotContainsString('PLANT-', $shown, (string) $number);
        }
    }

    /**
     * @return iterable<string, array{ResolvedModel, Provider}>
     */
    public static function loginsOfAnotherProvider(): iterable
    {
        yield 'a codex login for a claude_code reviewer' => [new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), Provider::Codex];
        yield 'a claude_code login for a codex reviewer' => [new ResolvedModel(Provider::Codex, 'gpt-5.5'), Provider::ClaudeCode];
    }

    #[DataProvider('loginsOfAnotherProvider')]
    public function testARequestRefusesALoginTheReviewersCliDoesNotTake(ResolvedModel $model, Provider $account): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', $model, 'prompt', new AccountLogin(new Account($account, Account::DEFAULT), 'PLANT-login-token'));
    }

    public function testACodexLoginIsAReadOnlyInputOfItsOwnAndOnlyItsPathReachesTheCommand(): void
    {
        $staged = '';
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use (&$staged): JobResult {
            $this->ran = $spec;
            $staged = (string) file_get_contents($spec->inputs[2]->hostPath);

            return $this->answered(self::CODEX_ANSWER, 'codex');
        });

        (void) $this->useCase($runner)->run($this->requestWithCodexLogin());

        self::assertSame(self::CODEX_LOGIN, $staged);
        self::assertSame(ReviewJob::LOGIN, $this->ran?->inputs[2]->containerPath);
        self::assertSame([ReviewJob::PROMPT, 'codex', 'gpt-5.5', ReviewJob::LOGIN], array_slice([...$this->ran->command], 6));
        self::assertStringNotContainsString('PLANT-codex', implode(' ', [...$this->ran->command]));
    }

    public function testACodexAnswerQuotingOneTokenOfTheLoginComesOutRedacted(): void
    {
        $answer = "{\"type\":\"item.completed\",\"item\":{\"type\":\"agent_message\",\"text\":\"it is PLANT-codex-access and PLANT-codex-refresh\"}}\n{\"type\":\"turn.completed\",\"usage\":{}}\n";

        $reviewed = $this->reviews($this->answered($answer, 'codex'))->run($this->requestWithCodexLogin());

        self::assertSame('it is [redacted] and [redacted]', $reviewed->text);
    }

    public function testACodexRefusalQuotingOneTokenOfTheLoginComesOutRedacted(): void
    {
        $refused = '';
        try {
            (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 1), new JobOutput(new JobOutputFile(ReviewJob::LOG, "refused: Bearer PLANT-codex-id here\n"))))->run($this->requestWithCodexLogin());
        } catch (ReviewJobFailure $failure) {
            $refused = $failure->getMessage();
        }

        self::assertSame('The review job refused to run the reviewer: Bearer [redacted] here.', $refused);
    }

    public function testACliThatExitedWithAFailingStatusFailsWhateverItsAnswerSays(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code exited with 0\nclaude_code exited with 1\n", ReviewJob::ANSWER => self::CLAUDE_ANSWER]);

        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The reviewer\'s CLI claude_code exited with 1.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), $output))->run($this->request());
    }

    public function testACliThatExitedWithAFailingStatusKeepsTheUsageItReported(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code exited with 1\n", ReviewJob::ANSWER => '{"type":"result","is_error":true,"result":"","usage":{"input_tokens":100,"output_tokens":20}}']);

        try {
            (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), $output))->run($this->request());
            self::fail('A failed CLI was taken as an answer.');
        } catch (ReviewJobFailure $failure) {
            self::assertSame([100, 20], [$failure->usage[0]->getPromptTokens(), $failure->usage[0]->getCompletionTokens()]);
        }
    }

    // The line beside the events is a diagnostic, which must hide no reason.
    public function testAClaudeCodeJobWhoseCliFailedLogsTheReasonOfItsResultEvent(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;

        $failure = $this->failureOf($this->failedClaudeCodeJob("not an event\n".self::CLAUDE_ERROR), $this->request());

        self::assertSame([['warning', 'The reviewer\'s Claude Code CLI in the review job of {project} reported an error: {reason}', ['project' => 'demo', 'reviewer' => 'correctness', 'reason' => 'Not logged in · Please run /login', 'exception' => $failure]]], $logger->cleanLogs());
        self::assertSame(['The reviewer\'s CLI claude_code exited with 1.', 'the reviewer\'s CLI in the review job failed'], [$failure->getMessage(), $failure->keySafeInWords()]);
    }

    public function testAClaudeCodeJobWhoseCliReportedAnErrorAndExitedCleanlyLogsItsReasonToo(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;

        try {
            (void) $this->reviews($this->answered(self::CLAUDE_ERROR))->run($this->request());
            self::fail('An error of the CLI was taken as an answer.');
        } catch (UnreadableJobAnswer) {
        }

        self::assertSame(['Not logged in · Please run /login'], array_column(array_column($logger->cleanLogs(), 2), 'reason'));
    }

    public function testTheLoggedReasonOfAFailedClaudeCodeJobHoldsNoLogin(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;

        $this->failureOf($this->failedClaudeCodeJob('{"type":"result","is_error":true,"result":"PLANT-login-token and PLANT-login-token were refused"}'), $this->requestWithLogin());

        self::assertSame(['[redacted] and [redacted] were refused'], array_column(array_column($logger->cleanLogs(), 2), 'reason'));
    }

    #[TestWith(['{"type":"result","is_error":false,"result":"fine"}'], 'an answer')]
    #[TestWith(['{"type":"result","is_error":"true","result":"fine"}'], 'an error flag that is no boolean')]
    #[TestWith(['{"type":"result","is_error":true,"result":" "}'], 'a blank reason')]
    #[TestWith(['{"type":"result","is_error":true,"result":{"text":"no"}}'], 'a reason that is no text')]
    #[TestWith(['{"type":"assistant","is_error":true,"result":"no"}'], 'another event')]
    #[TestWith(["{\"type\":\"result\",\"is_error\":true,\"result\":\"no\"}\n{\"type\":\"result\",\"is_error\":false,\"result\":\"fine\"}"], 'an error before the last result')]
    #[TestWith([''], 'no event')]
    public function testAFailedClaudeCodeJobWithoutAReportedErrorLogsNothing(string $answer): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;

        $this->failureOf($this->failedClaudeCodeJob($answer), $this->request());

        self::assertSame([], $logger->cleanLogs());
    }

    public function testAClaudeCodeJobsFailureKeepsItsUsageAndStageWhenItsReasonCannotBeLogged(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->expects(self::once())->method('warning')->willThrowException(new RuntimeException('The log storage is full.'));

        $failure = $this->failureOf($this->failedClaudeCodeJob('{"type":"result","is_error":true,"result":"API Error: 529","usage":{"input_tokens":100,"output_tokens":20}}'), $this->request());

        self::assertSame([100, 20, ReviewJobStage::AfterTheCli], [$failure->usage[0]->getPromptTokens(), $failure->usage[0]->getCompletionTokens(), $failure->stage]);
    }

    public function testAClaudeCodeJobThatEndedOnASpentPlanCoolsItsAccountDownAndKeepsItsWordsUsageAndStageBesideTheLimit(): void
    {
        $account = new Account(Provider::ClaudeCode, Account::DEFAULT);
        $this->cooldowns = $this->createMock(AccountCooldowns::class);
        $this->cooldowns->expects(self::once())->method('coolDownUntilPlanResets')->with($account, 'You\'ve hit your 5-hour limit · resets <time> (<zone>)');
        $this->cooldowns->expects(self::once())->method('isCoolingDown')->with($account)->willReturn(true);
        $spentBefore = '{"type":"assistant","message":{"id":"msg_1","usage":{"input_tokens":100,"output_tokens":20}}}'."\n";

        $failure = $this->failureOf($this->failedClaudeCodeJob($spentBefore.$this->spentClaudeCodePlan()), $this->requestWithLogin());

        self::assertInstanceOf(RateLimitExceededException::class, $failure->accountError());
        self::assertSame(['the reviewer\'s CLI in the review job failed', ReviewJobStage::AfterTheCli], [$failure->keySafeInWords(), $failure->stage]);
        self::assertSame([[100, 20]], array_map(static fn (TokenUsageInterface $part): array => [$part->getPromptTokens(), $part->getCompletionTokens()], $failure->usage));
    }

    // A failure, because the vendor tries an unreadable answer again in a new job, which would meet the same spent plan.
    public function testAClaudeCodeJobThatExitedCleanlyOnASpentPlanIsAFailureAndNoUnreadableAnswer(): void
    {
        $this->cooldowns = self::createStub(AccountCooldowns::class);
        $this->cooldowns->method('isCoolingDown')->willReturn(true);

        $failure = $this->failureOf($this->answered($this->spentClaudeCodePlan()), $this->requestWithLogin());

        self::assertInstanceOf(RateLimitExceededException::class, $failure->accountError());
        self::assertSame('the reviewer\'s CLI in the review job ended on an account error', $failure->keySafeInWords());
    }

    public function testAClaudeCodeJobsFailureCarriesNoLimitWhenItsCooldownWasNotStored(): void
    {
        $this->cooldowns = self::createStub(AccountCooldowns::class);
        $this->cooldowns->method('isCoolingDown')->willReturn(false);

        self::assertNull($this->failureOf($this->failedClaudeCodeJob($this->spentClaudeCodePlan()), $this->requestWithLogin())->accountError());
    }

    public function testAClaudeCodeJobsFailureSurvivesACooldownThatCannotBeWritten(): void
    {
        $this->cooldowns = self::createStub(AccountCooldowns::class);
        $this->cooldowns->method('coolDownUntilPlanResets')->willThrowException(new RuntimeException('The cooldown store is unavailable.'));

        $failure = $this->failureOf($this->failedClaudeCodeJob($this->spentClaudeCodePlan()), $this->requestWithLogin());

        self::assertSame(['The reviewer\'s CLI claude_code exited with 1.', null], [$failure->getMessage(), $failure->accountError()]);
    }

    public function testAClaudeCodeJobsLimitIsKeptWhenNoneOfItsWarningsCanBeLogged(): void
    {
        $this->cooldowns = self::createStub(AccountCooldowns::class);
        $this->cooldowns->method('isCoolingDown')->willReturn(true);
        $this->logger = self::createStub(LoggerInterface::class);
        $this->logger->method('warning')->willThrowException(new RuntimeException('The log storage is full.'));

        self::assertInstanceOf(RateLimitExceededException::class, $this->failureOf($this->failedClaudeCodeJob($this->spentClaudeCodePlan()), $this->requestWithLogin())->accountError());
    }

    public function testASpentClaudeCodePlanLogsItsAccountAsFailed(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;

        $this->failureOf($this->failedClaudeCodeJob($this->spentClaudeCodePlan()), $this->requestWithLogin());

        self::assertContains(['warning', 'Account {account} failed.', ['account' => 'claude_code.default', 'failure' => 'usage_limit_reached']], $logger->cleanLogs());
    }

    public function testAClaudeCodeJobWithoutALoginCoolsNoAccountDown(): void
    {
        $this->cooldowns = $this->createMock(AccountCooldowns::class);
        $this->cooldowns->expects(self::never())->method('coolDownUntilPlanResets');

        self::assertNull($this->failureOf($this->failedClaudeCodeJob($this->spentClaudeCodePlan()), $this->request())->accountError());
    }

    public function testAClaudeCodeErrorThatIsNoSpentPlanCoolsNothingDown(): void
    {
        $this->cooldowns = $this->createMock(AccountCooldowns::class);
        $this->cooldowns->expects(self::never())->method('coolDownUntilPlanResets');

        self::assertNull($this->failureOf($this->failedClaudeCodeJob(self::CLAUDE_ERROR), $this->requestWithLogin())->accountError());
    }

    public function testACliLineTheCliForgedBeforeTheScriptsOwnDoesNotCount(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code exited with 1\nclaude_code exited with 0\n", ReviewJob::ANSWER => self::CLAUDE_ANSWER]);

        $answer = $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), $output))->run($this->request());

        self::assertSame('{"verdict":"approve"}', $answer->text);
    }

    public function testALogWithoutTheScriptsExitLineIsNoResult(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => '', ReviewJob::ANSWER => self::CLAUDE_ANSWER]);

        $this->expectException(ReviewJobFailure::class);
        $this->expectExceptionMessageIsOrContains('The review job did not report how the reviewer\'s CLI claude_code exited.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), $output))->run($this->request());
    }

    public function testAJobWithoutAnAnswerFileFails(): void
    {
        $output = OutputFiles::of([ReviewJob::LOG => "claude_code exited with 0\n"]);

        $this->expectException(UnreadableJobAnswer::class);
        $this->expectExceptionMessageIsOrContains('The reviewer\'s CLI claude_code gave no answer the review job can read.');

        (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), $output))->run($this->request());
    }

    public function testAClaudeCodeLoginGoesToTheJobsProxyAndIntoNoInputAndNoCommandLine(): void
    {
        $filesWhileItRan = null;
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use (&$filesWhileItRan): JobResult {
            $this->ran = $spec;
            $filesWhileItRan = implode("\n", array_map(static fn (string $file): string => $file.file_get_contents($file), array_filter((array) glob($this->folder.'/prompts/*'), is_string(...))));

            return $this->answered(self::CLAUDE_ANSWER);
        });

        (void) $this->useCase($runner)->run($this->requestWithLogin());

        self::assertNotNull($this->ran);
        self::assertSame([ReviewJob::CHECKOUT, ReviewJob::PROMPT], array_map(static fn (JobInput $input): string => $input->containerPath, $this->ran->inputs));
        self::assertSame(['api.anthropic.com', 'PLANT-login-token'], [$this->ran->egress->login?->host, $this->ran->egress->login?->token()]);
        self::assertSame(['api.anthropic.com'], [...$this->ran->egress->hosts]);
        self::assertSame(['', '', '', '', EgressLogin::GATEWAY, $this->ran->egress->login?->pass], array_slice([...$this->ran->command], 9));
        self::assertStringContainsString('PLANT-prompt', (string) $filesWhileItRan);
        self::assertStringNotContainsString('PLANT-login', $filesWhileItRan.implode(' ', [...$this->ran->command]));
        // Still held, so an address the job was refused is recorded without it.
        self::assertSame('[redacted].example', $this->ran->heldLogin?->redactedIn('PLANT-login-token.example'));
    }

    public function testEachClaudeCodeReviewGetsAPassOfItsOwn(): void
    {
        $passes = [];
        foreach ([1, 2] as $_) {
            (void) $this->reviewsAnswering('fine')->run($this->requestWithLogin());
            $passes[] = $this->ran?->egress->login?->pass;
        }

        self::assertCount(2, array_unique(array_filter($passes, is_string(...))));
    }

    // Its proxy signs in to Claude Code's vendor only, so a Codex job gets no gateway and its login stays an input.
    public function testACodexReviewGetsNoLoginGateway(): void
    {
        (void) $this->reviews($this->answered(self::CODEX_ANSWER, 'codex'))->run($this->requestWithCodexLogin());

        self::assertNotNull($this->ran);
        self::assertNull($this->ran->egress->login);
        self::assertNotContains(EgressLogin::GATEWAY, [...$this->ran->command]);
        self::assertFileDoesNotExist($this->ran->inputs[2]->hostPath);
    }

    public function testALoginWhoseWriteFailsLeavesNoFileAndNoTokenInTheTrace(): void
    {
        $filesystem = new class extends Filesystem {
            #[Override]
            public function appendToFile(string $filename, $content, bool $lock = false): void
            {
                parent::appendToFile($filename, str_starts_with(basename($filename), 'login-') ? 'PLANT-login' : $content, $lock);
                if (str_starts_with(basename($filename), 'login-')) {
                    throw new IOException('The disk is full.');
                }
            }
        };

        $failure = null;
        $arguments = ini_set('zend.exception_ignore_args', '0');
        try {
            (void) $this->useCase(self::createStub(JobRunner::class), filesystem: $filesystem)->run($this->requestWithCodexLogin());
        } catch (IOException $failure) {
        } finally {
            ini_set('zend.exception_ignore_args', (string) $arguments);
        }

        self::assertSame('The disk is full.', $failure?->getMessage());
        self::assertNull($failure->getPrevious());
        self::assertDoesNotMatchRegularExpression('/PLANT-(login|codex)/', print_r($failure->getTrace(), true));
        self::assertSame([], glob($this->folder.'/prompts/*'));
    }

    public function testAnAnswerQuotingTheLoginComesOutRedacted(): void
    {
        $answer = $this->reviewsAnswering('it is PLANT-login-token and \u0050LANT-login-token')->run($this->requestWithLogin());

        self::assertSame('it is [redacted] and [redacted]', $answer->text);
    }

    public function testARefusalQuotingTheLoginComesOutRedacted(): void
    {
        $refused = '';
        try {
            (void) $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 1), new JobOutput(new JobOutputFile(ReviewJob::LOG, "refused: no PLANT-login-token here\n"))))->run($this->requestWithLogin());
        } catch (ReviewJobFailure $failure) {
            $refused = $failure->getMessage();
        }

        self::assertSame('The review job refused to run the reviewer: no [redacted] here.', $refused);
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-review-job-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder.'/checkout');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function failedClaudeCodeJob(string $answer): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $answer."\n", ReviewJob::LOG => "claude_code started\nclaude_code exited with 1\n"]));
    }

    private function spentClaudeCodePlan(): string
    {
        return new Filesystem()->readFile(__DIR__.'/fixtures/claude-code-spent-plan.jsonl');
    }

    private function failureOf(JobResult $result, ReviewJobRequest $request): ReviewJobFailure
    {
        try {
            (void) $this->reviews($result)->run($request);
        } catch (ReviewJobFailure $failure) {
            return $failure;
        }

        self::fail('A failed CLI was taken as an answer.');
    }

    private function engineFailureOf(DockerEngineFailed $thrown, ReviewJobRequest $request): DockerEngineFailed
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willThrowException($thrown);

        return $this->engineFailureFrom($runner, $request);
    }

    private function engineFailureFrom(JobRunner $runner, ReviewJobRequest $request): DockerEngineFailed
    {
        try {
            (void) $this->useCase($runner)->run($request);
        } catch (DockerEngineFailed $failure) {
            return $failure;
        }

        self::fail('A failed engine was taken as an answer.');
    }

    private function expiredCodexJob(): JobResult
    {
        $events = ['{"type":"turn.started"}', json_encode(['type' => 'error', 'message' => ReviewJobAnswerTest::EXPIRED], JSON_THROW_ON_ERROR), json_encode(['type' => 'turn.failed', 'error' => ['message' => ReviewJobAnswerTest::EXPIRED]], JSON_THROW_ON_ERROR)];

        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => implode("\n", $events)."\n", ReviewJob::LOG => "codex started\ncodex exited with 1\n"]));
    }

    private function codexJobRefusedOn(EgressRefusal $refusal): JobResult
    {
        $events = ['{"type":"turn.started"}', json_encode(['type' => 'error', 'message' => self::REFRESH_NOT_REACHED], JSON_THROW_ON_ERROR)];

        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => implode("\n", $events)."\n", ReviewJob::LOG => "codex started\ncodex exited with 1\n"]), [], [$refusal]);
    }

    private function answered(string $answer, string $provider = 'claude_code'): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => $answer, ReviewJob::LOG => $provider." exited with 0\n"]));
    }

    /**
     * @param array<string, string> $images
     */
    private function reviews(JobResult $result, array $images = ['demo' => 'intakt-job/demo:review']): ReviewJob
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($result): JobResult {
            $this->ran = $spec;
            $this->promptSeen = (string) file_get_contents($spec->inputs[1]->hostPath);

            return $result;
        });

        return $this->useCase($runner, $images);
    }

    private function request(?ResolvedModel $model = null, string $project = 'demo', string $reviewer = 'correctness'): ReviewJobRequest
    {
        return new ReviewJobRequest(
            $project,
            $this->folder.'/checkout',
            self::HEAD,
            $reviewer,
            $model ?? new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'),
            'PLANT-prompt',
        );
    }

    private function reviewsAnswering(string $json): ReviewJob
    {
        return $this->reviews(new JobResult(new JobEnd(JobCause::Exited, 0), new JobOutput(new JobOutputFile(ReviewJob::ANSWER, '{"type":"result","is_error":false,"result":"'.$json.'"}'), new JobOutputFile(ReviewJob::LOG, "claude_code exited with 0\n"))));
    }

    private function requestWithLogin(): ReviewJobRequest
    {
        return new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'PLANT-prompt', new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'PLANT-login-token'));
    }

    private function requestWithCodexLogin(): ReviewJobRequest
    {
        return new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::Codex, 'gpt-5.5'), 'PLANT-prompt', new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), self::CODEX_LOGIN));
    }

    private function failureOfACodexJobOnALimit(?RateLimitExceededException $limit, JobCause $cause, string $lastLine): ReviewJobFailure
    {
        $this->accountErrors = self::createStub(CodexAccountErrors::class);
        $this->accountErrors->method('coolDownAfter')->willReturn($limit);

        try {
            (void) $this->reviews(new JobResult(new JobEnd($cause, 0), OutputFiles::of([ReviewJob::ANSWER => "{\"type\":\"error\",\"message\":\"You've hit your usage limit.\"}\n", ReviewJob::LOG => "codex started\n".$lastLine])))->run($this->requestWithCodexLogin());
        } catch (ReviewJobFailure $failure) {
            return $failure;
        }
        self::fail('A codex job that ended on an error was taken as an answer.');
    }

    private function codexRequestWithTheDiffFile(): ReviewJobRequest
    {
        return new ReviewJobRequest('demo', $this->folder.'/checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::Codex, 'gpt-5.5'), 'PLANT-prompt', new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), self::CODEX_LOGIN), 900, 'intakt-diff-0.diff');
    }

    /**
     * @param array<string, string> $images
     */
    private function useCase(JobRunner $runner, array $images = ['demo' => 'intakt-job/demo:review'], Filesystem $filesystem = new Filesystem()): ReviewJob
    {
        return new ReviewJob(new ReviewJobImages($images), $runner, $filesystem, new MockClock(self::NOW), $this->accountErrors ?? self::createStub(CodexAccountErrors::class), $this->cooldowns ?? self::createStub(AccountCooldowns::class), self::SCRIPT, $this->folder.'/prompts', new ReviewProbes(new MessageBus()), $this->logger ?? new NullLogger());
    }

    // Without the test runner's own frames, because they hold every other test; the closure is sensitive, because it holds the planted text itself.
    private function shownByAFailureOf(#[SensitiveParameter] Closure $call): string
    {
        $shown = '';
        $arguments = ini_set('zend.exception_ignore_args', '0');
        try {
            $call();
        } catch (ReviewJobFailure|InvalidArgumentException $failure) {
            for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                $shown .= 'told:'.$cause->getMessage().print_r(array_filter($cause->getTrace(), static fn (array $frame): bool => !str_starts_with($frame['class'] ?? '', 'PHPUnit')), true);
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $arguments);
        }

        return $shown;
    }
}
