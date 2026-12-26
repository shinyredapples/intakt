<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Infrastructure\ClaudeCodeJobEvents;
use Intakt\Core\Review\Infrastructure\ClaudeCodeWholeFileResults;
use Intakt\Core\Review\Infrastructure\CodexDiffRead;
use Intakt\Core\Review\Infrastructure\ReportedUsage;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobAnswer;
use Intakt\Core\Review\Infrastructure\UnreadableJobAnswer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;

#[CoversClass(ReviewJobAnswer::class)]
#[CoversClass(ClaudeCodeJobEvents::class)]
#[CoversClass(ClaudeCodeWholeFileResults::class)]
#[CoversClass(CodexDiffRead::class)]
#[CoversClass(ReportedUsage::class)]
#[CoversClass(UnreadableJobAnswer::class)]
#[UsesClass(ReviewJob::class)]
final class ReviewJobAnswerTest extends TestCase
{
    private const string CART = ReviewJob::CHECKOUT.'/src/Cart.php';

    private const string WHOLE_DIFF = "diff --git a/src/Cart.php b/src/Cart.php\n+added line\n";

    // Shared with the tests of the job and its reviewer, because all three must meet the CLI's report of the backend's answer to an access token it expired early.
    public const string EXPIRED = 'unexpected status 401 Unauthorized: {"error":{"message":"Provided authentication token is expired. Please try signing in again.","type":null,"code":"token_expired","param":null},"status":401}';

    public function testClaudeCodesResultIsTheAnswer(): void
    {
        $answer = ReviewJobAnswer::read(Provider::ClaudeCode, '{"type":"result","subtype":"success","is_error":false,"result":"looks fine","usage":{}}', strval(...));

        self::assertSame('looks fine', $answer->text);
    }

    public function testCodexsLastAgentMessageOfACompletedTurnIsTheAnswer(): void
    {
        $answer = ReviewJobAnswer::read(Provider::Codex, implode("\n", [
            '{"type":"thread.started","thread_id":"t"}',
            '{"type":"item.completed","item":{"id":"1","type":"agent_message","text":"first"}}',
            '{"type":"item.completed","item":{"id":"2","type":"reasoning","text":"thinking"}}',
            '{"type":"item.completed","item":{"id":"3","type":"agent_message","text":"last"}}',
            '{"type":"turn.completed","usage":{"input_tokens":1}}',
            '',
        ]), strval(...));

        self::assertSame('last', $answer->text);
    }

    #[DataProvider('failedAnswersWithUsage')]
    public function testAFailedAnswerKeepsTheUsageTheCliReported(string $output): void
    {
        try {
            ReviewJobAnswer::read(Provider::ClaudeCode, $output, strval(...));
            self::fail('A failed answer was taken as one.');
        } catch (UnreadableJobAnswer $failure) {
            self::assertSame([[100, 20]], array_map(static fn (TokenUsageInterface $part): array => [$part->getPromptTokens(), $part->getCompletionTokens()], $failure->usage));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failedAnswersWithUsage(): iterable
    {
        yield 'an empty result' => ['{"type":"result","is_error":false,"result":"","usage":{"input_tokens":100,"output_tokens":20}}'];
        yield 'an error' => ['{"type":"result","is_error":true,"result":"rate limited","usage":{"input_tokens":100,"output_tokens":20}}'];

        $message = '{"type":"assistant","message":{"id":"msg_1","usage":{"input_tokens":100,"output_tokens":20}}}'."\n";
        $error = static fn (string $usage): string => '{"type":"result","is_error":true,"result":"provider error","usage":'.$usage.'}';
        yield 'an error without counts after a message' => [$message.$error('{}')];
        yield 'an error with an invalid count after a message' => [$message.$error('{"input_tokens":-1}')];
        yield 'an error that counts nothing after a message' => [$message.$error('{"input_tokens":0,"output_tokens":0}')];
        yield 'a last line cut off after a message' => [$message.'{"type":"result"'];
        yield 'a message repeated without a valid count' => [$message.'{"type":"assistant","message":{"id":"msg_1","usage":{"output_tokens":null}}}'."\n".'{"type":"assistant","message":{"id":"msg_1"}}'."\n".$error('{}')];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableClaudeCodeAnswers(): iterable
    {
        yield 'no answer' => [''];
        yield 'not JSON' => ['looks fine'];
        yield 'a list' => ['["looks fine"]'];
        yield 'an error' => ['{"type":"result","is_error":true,"result":"rate limited"}'];
        yield 'no error flag' => ['{"type":"result","result":"looks fine"}'];
        yield 'another type' => ['{"type":"assistant","is_error":false,"result":"looks fine"}'];
        yield 'a result that is no text' => ['{"type":"result","is_error":false,"result":{"text":"looks fine"}}'];
        yield 'an empty result' => ['{"type":"result","is_error":false,"result":""}'];
    }

    #[DataProvider('unreadableClaudeCodeAnswers')]
    public function testAClaudeCodeAnswerThatIsNoSuccessfulResultIsRefused(string $output): void
    {
        $this->expectException(UnreadableJobAnswer::class);
        $this->expectExceptionMessageIsOrContains('The reviewer\'s CLI claude_code gave no answer the review job can read.');

        ReviewJobAnswer::read(Provider::ClaudeCode, $output, strval(...));
    }

    // The line beside the captured result is a diagnostic, which must hide no limit.
    public function testClaudeCodesCapturedResultAtItsPlansLimitShowsASpentPlan(): void
    {
        $captured = file_get_contents(__DIR__.'/fixtures/claude-code-spent-plan.jsonl');
        self::assertIsString($captured);

        self::assertTrue(ReviewJobAnswer::showsASpentClaudeCodePlan("not an event\n".$captured, strval(...)));
    }

    #[TestWith(['{"type":"result","is_error":true,"result":"You\'ve hit your 5-hour limit"}'], 'the text of the limit alone')]
    #[TestWith(['{"type":"result","is_error":true,"api_error_status":429,"api_error_type":"rate_limit_error","result":"no"}'], 'a rate limit without the value')]
    #[TestWith(['{"type":"result","is_error":true,"api_error":"overloaded","result":"no"}'], 'another API error')]
    #[TestWith(['{"type":"result","is_error":true,"api_error":["usage_limit_reached"],"result":"no"}'], 'an API error that is no text')]
    #[TestWith(['{"type":"result","is_error":false,"api_error":"usage_limit_reached","result":"fine"}'], 'a result that is no error')]
    #[TestWith(['{"type":"result","is_error":"true","api_error":"usage_limit_reached","result":"no"}'], 'an error flag that is no boolean')]
    #[TestWith(['{"type":"result","api_error":"usage_limit_reached","result":"no"}'], 'no error flag')]
    #[TestWith(['{"type":"assistant","is_error":true,"api_error":"usage_limit_reached"}'], 'another event')]
    #[TestWith(["{\"type\":\"result\",\"is_error\":true,\"api_error\":\"usage_limit_reached\"}\n{\"type\":\"result\",\"is_error\":true,\"result\":\"no\"}"], 'a limit before the last result')]
    #[TestWith([''], 'no event')]
    public function testAnyOtherClaudeCodeOutputShowsNoSpentPlan(string $output): void
    {
        self::assertFalse(ReviewJobAnswer::showsASpentClaudeCodePlan($output, strval(...)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableCodexAnswers(): iterable
    {
        $message = '{"type":"item.completed","item":{"type":"agent_message","text":"last"}}';
        $completed = '{"type":"turn.completed","usage":{}}';

        yield 'no answer' => [''];
        yield 'a turn that never completed' => [$message."\n"];
        yield 'a completed turn without a message' => [$completed."\n"];
        yield 'a line that is not JSON' => [$message."\nnoise\n".$completed."\n"];
        yield 'a line that is no object' => [$message."\n3\n".$completed."\n"];
        yield 'a message that is no text' => ['{"type":"item.completed","item":{"type":"agent_message","text":["last"]}}'."\n".$completed."\n"];
        yield 'an empty message' => ['{"type":"item.completed","item":{"type":"agent_message","text":""}}'."\n".$completed."\n"];
        yield 'a failed turn after the message' => [$message."\n".'{"type":"turn.failed","error":{"message":"gone"}}'."\n"];

        $started = '{"type":"turn.started"}';
        $earlier = $started."\n".'{"type":"item.completed","item":{"type":"agent_message","text":"earlier"}}'."\n".$completed."\n";

        yield 'a later failed turn holding the last message' => [$earlier.$started."\n".$message."\n".'{"type":"turn.failed","error":{"message":"stream interrupted"}}'."\n"];
        yield 'a later turn holding the last message that never ended' => [$earlier.$started."\n".$message."\n"];
        yield 'a later completed turn after the unfinished turn holding the last message' => [$started."\n".$message."\n".$started."\n".$completed."\n"];
    }

    public function testAFailedAnswerKeepsTheRawOutputAndTheRedactorOutOfItsTrace(): void
    {
        $plant = 'PLANT-review-login';
        $output = '{"type":"assistant","message":{"id":"m","usage":{"input_tokens":15,"output_tokens":5}}}'."\n".'{"type":"result","is_error":true,"result":"'.$plant.'","\u0050LANT-review-login":1}'."\n".'{"type":';

        $failure = null;
        $arguments = ini_set('zend.exception_ignore_args', '0');
        try {
            ReviewJobAnswer::read(Provider::ClaudeCode, $output, static fn (string $text): string => str_replace($plant, '[redacted]', $text));
        } catch (UnreadableJobAnswer $failure) {
        } finally {
            ini_set('zend.exception_ignore_args', (string) $arguments);
        }

        self::assertInstanceOf(UnreadableJobAnswer::class, $failure);
        self::assertSame(15, $failure->usage[0]->getPromptTokens());
        self::assertStringNotContainsString('LANT-review-login', print_r($failure->getTrace(), true));
    }

    public function testCodexsAnswerOfACompletedTurnStandsWhenALaterTurnWithoutAMessageFails(): void
    {
        $answer = ReviewJobAnswer::read(Provider::Codex, implode("\n", [
            '{"type":"turn.started"}',
            '{"type":"item.completed","item":{"type":"agent_message","text":"answer"}}',
            '{"type":"turn.completed","usage":{}}',
            '{"type":"turn.started"}',
            '{"type":"turn.failed","error":{"message":"gone"}}',
        ]), strval(...));

        self::assertSame('answer', $answer->text);
    }

    #[DataProvider('unreadableCodexAnswers')]
    public function testACodexAnswerThatIsNoCompletedTurnWithAMessageIsRefused(string $output): void
    {
        $this->expectException(UnreadableJobAnswer::class);
        $this->expectExceptionMessageIsOrContains('The reviewer\'s CLI codex gave no answer the review job can read.');

        ReviewJobAnswer::read(Provider::Codex, $output, strval(...));
    }

    public function testA401WhoseBodyCarriesTheTokenExpiredCodeIsAnExpiredToken(): void
    {
        self::assertTrue(ReviewJobAnswer::anExpiredCodexTokenAmong(['Reconnecting... 1/5', self::EXPIRED]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function errorsThatAreNoExpiredToken(): iterable
    {
        yield 'a 401 without the code' => ['unexpected status 401 Unauthorized: {"error":{"message":"Missing bearer authentication.","code":"invalid_api_key"}}'];
        yield 'the code under another status' => ['unexpected status 403 Forbidden: {"error":{"code":"token_expired"}}'];
        yield 'the code quoted in another message' => ['The reviewer said: unexpected status 401 Unauthorized: {"error":{"code":"token_expired"}}'];
        yield 'a refused refresh' => ['Your access token could not be refreshed because your refresh token has expired.'];
        yield 'the code as plain words' => ['unexpected status 401 Unauthorized: token_expired'];
        yield 'the code nested under another code' => ['unexpected status 401 Unauthorized: {"error":{"code":"invalid_api_key","details":{"code":"token_expired"}}}'];
        yield 'the code outside the error object' => ['unexpected status 401 Unauthorized: {"code":"token_expired","error":{"code":"invalid_api_key"}}'];
        yield 'a body that is no JSON' => ['unexpected status 401 Unauthorized: {"error":{"code":"token_expired"}'];
        yield 'words after the body' => ['unexpected status 401 Unauthorized: {"error":{"code":"token_expired"}} and more'];
    }

    #[DataProvider('errorsThatAreNoExpiredToken')]
    public function testAnErrorWithoutTheTokenExpiredCodeOfA401IsNoExpiredToken(string $error): void
    {
        self::assertFalse(ReviewJobAnswer::anExpiredCodexTokenAmong([$error]));
    }

    public function testAnAnswerOfAProviderWithoutAReviewerCliIsRefused(): void
    {
        $this->expectException(UnreadableJobAnswer::class);

        ReviewJobAnswer::read(Provider::Anthropic, '{"type":"result","is_error":false,"result":"looks fine"}', strval(...));
    }

    public function testAClaudeCodeStreamWithASuccessfulReadOfACheckoutFileShowsTheRead(): void
    {
        $answer = ReviewJobAnswer::read(Provider::ClaudeCode, $this->claudeStream(self::read('toolu_1', ReviewJob::CHECKOUT.'/src/Cart.php'), self::readResult('toolu_1', false)), strval(...));

        self::assertSame(['src/Cart.php'], $answer->readFiles);
        self::assertSame('looks fine', $answer->text);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function streamsWithoutARead(): iterable
    {
        yield 'no tool call' => [[]];
        yield 'a read that failed' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/src/Gone.php'), self::readResult('toolu_1', true)]];
        yield 'a read without a result' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/src/Cart.php')]];
        yield 'a read outside the checkout' => [[self::read('toolu_1', '/etc/hostname'), self::readResult('toolu_1', false)]];
        yield 'a read that steps out of the checkout' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/../etc/hostname'), self::readResult('toolu_1', false)]];
        yield 'a read whose error flag is no boolean' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/src/Cart.php'), ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'is_error' => 'true']]]]]];
        yield 'a read whose error flag is null' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/src/Cart.php'), ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'is_error' => null]]]]]];
        yield 'a read of git\'s metadata' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/.git/config'), self::readResult('toolu_1', false)]];
        yield 'a read of git\'s metadata in a dotted path' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/./.git/HEAD'), self::readResult('toolu_1', false)]];
        yield 'a result for another call' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/src/Cart.php'), self::readResult('toolu_2', false)]];
        yield 'a search only' => [[
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Grep', 'input' => ['pattern' => 'Cart', 'path' => ReviewJob::CHECKOUT]]]]],
            ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'src/Cart.php']]]],
        ]];
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    #[DataProvider('streamsWithoutARead')]
    public function testAClaudeCodeStreamWithoutASuccessfulReadOfACheckoutFileShowsNoRead(array $events): void
    {
        self::assertSame([], ReviewJobAnswer::read(Provider::ClaudeCode, $this->claudeStream(...$events), strval(...))->readFiles);
    }

    public function testAClaudeCodeReadWhoseResultShowsTheWholeFileUncutIsACompleteRead(): void
    {
        $answer = ReviewJobAnswer::read(Provider::ClaudeCode, $this->claudeStream(self::read('toolu_1', self::CART), self::wholeReadResult('toolu_1', self::file())), strval(...));

        self::assertSame(['src/Cart.php'], $answer->readFiles);
        self::assertSame(['src/Cart.php'], $answer->completelyReadFiles);
    }

    public function testAWholeReadOfAnEmptyFileIsACompleteRead(): void
    {
        $answer = ReviewJobAnswer::read(Provider::ClaudeCode, $this->claudeStream(self::read('toolu_1', self::CART), self::wholeReadResult('toolu_1', self::file(['content' => '', 'numLines' => 0, 'totalLines' => 0]))), strval(...));

        self::assertSame(['src/Cart.php'], $answer->completelyReadFiles);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function streamsWithAPartialRead(): iterable
    {
        $partial = static fn (array $file): array => [self::read('toolu_1', self::CART), self::wholeReadResult('toolu_1', $file)];

        yield 'a read that skips the start' => [$partial(self::file(['startLine' => 5, 'numLines' => 36]))];
        yield 'a read that stops before the end' => [$partial(self::file(['numLines' => 39]))];
        yield 'a read the CLI cut at its token cap' => [$partial(self::file(['truncatedByTokenCap' => true]))];
        yield 'a read whose cut flag is no boolean' => [$partial(self::file(['truncatedByTokenCap' => 'false']))];
        yield 'a read whose line counts are negative' => [$partial(self::file(['numLines' => -1, 'totalLines' => -1]))];
        yield 'a read whose line counts are text' => [$partial(self::file(['numLines' => '40', 'totalLines' => '40']))];
        yield 'a read whose start line is missing' => [$partial(array_diff_key(self::file(), ['startLine' => true]))];
        yield 'a read without its content' => [$partial(array_diff_key(self::file(), ['content' => true]))];
        yield 'a read of another file' => [$partial(self::file(['filePath' => ReviewJob::CHECKOUT.'/src/Other.php']))];
        yield 'a read of an image' => [[self::read('toolu_1', self::CART), [...self::readResult('toolu_1', false), 'tool_use_result' => ['type' => 'image', 'file' => self::file()]]]];
        yield 'a read without its structured result' => [[self::read('toolu_1', self::CART), self::readResult('toolu_1', false)]];
        yield 'a read whose structured result holds no file' => [[self::read('toolu_1', self::CART), [...self::readResult('toolu_1', false), 'tool_use_result' => ['type' => 'text']]]];
        yield 'a whole result in a message of several results' => [[
            self::read('toolu_1', self::CART),
            self::read('toolu_2', self::CART),
            ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'is_error' => false], ['type' => 'tool_result', 'tool_use_id' => 'toolu_2', 'is_error' => false]]], 'tool_use_result' => ['type' => 'text', 'file' => self::file()]],
        ]];
        yield 'a call answered twice' => [[self::read('toolu_1', self::CART), self::wholeReadResult('toolu_1', self::file()), self::readResult('toolu_1', false)]];
        yield 'a whole result beside a failed one of the same call' => [[self::read('toolu_1', self::CART), self::wholeReadResult('toolu_1', self::file()), self::readResult('toolu_1', true)]];
        yield 'several parts that add up to the whole file' => [[
            self::read('toolu_1', self::CART),
            self::wholeReadResult('toolu_1', self::file(['numLines' => 20])),
            self::read('toolu_2', self::CART),
            self::wholeReadResult('toolu_2', self::file(['startLine' => 21, 'numLines' => 20])),
        ]];
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    #[DataProvider('streamsWithAPartialRead')]
    public function testAClaudeCodeReadThatShowsNoWholeUncutFileIsOnlyAnOrdinaryRead(array $events): void
    {
        $answer = ReviewJobAnswer::read(Provider::ClaudeCode, $this->claudeStream(...$events), strval(...));

        self::assertContains('src/Cart.php', $answer->readFiles);
        self::assertSame([], $answer->completelyReadFiles);
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function streamsWithoutACompleteRead(): iterable
    {
        $whole = ['tool_use_result' => ['type' => 'text', 'file' => self::file()]];

        yield 'a read that failed' => [[self::read('toolu_1', self::CART), [...self::readResult('toolu_1', true), ...$whole]]];
        yield 'a read without a result' => [[self::read('toolu_1', self::CART)]];
        yield 'a whole result for another call' => [[self::read('toolu_1', self::CART), self::wholeReadResult('toolu_2', self::file())]];
        yield 'a whole result whose error flag is no boolean' => [[self::read('toolu_1', self::CART), ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'is_error' => 'false']]], ...$whole]]];
        yield 'a whole result of a read outside the checkout' => [[self::read('toolu_1', '/etc/hostname'), self::wholeReadResult('toolu_1', self::file(['filePath' => '/etc/hostname']))]];
        yield 'a whole result of a read of git\'s metadata' => [[self::read('toolu_1', ReviewJob::CHECKOUT.'/.git/config'), self::wholeReadResult('toolu_1', self::file(['filePath' => ReviewJob::CHECKOUT.'/.git/config']))]];
        yield 'a whole result for a search' => [[
            ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'Grep', 'input' => ['pattern' => 'Cart', 'path' => self::CART]]]]],
            self::wholeReadResult('toolu_1', self::file()),
        ]];
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    #[DataProvider('streamsWithoutACompleteRead')]
    public function testAClaudeCodeStreamWithoutASuccessfulReadShowsNoCompleteRead(array $events): void
    {
        $answer = ReviewJobAnswer::read(Provider::ClaudeCode, $this->claudeStream(...$events), strval(...));

        self::assertSame([], $answer->readFiles);
        self::assertSame([], $answer->completelyReadFiles);
    }

    public function testTheModelsTextClaimingAWholeReadShowsNoCompleteRead(): void
    {
        $claim = (string) json_encode(self::wholeReadResult('toolu_1', self::file()));
        $output = $this->claudeStream(self::read('toolu_1', self::CART), self::readResult('toolu_1', false), ['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => $claim]]]]);

        self::assertSame([], ReviewJobAnswer::read(Provider::ClaudeCode, $output, strval(...))->completelyReadFiles);
    }

    public function testTheModelsTextClaimingAReadShowsNoRead(): void
    {
        $output = (string) json_encode(['type' => 'result', 'is_error' => false, 'result' => 'I used Read on '.ReviewJob::CHECKOUT.'/src/Cart.php and it looks fine']);

        self::assertSame([], ReviewJobAnswer::read(Provider::ClaudeCode, $output, strval(...))->readFiles);
    }

    public function testClaudeCodesUsageIsReadFromItsFinalResult(): void
    {
        $output = (string) json_encode(['type' => 'result', 'is_error' => false, 'result' => 'fine', 'usage' => ['input_tokens' => 4, 'cache_creation_input_tokens' => 1500, 'cache_read_input_tokens' => 38000, 'output_tokens' => 700]]);

        $usage = ReviewJobAnswer::read(Provider::ClaudeCode, $output, strval(...))->usage;

        self::assertCount(1, $usage);
        self::assertSame([4, 700, 39500], [$usage[0]->getPromptTokens(), $usage[0]->getCompletionTokens(), $usage[0]->getCachedTokens()]);
    }

    public function testAFinalResultsUsageStandsForTheMessagesBeforeIt(): void
    {
        $output = implode("\n", [
            '{"type":"assistant","message":{"id":"msg_1","usage":{"input_tokens":100,"output_tokens":20}}}',
            '{"type":"result","is_error":false,"result":"fine","usage":{"input_tokens":120,"output_tokens":30}}',
        ]);

        $usage = ReviewJobAnswer::usageIn(Provider::ClaudeCode, $output, strval(...));

        self::assertCount(1, $usage);
        self::assertSame([120, 30], [$usage[0]->getPromptTokens(), $usage[0]->getCompletionTokens()]);
    }

    public function testOnlyTheLastLineMayBeCutOffWhereUsageIsRead(): void
    {
        $message = '{"type":"assistant","message":{"id":"msg_1","usage":{"input_tokens":100,"output_tokens":20}}}';

        self::assertCount(1, ReviewJobAnswer::usageIn(Provider::ClaudeCode, $message."\n".'{"type":"assis', strval(...)));
        self::assertSame([], ReviewJobAnswer::usageIn(Provider::ClaudeCode, '{"type":"assis'."\n".$message, strval(...)));
    }

    #[TestWith([Provider::ClaudeCode, '{"type":"assistant","message":{"id":"m","usage":{"input_tokens":100,"output_tokens":20}}}'])]
    #[TestWith([Provider::Codex, '{"type":"turn.completed","usage":{"input_tokens":100,"output_tokens":20}}'])]
    public function testOnlyALineWithoutItsLineEndIsACutOne(Provider $provider, string $event): void
    {
        foreach (['', "\n", "\r\n", "\n".'{"type":', "\n".$event."\n".'{"type":'] as $end) {
            self::assertNotSame([], ReviewJobAnswer::usageIn($provider, $event.$end, strval(...)), $end);
        }
        foreach (['{"type:'."\n", '{"type":'."\n", '{"type":'."\r\n", '{"type":'."\n\n", '{"type":'."\n  ", 'noise'."\n", '{"type":'."\n".'{"type":', '["list"]'."\n"] as $end) {
            self::assertSame([], ReviewJobAnswer::usageIn($provider, $event."\n".$end, strval(...)), $end);
        }
    }

    // Because PHP's trim() takes NUL and the vertical tab for blank too, and other readers the form feed, a byte order mark or a no-break space, but JSON allows none of them between values.
    #[TestWith([Provider::ClaudeCode, '{"type":"result","is_error":false,"result":"fine","usage":{"input_tokens":100,"output_tokens":20}}'])]
    #[TestWith([Provider::Codex, '{"type":"item.completed","item":{"type":"agent_message","text":"fine"}}'."\n".'{"type":"turn.completed","usage":{"input_tokens":100,"output_tokens":20}}'])]
    public function testOnlyTheWhitespaceOfJsonIsBlank(Provider $provider, string $events): void
    {
        foreach (["\0", "\v", "\f", "\u{FEFF}", "\u{A0}", "\xA0", "\u{2028}", "\u{85}", "\x1B", " \0\r"] as $bytes) {
            foreach ([$events."\n".$bytes."\n", $bytes."\n".$events."\n", $events.$bytes."\n", $bytes.$events."\n", $events."\n".$bytes."\n\n", $events."\n".$bytes."\n{\"type\":"] as $output) {
                self::assertSame([], ReviewJobAnswer::usageIn($provider, $output, strval(...)), rawurlencode($output));
                self::assertTrue($this->refuses($provider, $output), rawurlencode($output));
            }
            self::assertCount(1, ReviewJobAnswer::usageIn($provider, $events."\n".$bytes, strval(...)), rawurlencode($bytes));
            self::assertTrue($this->refuses($provider, $events."\n".$bytes), rawurlencode($bytes));
        }
        foreach (["\r", "\t", ' ', " \t\r"] as $blank) {
            foreach ([$events."\n".$blank."\n", $blank."\n".$events, $events.$blank, $events."\n".$blank] as $output) {
                self::assertCount(1, ReviewJobAnswer::read($provider, $output, strval(...))->usage, rawurlencode($output));
            }
        }
        self::assertTrue($this->refuses($provider, $events."\r".$events."\n"));
        self::assertSame([], ReviewJobAnswer::usageIn($provider, $events."\r".$events."\n", strval(...)));
    }

    #[TestWith([Provider::ClaudeCode, '{"type":"result","is_error":false,"result":"fine","usage":{"input_tokens":100,"output_tokens":20}}'])]
    #[TestWith([Provider::Codex, '{"type":"item.completed","item":{"type":"agent_message","text":"fine"}}'."\n".'{"type":"turn.completed","usage":{"input_tokens":100,"output_tokens":20}}'])]
    public function testALineThatNamesNoEventTypeIsNoEvent(Provider $provider, string $events): void
    {
        foreach (['{"note":"diagnostics"}', '{"type":null}', '{"type":""}', '{"type":1}', '{"type":["result"]}', '{}'] as $line) {
            foreach ([$events."\n".$line."\n", $line."\n".$events."\n"] as $output) {
                self::assertSame([], ReviewJobAnswer::usageIn($provider, $output, strval(...)), $output);
                self::assertTrue($this->refuses($provider, $output), $output);
            }
        }
    }

    public function testACutOffLastLineStillRefusesTheAnswer(): void
    {
        $this->expectException(UnreadableJobAnswer::class);

        ReviewJobAnswer::read(Provider::ClaudeCode, '{"type":"result","is_error":false,"result":"fine"}'."\n".'{"type":"assis', strval(...));
    }

    public function testAnEmptyUsageBlockCountsAsNoUsageReported(): void
    {
        self::assertSame([], ReviewJobAnswer::read(Provider::ClaudeCode, '{"type":"result","is_error":false,"result":"fine","usage":{}}', strval(...))->usage);
    }

    /**
     * @return iterable<string, array{Provider, string}>
     */
    public static function invalidUsage(): iterable
    {
        $claudeCode = static fn (string $usage): string => '{"type":"result","is_error":false,"result":"fine","usage":'.$usage.'}';
        $codex = static fn (string $usage): string => '{"type":"item.completed","item":{"type":"agent_message","text":"fine"}}'."\n".'{"type":"turn.completed","usage":'.$usage.'}';

        yield 'a negative count of Claude Code' => [Provider::ClaudeCode, $claudeCode('{"input_tokens":-1,"output_tokens":2}')];
        yield 'a count of Claude Code that is no number' => [Provider::ClaudeCode, $claudeCode('{"input_tokens":[]}')];
        yield 'a cache count of Claude Code that is a fraction' => [Provider::ClaudeCode, $claudeCode('{"input_tokens":1,"cache_read_input_tokens":1.5}')];
        yield 'a count of Claude Code that is null' => [Provider::ClaudeCode, $claudeCode('{"input_tokens":null,"output_tokens":2}')];
        yield 'a negative cached count of Codex' => [Provider::Codex, $codex('{"input_tokens":1,"cached_input_tokens":-5,"output_tokens":2}')];
        yield 'a count of Codex that is null' => [Provider::Codex, $codex('{"input_tokens":null,"output_tokens":2}')];
        yield 'a count of Codex that is text' => [Provider::Codex, $codex('{"input_tokens":"12"}')];
    }

    #[DataProvider('invalidUsage')]
    public function testAUsageWithACountThatIsNoWholeNumberOfZeroOrMoreCountsAsNoUsageReported(Provider $provider, string $output): void
    {
        self::assertSame([], ReviewJobAnswer::read($provider, $output, strval(...))->usage);
    }

    #[TestWith([Provider::ClaudeCode, '{"type":"result","is_error":true,"usage":%s}'])]
    #[TestWith([Provider::ClaudeCode, '{"type":"assistant","message":{"id":"m","usage":%s}}'])]
    #[TestWith([Provider::Codex, '{"type":"turn.completed","usage":%s}'])]
    public function testCountsThatAddUpToMoreThanAnIntegerHoldsCountAsNoUsageReported(Provider $provider, string $event): void
    {
        $counts = ['input_tokens', 'output_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens', 'cached_input_tokens'];
        $usageOf = static fn (array $usage): array => ReviewJobAnswer::usageIn($provider, sprintf($event, (string) json_encode($usage))."\n", strval(...));

        self::assertSame([], $usageOf(array_fill_keys($counts, PHP_INT_MAX)));
        foreach ($counts as $first) {
            foreach (array_diff($counts, [$first]) as $second) {
                self::assertSame([], $usageOf(['input_tokens' => 0, $first => PHP_INT_MAX, $second => 1]), $first.' and '.$second);
                self::assertCount(1, $usageOf(['input_tokens' => 0, $first => PHP_INT_MAX - 1, $second => 1]), $first.' and '.$second);
            }
        }
    }

    public function testEveryCompletedCodexTurnHandsOnItsUsageAndNoRead(): void
    {
        $output = implode("\n", [
            '{"type":"turn.started"}',
            '{"type":"item.completed","item":{"type":"agent_message","text":"first"}}',
            '{"type":"turn.completed","usage":{"input_tokens":1200,"cached_input_tokens":800,"output_tokens":50}}',
            '{"type":"turn.started"}',
            '{"type":"item.completed","item":{"type":"agent_message","text":"answer"}}',
            '{"type":"turn.completed","usage":{"input_tokens":1300,"cached_input_tokens":0,"output_tokens":60}}',
        ])."\n";

        $answer = ReviewJobAnswer::read(Provider::Codex, $output, strval(...));

        self::assertSame([[1200, 50, 800], [1300, 60, 0]], array_map(static fn ($usage): array => [$usage->getPromptTokens(), $usage->getCompletionTokens(), $usage->getCachedTokens()], $answer->usage));
        self::assertSame([], $answer->readFiles);
        self::assertSame([], $answer->completelyReadFiles);
    }

    public function testACompletedCallOfTheDiffReaderShowsAWholeReadOfTheTextItReturned(): void
    {
        $answer = ReviewJobAnswer::read(Provider::Codex, $this->codexStream(self::diffRead()), strval(...));

        self::assertTrue($answer->showsAWholeDiffRead(self::WHOLE_DIFF));
        self::assertSame([], $answer->readFiles);
        self::assertSame([], $answer->completelyReadFiles);
    }

    public function testADiffReaderResultCutShortShowsNoWholeReadOfTheDiff(): void
    {
        $answer = ReviewJobAnswer::read(Provider::Codex, $this->codexStream(self::diffRead(['result' => ['content' => [['type' => 'text', 'text' => substr(self::WHOLE_DIFF, 0, 20)]]]])), strval(...));

        self::assertFalse($answer->showsAWholeDiffRead(self::WHOLE_DIFF));
    }

    // Compared before redaction, because the diff is the change's own text and a redacted copy is no longer the file Intakt placed.
    public function testTheDiffReadIsComparedWithTheTextTheReaderReturnedBeforeRedaction(): void
    {
        $answer = ReviewJobAnswer::read(Provider::Codex, $this->codexStream(self::diffRead()), static fn (string $text): string => str_replace('added', '[redacted]', $text));

        self::assertTrue($answer->showsAWholeDiffRead(self::WHOLE_DIFF));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function eventsWithoutAWholeDiffRead(): iterable
    {
        yield 'a call that only started' => [self::diffRead(['status' => 'in_progress'], 'item.started')];
        yield 'a call still in progress' => [self::diffRead(['status' => 'in_progress'])];
        yield 'a failed call' => [self::diffRead(['status' => 'failed', 'result' => null, 'error' => ['message' => 'refused']])];
        yield 'a completed call that reports an error' => [self::diffRead(['error' => ['message' => 'refused']])];
        yield 'another server' => [self::diffRead(['server' => 'other'])];
        yield 'another tool' => [self::diffRead(['tool' => 'read_file'])];
        yield 'a result in two blocks' => [self::diffRead(['result' => ['content' => [['type' => 'text', 'text' => substr(self::WHOLE_DIFF, 0, 20)], ['type' => 'text', 'text' => substr(self::WHOLE_DIFF, 20)]]]])];
        yield 'a block that is no text' => [self::diffRead(['result' => ['content' => [['type' => 'image', 'text' => self::WHOLE_DIFF]]]])];
        yield 'a result without content' => [self::diffRead(['result' => ['text' => self::WHOLE_DIFF]])];
        yield 'a model message claiming the read' => [['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => self::WHOLE_DIFF]]];
        yield 'a result marked as an error' => [self::diffRead(['result' => ['content' => [['type' => 'text', 'text' => self::WHOLE_DIFF]], 'isError' => true]])];
        yield 'a result marked as an error in snake case' => [self::diffRead(['result' => ['content' => [['type' => 'text', 'text' => self::WHOLE_DIFF]], 'is_error' => true]])];
    }

    public function testADiffReadLoggedAfterTheAnsweringMessageShowsNoWholeReadOfTheDiff(): void
    {
        $output = implode("\n", array_map(static fn (array $event): string => (string) json_encode($event), [
            ['type' => 'turn.started'],
            ['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => 'looks fine']],
            self::diffRead(),
            ['type' => 'turn.completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        ]))."\n";

        $answer = ReviewJobAnswer::read(Provider::Codex, $output, strval(...));

        self::assertSame('looks fine', $answer->text);
        self::assertFalse($answer->showsAWholeDiffRead(self::WHOLE_DIFF));
    }

    public function testADiffReadInAnEarlierTurnThanTheAnsweringMessageShowsAWholeReadOfTheDiff(): void
    {
        $output = implode("\n", array_map(static fn (array $event): string => (string) json_encode($event), [
            ['type' => 'turn.started'],
            self::diffRead(),
            ['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => 'reading']],
            ['type' => 'turn.completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
            ['type' => 'turn.started'],
            ['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => 'looks fine']],
            ['type' => 'turn.completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]],
        ]))."\n";

        $answer = ReviewJobAnswer::read(Provider::Codex, $output, strval(...));

        self::assertSame('looks fine', $answer->text);
        self::assertTrue($answer->showsAWholeDiffRead(self::WHOLE_DIFF));
    }

    /**
     * @param array<string, mixed> $event
     */
    #[DataProvider('eventsWithoutAWholeDiffRead')]
    public function testACodexEventThatIsNoCompletedWholeDiffReaderResultShowsNoWholeReadOfTheDiff(array $event): void
    {
        $answer = ReviewJobAnswer::read(Provider::Codex, $this->codexStream($event), strval(...));

        self::assertFalse($answer->showsAWholeDiffRead(self::WHOLE_DIFF));
    }

    public function testAClaudeCodeStreamShowsNoWholeReadOfTheDiffThroughTheReader(): void
    {
        $answer = ReviewJobAnswer::read(Provider::ClaudeCode, $this->claudeStream(self::diffRead()), strval(...));

        self::assertFalse($answer->showsAWholeDiffRead(self::WHOLE_DIFF));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function diffRead(array $overrides = [], string $type = 'item.completed'): array
    {
        $item = ['id' => 'item_0', 'type' => 'mcp_tool_call', 'server' => 'intakt_diff', 'tool' => 'read_diff', 'arguments' => [], 'result' => ['content' => [['type' => 'text', 'text' => self::WHOLE_DIFF]]], 'error' => null, 'status' => 'completed'];

        return ['type' => $type, 'item' => [...$item, ...$overrides]];
    }

    /**
     * @param array<string, mixed> ...$events
     */
    private function codexStream(array ...$events): string
    {
        $answer = [['type' => 'item.completed', 'item' => ['type' => 'agent_message', 'text' => 'looks fine']], ['type' => 'turn.completed', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];

        return implode("\n", array_map(static fn (array $event): string => (string) json_encode($event), [['type' => 'turn.started'], ...array_values($events), ...$answer]))."\n";
    }

    /**
     * @return array<string, mixed>
     */
    private static function read(string $id, string $path): array
    {
        return ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'id' => $id, 'name' => 'Read', 'input' => ['file_path' => $path]]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function readResult(string $id, bool $error): array
    {
        return ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $error ? 'File does not exist.' : "1\t<?php", 'is_error' => $error]]]];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function file(array $overrides = []): array
    {
        return [...['filePath' => self::CART, 'content' => "<?php\n", 'numLines' => 40, 'startLine' => 1, 'totalLines' => 40], ...$overrides];
    }

    // As the pinned CLI writes it, because its `tool_use_result` sits on the user event beside the call's tool_result, not inside it.
    /**
     * @param array<mixed> $file
     *
     * @return array<string, mixed>
     */
    private static function wholeReadResult(string $id, array $file): array
    {
        return [...self::readResult($id, false), 'tool_use_result' => ['type' => 'text', 'file' => $file]];
    }

    /**
     * @param array<string, mixed> ...$events
     */
    private function claudeStream(array ...$events): string
    {
        $result = ['type' => 'result', 'is_error' => false, 'result' => 'looks fine'];

        return implode("\n", array_map(static fn (array $event): string => (string) json_encode($event), [...array_values($events), $result]))."\n";
    }

    private function refuses(Provider $provider, string $output): bool
    {
        try {
            ReviewJobAnswer::read($provider, $output, strval(...));
        } catch (UnreadableJobAnswer) {
            return true;
        }

        return false;
    }
}
