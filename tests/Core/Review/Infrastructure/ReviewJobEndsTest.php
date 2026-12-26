<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Intakt\Core\Review\Infrastructure\ClaudeCodeJobEvents;
use Intakt\Core\Review\Infrastructure\ReportedUsage;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobAnswer;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\ReviewJobImages;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Core\Review\Infrastructure\UnreadableJobAnswer;
use Intakt\Tests\Core\Job\OutputFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\MessageBus;

// The ways a job of either provider ends without an answer, because each tells the caller whether the call may have been paid.
#[CoversClass(ReviewJob::class)]
#[CoversClass(ReviewJobFailure::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(ReviewJobRequest::class)]
#[UsesClass(ReviewJobAnswer::class)]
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
final class ReviewJobEndsTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../../../docker/job/review.sh';

    // Each stands for the provider's own line, so one row says the same of both.
    private const string STARTED = "\n{cli} started\n";

    private const string EXITED = "\n{cli} exited with 0\n";

    private const string USAGE = "{usage}\n";

    private const string CUT_LINE = '{"type":"re';

    private string $folder = '';

    /**
     * @return iterable<string, array{string}>
     */
    public static function logsOfAJobWhoseCliNeverStarted(): iterable
    {
        yield 'nothing' => [''];
        yield 'a start line cut off' => ["\n{cli} start"];
        yield 'a start line without its line end' => ["\n{cli} started"];
        yield 'a start line glued to an error' => ["error: {cli} started\n"];
        yield 'another provider\'s start line' => ["{other} started\n"];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function logsAndAnswersOfAJobWhoseCliStarted(): iterable
    {
        yield 'a start line' => [self::STARTED, self::USAGE];
        yield 'a start line and a cut answer' => [self::STARTED, self::USAGE.self::CUT_LINE];
        yield 'both lines' => [self::STARTED.self::EXITED, self::USAGE];
        yield 'a line of the CLI that looks like a refusal' => [self::STARTED."refused: the CLI's own words\n", self::USAGE];
    }

    #[DataProvider('logsOfAJobWhoseCliNeverStarted')]
    public function testAnEndWithoutAWholeStartLineIsBeforeTheCli(string $log): void
    {
        $this->assertEach([JobCause::TimedOut->value => [137]], [ReviewJob::LOG => $log], 'before_the_cli: The review job ran out of time.');
        $this->assertEach([JobCause::MemoryKilled->value => [137]], [ReviewJob::LOG => $log], 'before_the_cli: The review job ran out of memory.');
        $this->assertEach([JobCause::Exited->value => [1, 64, 137, 143]], [ReviewJob::LOG => $log], 'before_the_cli: The review job refused to run the reviewer: it exited with {code}.');
    }

    #[DataProvider('logsAndAnswersOfAJobWhoseCliStarted')]
    public function testAnEndWithAStartLineIsAfterTheCliAndKeepsTheUsage(string $log, string $answer): void
    {
        $files = [ReviewJob::LOG => $log, ReviewJob::ANSWER => $answer];

        $this->assertEach([JobCause::TimedOut->value => [137]], $files, 'after_the_cli: The review job ran out of time. 100');
        $this->assertEach([JobCause::MemoryKilled->value => [137]], $files, 'after_the_cli: The review job ran out of memory. 100');
        $this->assertEach([JobCause::Exited->value => [1, 64, 137, 143]], $files, 'after_the_cli: The review job ended with {code} and may have run the reviewer\'s CLI {cli}. 100');
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function outputsThatShowTheCliWithoutAStartLine(): iterable
    {
        yield 'an empty log and usage' => [[ReviewJob::LOG => '', ReviewJob::ANSWER => self::USAGE], ' 100'];
        yield 'no log and usage' => [[ReviewJob::ANSWER => self::USAGE], ' 100'];
        yield 'a start line cut off and usage' => [[ReviewJob::LOG => "\n{cli} start", ReviewJob::ANSWER => self::USAGE], ' 100'];
        yield 'another provider\'s start line and usage' => [[ReviewJob::LOG => "{other} started\n", ReviewJob::ANSWER => self::USAGE], ' 100'];
        yield 'a refusal and usage' => [[ReviewJob::LOG => "refused: the head\n", ReviewJob::ANSWER => self::USAGE], ' 100'];
        yield 'an empty log and an event without usage' => [[ReviewJob::LOG => '', ReviewJob::ANSWER => "{\"type\":\"system\"}\n"], ''];
        yield 'no log and an event without usage' => [[ReviewJob::ANSWER => "{\"type\":\"system\"}\n"], ''];
        yield 'an empty log and an event cut off' => [[ReviewJob::LOG => '', ReviewJob::ANSWER => self::CUT_LINE], ''];
        yield 'an empty log and no events' => [[ReviewJob::LOG => '', ReviewJob::ANSWER => "noise\n"], ''];
        yield 'an exit line alone' => [[ReviewJob::LOG => self::EXITED], ''];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('outputsThatShowTheCliWithoutAStartLine')]
    public function testAnEndWithASignOfTheCliButNoStartLineIsAfterTheCliAndKeepsTheUsage(array $files, string $tokens): void
    {
        $this->assertEach([JobCause::TimedOut->value => [137]], $files, 'after_the_cli: The review job ran out of time.'.$tokens);
        $this->assertEach([JobCause::MemoryKilled->value => [137]], $files, 'after_the_cli: The review job ran out of memory.'.$tokens);
        $this->assertEach([JobCause::Exited->value => [1, 64, 137, 143]], $files, 'after_the_cli: The review job ended with {code} and may have run the reviewer\'s CLI {cli}.'.$tokens);
    }

    public function testAnEmptyAnswerIsNoSignOfTheCli(): void
    {
        $this->assertEach([JobCause::TimedOut->value => [137]], [ReviewJob::LOG => '', ReviewJob::ANSWER => ''], 'before_the_cli: The review job ran out of time.');
    }

    public function testALoginThatIsPartOfAMarkerHidesNeitherTheStartNorTheExit(): void
    {
        $login = new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'claude_code');

        self::assertSame('after_the_cli: The review job ran out of time.', $this->toldOf($this->requestOf(Provider::ClaudeCode, $login), new JobEnd(JobCause::TimedOut, 137), [ReviewJob::LOG => self::STARTED]));
        self::assertSame('after_the_cli: The reviewer\'s CLI claude_code exited with 1.', $this->toldOf($this->requestOf(Provider::ClaudeCode, $login), new JobEnd(JobCause::Exited, 0), [ReviewJob::LOG => self::STARTED."claude_code exited with 1\n"]));
    }

    public function testARefusalsReasonHidesTheLogin(): void
    {
        $login = new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'PLANT-login-token');

        $told = $this->toldOf($this->requestOf(Provider::ClaudeCode, $login), new JobEnd(JobCause::Exited, 1), [ReviewJob::LOG => "refused: PLANT-login-token\n"]);

        self::assertStringStartsWith('before_the_cli: The review job refused to run the reviewer: ', $told);
        self::assertStringNotContainsString('PLANT', $told);
    }

    // What the CLI itself writes to its errors stays in the raw log, so nothing a caller is told may take text from there unredacted, or at all once the CLI started.
    public function testALoginTheCliWritesToItsErrorsReachesNothingTheCallerIsTold(): void
    {
        $login = new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'PLANT-login-token');
        $log = self::STARTED."authorization: PLANT-login-token\nrefused: PLANT-login-token\n";
        $ends = [[new JobEnd(JobCause::Exited, 0), $log.self::EXITED], [new JobEnd(JobCause::Exited, 0), $log], [new JobEnd(JobCause::Exited, 0), $log."claude_code exited with 1\n"], [new JobEnd(JobCause::Exited, 1), $log], [new JobEnd(JobCause::TimedOut, 137), $log], [new JobEnd(JobCause::MemoryKilled, 137), $log]];

        foreach ($ends as [$end, $written]) {
            $told = $this->toldOf($this->requestOf(Provider::ClaudeCode, $login), $end, [ReviewJob::LOG => $written, ReviewJob::ANSWER => "{\"type\":\"result\",\"is_error\":true,\"result\":\"PLANT-login-token\"}\n"]);

            self::assertStringStartsWith('after_the_cli: ', $told);
            self::assertStringNotContainsString('PLANT', $told);
        }
    }

    public function testAnEndWithoutALogIsAfterTheCliUnlessTheScriptEndedItself(): void
    {
        $this->assertEach([JobCause::TimedOut->value => [137]], [], 'after_the_cli: The review job ran out of time.');
        $this->assertEach([JobCause::MemoryKilled->value => [137]], [], 'after_the_cli: The review job ran out of memory.');
        $this->assertEach([JobCause::Exited->value => [137, 143]], [], 'after_the_cli: The review job ended with {code} and may have run the reviewer\'s CLI {cli}.');
        $this->assertEach([JobCause::Exited->value => [1, 64]], [], 'before_the_cli: The review job refused to run the reviewer: it exited with {code}.');
    }

    #[TestWith(["warning: cut\nrefused: the head\n", 'the head'])]
    #[TestWith(["\nrefused: the he", 'it exited with 1'])]
    #[TestWith(["warning: refused: the head\n", 'it exited with 1'])]
    public function testARefusalsReasonIsAWholeLine(string $log, string $reason): void
    {
        $this->assertEach([JobCause::Exited->value => [1]], [ReviewJob::LOG => $log], 'before_the_cli: The review job refused to run the reviewer: '.$reason.'.');
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function logsWithoutAWholeExitLine(): iterable
    {
        yield 'no log' => [null];
        yield 'nothing' => [''];
        yield 'a start line' => [self::STARTED];
        yield 'an exit line glued to an error' => [self::STARTED."warning: {cli} exited with 0\n"];
        yield 'an exit line cut off' => [self::STARTED."\n{cli} exited with 0"];
        yield 'another provider\'s exit line' => [self::STARTED."{other} exited with 0\n"];
    }

    #[DataProvider('logsWithoutAWholeExitLine')]
    public function testASuccessfulJobWithoutAWholeExitLineIsNoAnswer(?string $log): void
    {
        $this->assertEach([JobCause::Exited->value => [0]], [ReviewJob::LOG => $log, ReviewJob::ANSWER => self::USAGE], 'after_the_cli: The review job did not report how the reviewer\'s CLI {cli} exited. 100');
    }

    #[TestWith([1])]
    #[TestWith([137])]
    #[TestWith([143])]
    public function testACliThatFailedIsAfterTheCliAndKeepsTheUsage(int $status): void
    {
        $this->assertEach([JobCause::Exited->value => [0]], [ReviewJob::LOG => self::STARTED."warning\n\n{cli} exited with ".$status."\n", ReviewJob::ANSWER => self::USAGE.self::CUT_LINE], 'after_the_cli: The reviewer\'s CLI {cli} exited with '.$status.'. 100');
    }

    #[TestWith([null, ''])]
    #[TestWith(['', ''])]
    #[TestWith([self::USAGE.self::CUT_LINE, ' 100'])]
    #[TestWith([self::USAGE.self::CUT_LINE."\n", ''])]
    #[TestWith([self::USAGE."\0\n", ''])]
    #[TestWith(["noise\n".self::USAGE, ''])]
    #[TestWith([self::USAGE, ' 100'])]
    public function testACliThatSucceededWithoutAReadableAnswerIsAfterTheCli(?string $answer, string $tokens): void
    {
        $this->assertEach([JobCause::Exited->value => [0]], [ReviewJob::LOG => self::STARTED.self::EXITED, ReviewJob::ANSWER => $answer], 'after_the_cli: The reviewer\'s CLI {cli} gave no answer the review job can read.'.$tokens);
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-review-job-ends-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder.'/checkout');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    /**
     * @param array<string, list<int>>   $codesByCause
     * @param array<string, string|null> $files
     */
    private function assertEach(array $codesByCause, array $files, string $told): void
    {
        foreach ([Provider::ClaudeCode, Provider::Codex] as $provider) {
            foreach ($codesByCause as $cause => $codes) {
                foreach ($codes as $code) {
                    self::assertSame($this->filledIn($told, $provider, $code), $this->toldOf($this->requestOf($provider), new JobEnd(JobCause::from($cause), $code), $files));
                }
            }
        }
    }

    private function filledIn(string $text, Provider $provider, int $code): string
    {
        $usage = '"usage":{"input_tokens":100,"output_tokens":20}}';

        return strtr($text, [
            '{cli}' => $provider->value,
            '{other}' => Provider::Codex === $provider ? 'claude_code' : 'codex',
            '{usage}' => (Provider::Codex === $provider ? '{"type":"turn.completed",' : '{"type":"result","is_error":true,"result":"",').$usage,
            '{code}' => (string) $code,
        ]);
    }

    private function requestOf(Provider $provider, ?AccountLogin $login = null): ReviewJobRequest
    {
        return new ReviewJobRequest('demo', $this->folder.'/checkout', str_repeat('0', 40), 'correctness', new ResolvedModel($provider, 'model'), 'prompt', $login);
    }

    /**
     * @param array<string, string|null> $files
     */
    private function toldOf(ReviewJobRequest $request, JobEnd $end, array $files): string
    {
        $runner = self::createStub(JobRunner::class);
        $written = array_filter($files, is_string(...));
        $runner->method('run')->willReturn(new JobResult($end, OutputFiles::of(array_map(fn (string $content): string => $this->filledIn($content, $request->model->provider, $end->exitCode), $written))));
        $job = new ReviewJob(new ReviewJobImages(['demo' => 'image']), $runner, new Filesystem(), new MockClock(), self::createStub(CodexAccountErrors::class), self::createStub(AccountCooldowns::class), self::SCRIPT, $this->folder.'/prompts', new ReviewProbes(new MessageBus()));

        try {
            (void) $job->run($request);
        } catch (ReviewJobFailure|UnreadableJobAnswer $failure) {
            $tokens = array_map(static fn (TokenUsageInterface $usage): string => ' '.$usage->getPromptTokens(), $failure->usage);

            return $failure->stage->value.': '.$failure->getMessage().implode('', $tokens);
        }

        return 'an answer';
    }
}
