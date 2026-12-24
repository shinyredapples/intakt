<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\ClaudeCodeErrorReason;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewTools;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierRequest;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\AccountStreamFailures;
use Intakt\Core\Ai\Infrastructure\ClaudeCodePlatformFactory;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\ConfinedClaudeCodeClient;
use Intakt\Core\Ai\Infrastructure\FinishedProcessResult;
use Intakt\Core\Ai\Infrastructure\IsolatedClaudeCodeCli;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\ProjectModelCatalog;
use Intakt\Core\Ai\Infrastructure\RemovedAfterRun;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\NoReviewServerAccess;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Infrastructure\FencedToolbox;
use Intakt\Core\Review\Infrastructure\IssuedReviewServerAccesses;
use Intakt\Core\Review\Infrastructure\LiveProgress;
use Intakt\Core\Review\Infrastructure\MalformedToolCalls;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use Intakt\Core\Review\Infrastructure\ReviewerRuns;
use Intakt\Core\Review\Infrastructure\ReviewerStopping;
use Intakt\Core\Review\Infrastructure\ReviewerToolboxFactory;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\Infrastructure\StreamingFallbacks;
use Intakt\Core\Review\Infrastructure\StrictVerdictConverter;
use Intakt\Core\Review\Infrastructure\StrictVerdictListener;
use Intakt\Core\Review\Infrastructure\VerdictStepAgent;
use Intakt\Core\Review\Infrastructure\VerdictStepPrompt;
use Intakt\Core\Review\UseCase\ServeReviewTools\ReviewCredential;
use Intakt\Kernel;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\TierRoutedPlatform;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageReservation;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Core\Ai\Infrastructure\NoCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\Bridge\ClaudeCode\ClaudeCode;
use Symfony\AI\Platform\Bridge\ClaudeCode\RawProcessResult;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\InvalidArgumentException;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\StructuredOutput\PlatformSubscriber;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Process\Process;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;
use Symfony\Component\Uid\UuidV7;
use Throwable;

#[CoversClass(ConfinedClaudeCodeClient::class)]
#[CoversClass(FinishedProcessResult::class)]
#[CoversClass(ClaudeCodePlatformFactory::class)]
#[CoversClass(SymfonyAiVendor::class)]
#[CoversClass(AccountPlatform::class)]
#[UsesClass(AccountFailoverPlatform::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(AccountStreamFailures::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(TypedRejectionConverter::class)]
#[UsesClass(Account::class)]
#[UsesClass(ClaudeCodeErrorReason::class)]
#[UsesClass(Redaction::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(ReviewServerAccess::class)]
#[UsesClass(IssuedReviewServerAccesses::class)]
#[UsesClass(ReviewCredential::class)]
#[UsesClass(NoReviewServerAccess::class)]
#[UsesClass(IsolatedClaudeCodeCli::class)]
#[UsesClass(RemovedAfterRun::class)]
#[UsesClass(UsageLedger::class)]
#[UsesClass(UsageReservation::class)]
#[UsesClass(ProjectModelCatalog::class)]
#[UsesClass(Provider::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(TierPlatform::class)]
#[UsesClass(TierRequest::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(Tier::class)]
#[UsesClass(VerdictParser::class)]
#[UsesClass(VerdictUnreadable::class)]
#[UsesClass(Finding::class)]
#[UsesClass(Evidence::class)]
#[UsesClass(StrictVerdictListener::class)]
#[UsesClass(StrictVerdictConverter::class)]
#[UsesClass(ReviewerAgent::class)]
#[UsesClass(ReviewerRuns::class)]
#[UsesClass(ReviewerPrompt::class)]
#[UsesClass(ReviewerToolboxFactory::class)]
#[UsesClass(Fence::class)]
#[UsesClass(ReviewRequest::class)]
#[UsesClass(ReviewerConversation::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ChangeUnderReview::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(TierRoutedPlatform::class)]
#[UsesClass(FencedToolbox::class)]
#[UsesClass(MalformedToolCalls::class)]
#[UsesClass(VendorAccountLimit::class)]
#[UsesClass(Kernel::class)]
final class ClaudeCodeReviewerTest extends KernelTestCase
{
    private const string NOW = '2026-10-27 12:00:00.000 UTC';

    // Records what the bridge really starts, because the acceptance is about the CLI's arguments and not the options Intakt hands the bridge.
    private const string SCRIPTED_CLI = <<<'PHP_WRAP'
    #!/usr/bin/env php
    <?php
    $at = array_search('--mcp-config', $argv, true);
    file_put_contents(%s, json_encode(['arguments' => array_slice($argv, 1), 'file' => $argv[$at + 1], 'configuration' => file_get_contents($argv[$at + 1])]));
    readfile(%s);

    PHP_WRAP;

    // Reads the login from its own environment, because a provider's error can only echo the one the CLI was started with.
    private const string ECHOING_CLI = <<<'SH_WRAP'
    #!/bin/sh
    printf '{"type":"result","subtype":"success","is_error":true,"result":"API Error: 401 %s was refused"}\n' "$CLAUDE_CODE_OAUTH_TOKEN"
    exit 1

    SH_WRAP;

    private const string LOGIN_VARIABLE = 'CLAUDE_CODE_OAUTH_TOKEN';

    private const string LOGIN = 'PLANT-login-token';

    private ?LoggerInterface $logger = null;

    public function testACompleteRecordedStreamYieldsATypedVerdict(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('complete'))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Changes, $verdict->verdict);
        self::assertEquals([new ResolvedFinding('F1'), new ResolvedFinding('F2')], $verdict->resolved);
    }

    public function testACompleteRecordedStreamSettlesItsUsageOnce(): void
    {
        $ledger = new InMemoryLedger();

        $this->vendor(RecordedClaudeCodeCli::replaying('complete'), $ledger)->review('alpha', Tier::Strong, $this->request());

        self::assertSame(['started', 'settled'], array_column($ledger->payloads(), 'phase'));
        /** @var list<array<string, int>> $usages */
        $usages = $ledger->payloads()[1]['usages'];
        self::assertSame([120, 40], [$usages[0]['prompt'], $usages[0]['completion']]);
    }

    public function testProseAroundOneFencedJsonBlockYieldsTheTypedVerdict(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('fenced'))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Changes, $verdict->verdict);
        self::assertEquals([new ResolvedFinding('F1'), new ResolvedFinding('F2')], $verdict->resolved);
    }

    #[DataProvider('unreadableAnswers')]
    public function testAnAnswerWithoutExactlyOneVerdictBlockIsRefusedAsUnreadable(string $recording): void
    {
        $vendor = $this->vendor(RecordedClaudeCodeCli::replaying($recording));

        $this->expectException(VerdictUnreadable::class);

        $vendor->review('alpha', Tier::Strong, $this->request());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableAnswers(): iterable
    {
        yield 'no block' => ['prose-only'];
        yield 'two blocks' => ['two-blocks'];
        yield 'a block that is not a verdict' => ['not-a-verdict'];
        yield 'a structured output that is not a verdict, beside a result that is' => ['structured-not-a-verdict'];
    }

    public function testAnAnswerHeldToTheSchemaIsReadFromTheStructuredOutputRatherThanTheResultText(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('structured'))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Changes, $verdict->verdict);
        self::assertEquals([new ResolvedFinding('F1'), new ResolvedFinding('F2')], $verdict->resolved);
        self::assertSame('F3', $verdict->findings[0]->id);
    }

    public function testAnEmptyStructuredOutputLeavesTheResultTextToBeRead(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('structured-null'))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Changes, $verdict->verdict);
        self::assertEquals([new ResolvedFinding('F1'), new ResolvedFinding('F2')], $verdict->resolved);
    }

    public function testAResponseFormatWithoutASchemaIsRefusedBeforeTheCliStarts(): void
    {
        $cli = RecordedClaudeCodeCli::replaying('complete');

        try {
            new ConfinedClaudeCodeClient($cli, $this->redactor())->request(new ClaudeCode('sonnet'), 'Review.', [PlatformSubscriber::RESPONSE_FORMAT => ['type' => 'json_schema', 'json_schema' => ['name' => 'Verdict']]]);
            self::fail('A response format without a schema started the CLI.');
        } catch (InvalidArgumentException $refused) {
            self::assertStringContainsString('no JSON schema', $refused->getMessage());
        }

        self::assertSame([], $cli->options);
    }

    #[DataProvider('unreadableAnswers')]
    public function testAnAnswerIntaktCouldNotReadLeavesTheAccountUsable(string $recording): void
    {
        $logger = new BufferingLogger();
        $cooldowns = new AccountCooldownWindows(new ReadingsInMemory(new MockClock(self::NOW)), new ArrayAdapter(), new LockFactory(new InMemoryStore()), new MockClock(self::NOW), new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::ClaudeCode->value => [Account::DEFAULT]]);
        $accounts = new AccountFailoverPlatform(Provider::ClaudeCode, [Account::DEFAULT => $this->claudeCodePlatform(RecordedClaudeCodeCli::replaying($recording))], $cooldowns, new MockClock(self::NOW), $logger, new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory());

        try {
            $this->vendorOn($accounts)->review('alpha', Tier::Strong, $this->request());
            self::fail('An answer without exactly one verdict block gave a verdict.');
        } catch (VerdictUnreadable) {
        }

        self::assertFalse($cooldowns->isCoolingDown(new Account(Provider::ClaudeCode, Account::DEFAULT)));
        self::assertNotContains('Account {account} failed.', array_column($logger->cleanLogs(), 1));
    }

    public function testTheCliGetsNoToolsNoProjectSettingsAndTheVerdictSchema(): void
    {
        $cli = RecordedClaudeCodeCli::replaying('complete');

        $this->vendor($cli)->review('alpha', Tier::Strong, $this->requestWithoutRound());

        self::assertSame(['tools', 'setting_sources', 'strict_mcp_config', 'no_session_persistence', 'append_system_prompt', 'json_schema'], array_keys($cli->options));
        self::assertSame([[], '', true, true], [$cli->options['tools'], $cli->options['setting_sources'], $cli->options['strict_mcp_config'], $cli->options['no_session_persistence']]);
        self::assertSame($this->verdictSchema(), $cli->options['json_schema']);
    }

    public function testAReviewThatStoresItsSessionStartsTheCliUnderTheIdItStored(): void
    {
        $cli = RecordedClaudeCodeCli::replaying('complete');
        $recorded = [];

        $this->vendor($cli)->review('alpha', Tier::Strong, $this->requestIn(AgentSession::startedInto(static function (string $id) use (&$recorded): void {
            $recorded[] = $id;
        })));

        self::assertSame($recorded, [$cli->options['session_id'] ?? null]);
        self::assertArrayNotHasKey('no_session_persistence', $cli->options);
    }

    public function testAResumedReviewAsksTheCliToResumeItsStoredSession(): void
    {
        $cli = RecordedClaudeCodeCli::replaying('complete');

        $this->vendor($cli)->review('alpha', Tier::Strong, $this->requestIn(AgentSession::resuming('session-1', 'claude_code.default', static function (): void {})));

        self::assertSame('session-1', $cli->options['resume'] ?? null);
        self::assertArrayNotHasKey('session_id', $cli->options);
    }

    // The reads of the cut-off call were never seen, so the continue prompt asks for the files again and only a read in the resumed call counts.
    public function testAResumedApprovalCountsWhenTheResumedCallReadTheChangeAgain(): void
    {
        $review = $this->vendor(RecordedClaudeCodeCli::replaying('review-server-read'))->review('alpha', Tier::Strong, $this->requestIn($this->resumed()));

        self::assertTrue($review->verdict->mayCountAsApproval());
    }

    public function testAResumedApprovalWithoutAReadInTheResumedCallIsAnUnreadApproval(): void
    {
        $review = $this->vendor(RecordedClaudeCodeCli::replaying('review-server-connected-unread'))->review('alpha', Tier::Strong, $this->requestIn($this->resumed()));

        self::assertFalse($review->verdict->mayCountAsApproval());
    }

    public function testTheVerdictSchemaIsNoLongerAppendedToTheSystemPrompt(): void
    {
        $cli = RecordedClaudeCodeCli::replaying('complete');

        $this->vendor($cli)->review('alpha', Tier::Strong, $this->request());

        self::assertStringNotContainsString('JSON schema', $this->stringOption($cli, 'append_system_prompt'));
    }

    public function testTheScriptedCliIsStartedWithOnlyTheReviewServerItsReadOnlyToolsAndEveryBuiltInDenied(): void
    {
        $run = $this->scriptedRun();

        // Left out because the prompts are long texts that their own tests check.
        $arguments = $run['arguments'];
        foreach (['--system-prompt', '--append-system-prompt'] as $prompt) {
            $at = array_search($prompt, $arguments, true);
            self::assertIsInt($at);
            array_splice($arguments, $at, 2);
        }
        self::assertSame([
            '--output-format', 'stream-json', '--verbose', '--include-partial-messages',
            '--tools', '', '--setting-sources', '', '--strict-mcp-config', '--no-session-persistence',
            '--allowedTools', 'mcp__intakt-review__read_file', '--allowedTools', 'mcp__intakt-review__list_directory', '--allowedTools', 'mcp__intakt-review__search_files',
            '--disallowed-tools', 'Bash', '--disallowed-tools', 'Read', '--disallowed-tools', 'Edit', '--disallowed-tools', 'MultiEdit', '--disallowed-tools', 'Write', '--disallowed-tools', 'NotebookEdit', '--disallowed-tools', 'Glob', '--disallowed-tools', 'Grep', '--disallowed-tools', 'LS', '--disallowed-tools', 'WebFetch', '--disallowed-tools', 'WebSearch', '--disallowed-tools', 'Task', '--disallowed-tools', 'TodoWrite',
            '--json-schema', $this->verdictSchema(),
            '--mcp-config', $run['file'], '--model', 'sonnet', '-p', array_last($arguments),
        ], $arguments);
    }

    public function testTheScriptedCliReadsOnlyTheRoundsReviewServerAndItsBearerFromItsConfigurationFile(): void
    {
        $run = $this->scriptedRun();

        self::assertSame(['mcpServers' => ['intakt-review' => ['type' => 'http', 'url' => 'http://localhost:7780/mcp/review', 'headers' => ['Authorization' => 'Bearer round-credential']]]], json_decode($run['configuration'], true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTheRoundsBearerIsNeverOnTheScriptedCliCommandLine(): void
    {
        $run = $this->scriptedRun();

        self::assertStringNotContainsString('round-credential', implode(' ', $run['arguments']));
    }

    public function testTheCliIsToldItsToolsAreAvailableWhenItIsGivenTheReviewServer(): void
    {
        $cli = RecordedClaudeCodeCli::replaying('complete');

        $this->vendor($cli, servers: $this->servers())->review('alpha', Tier::Strong, $this->request());

        self::assertStringNotContainsString('no tool is available', $this->stringOption($cli, 'append_system_prompt'));
        self::assertSame($this->verdictSchema(), $cli->options['json_schema']);
    }

    public function testAnApprovalFromACliThatReadThroughTheReviewServerCounts(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('review-server-read'), servers: $this->servers())->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Approve, $verdict->verdict);
    }

    // The review server serves the files of the checkout, so its confirmed read is the same proof a job's read of a file is.
    public function testAnApprovalFromACliThatReadThroughTheReviewServerCarriesTheReadOfTheCheckoutAsItsProof(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('review-server-read'), servers: $this->servers())->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(ApprovalProof::CheckoutRead, $verdict->proof());
    }

    #[DataProvider('unreadRecordings')]
    public function testAnApprovalFromACliGivenTheReviewServerWithoutAnAnsweredReadThroughItIsRefused(string $recording): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying($recording), servers: $this->servers())->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertSame(Verdict::UNREAD_APPROVAL, $verdict->findings[0]->id);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadRecordings(): iterable
    {
        yield 'only a refused built-in tool' => ['tool-use'];
        yield 'a read the server answered with an error' => ['review-server-read-failed'];
        yield 'a read without its result' => ['review-server-read-unanswered'];
        yield 'a read through another server' => ['other-server-read'];
        yield 'a read embedded in the answer text' => ['review-server-read-in-text'];
        yield 'a read from a stream that never reports the server connected' => ['review-server-read-without-status'];
    }

    public function testAnApprovalFromACliWhoseReviewServerConnectedButReadNothingIsRefused(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('review-server-connected-unread'), servers: $this->servers())->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertSame(Verdict::UNREAD_APPROVAL, $verdict->findings[0]->id);
    }

    public function testAnApprovalFromACliWhoseReviewServerNeverConnectedIsRefused(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('review-server-not-connected'), servers: $this->servers())->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertSame(Verdict::UNREAD_APPROVAL, $verdict->findings[0]->id);
    }

    public function testAnApprovalFromACliStartedWithoutTheReviewServerForWantOfARoundIsStillRefused(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('tool-use'), servers: $this->servers())->review('alpha', Tier::Strong, $this->requestWithoutRound())->verdict;

        self::assertSame(Verdict::UNREAD_APPROVAL, $verdict->findings[0]->id);
    }

    public function testAReviewWhoseServerAccessCannotBeIssuedIsBlockedForWantOfToolsWithoutStartingTheCli(): void
    {
        $cli = RecordedClaudeCodeCli::replaying('complete');

        $verdict = $this->vendor($cli, servers: $this->unsignedServers())->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Verdict::NO_TOOLS, $verdict->findings[0]->id);
        self::assertSame([], $cli->options);
    }

    public function testAReviewWhoseServerAccessCannotBeIssuedSettlesItsReservationWithNoUsage(): void
    {
        $ledger = new InMemoryLedger();

        $this->vendor(RecordedClaudeCodeCli::replaying('complete'), $ledger, $this->unsignedServers())->review('alpha', Tier::Strong, $this->request());

        self::assertSame(['started', 'settled'], array_column($ledger->payloads(), 'phase'));
        self::assertSame([], $ledger->payloads()[1]['usages']);
    }

    public function testAStreamInWhichTheCliUsedOneOfItsOwnToolsStillYieldsItsVerdict(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('tool-use'))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Verdict::UNREAD_APPROVAL, $verdict->findings[0]->id);
    }

    public function testTheSubscriptionReviewerCannotApproveAChangeItNeverRead(): void
    {
        $cli = RecordedClaudeCodeCli::replaying('tool-use');

        $verdict = $this->vendor($cli)->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertStringContainsString('without reading the change through the review tools', $verdict->findings[0]->text);
        self::assertCount(2, $cli->payloads);
    }

    public function testAnInProcessReviewerThatApprovesUnreadIsAskedOnceMoreAndItsReadApprovalCounts(): void
    {
        $cli = RecordedClaudeCodeCli::replayingInTurn('review-server-connected-unread', 'review-server-read');
        $ledger = new InMemoryLedger();

        $verdict = $this->vendor($cli, $ledger)->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame([Decision::Approve, ApprovalProof::CheckoutRead], [$verdict->verdict, $verdict->proof()]);
        self::assertSame(['started', 'settled', 'started', 'settled'], array_column($ledger->payloads(), 'phase'));
    }

    public function testAnInProcessReviewerThatApprovesUnreadTwiceIsBlockedAfterASecondCallToldToReadFirst(): void
    {
        $cli = RecordedClaudeCodeCli::replayingInTurn('review-server-connected-unread', 'review-server-connected-unread');

        $verdict = $this->vendor($cli)->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame([Decision::Blocked, Verdict::UNREAD_APPROVAL], [$verdict->verdict, $verdict->findings[0]->id]);
        self::assertCount(2, $cli->payloads);
        self::assertSame([false, true], array_map(static fn (array|string $payload): bool => str_contains(json_encode($payload, JSON_THROW_ON_ERROR), 'Intakt refused that approval'), $cli->payloads));
    }

    public function testACliThatExitsMidStreamEndsTheReviewerAsBlocked(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::exitingAfter('truncated', 143))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertStringContainsString('exit code 143', $verdict->findings[0]->text);
    }

    public function testACliKilledMidStreamEndsTheReviewerAsBlocked(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::killedAfter('truncated'))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertStringContainsString('stopped by signal 15', $verdict->findings[0]->text);
    }

    public function testACliThatTimesOutMidStreamEndsTheReviewerAsBlocked(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::stalledAfter('truncated'))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertStringContainsString('the CLI timed out', $verdict->findings[0]->text);
    }

    public function testACliThatFailsWithItsFinalResultIsAFailureAndNotABlockedReview(): void
    {
        try {
            $this->vendor(RecordedClaudeCodeCli::exitingAfter('failed', 1))->review('alpha', Tier::Strong, $this->request());
        } catch (RuntimeException $failure) {
            self::assertNotInstanceOf(IncompleteStreamException::class, $failure);
            self::assertStringContainsString('Not logged in', $failure->getMessage());

            return;
        }

        self::fail('A failed CLI run gave a verdict.');
    }

    public function testAFailureTheCliCallsASuccessNamesTheReasonInItsResultText(): void
    {
        try {
            $this->vendor(RecordedClaudeCodeCli::exitingAfter('failed-as-success', 1))->review('alpha', Tier::Strong, $this->request());
            self::fail('A failed CLI run gave a verdict.');
        } catch (RuntimeException $failure) {
            self::assertNotInstanceOf(IncompleteStreamException::class, $failure);
            self::assertSame('Claude Code CLI process failed: "Not logged in · Please run /login"', $failure->getMessage());
            self::assertSame('Claude Code CLI process failed: "success"', $failure->getPrevious()?->getMessage());
        }
    }

    // The ledger keeps only a failure's class, so the log is the one place that tells why the call failed.
    public function testAFailureTheCliCallsASuccessLogsTheReasonInItsResultText(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;

        try {
            $this->vendor(RecordedClaudeCodeCli::exitingAfter('failed-as-success', 1))->review('alpha', Tier::Strong, $this->request());
            self::fail('A failed CLI run gave a verdict.');
        } catch (RuntimeException) {
        }

        $logged = array_filter(array_column(array_column($logger->cleanLogs(), 2), 'exception'), static fn (mixed $exception): bool => $exception instanceof RuntimeException);
        self::assertSame(['Claude Code CLI process failed: "Not logged in · Please run /login"'], array_values(array_map(static fn (RuntimeException $exception): string => $exception->getMessage(), $logged)));
    }

    // The real CLI client and the container's redactor, because the login the CLI runs with is the one a provider's error can echo.
    public function testAFailureThatEchoesTheLoginHoldsItNeitherInItsMessagesNorInTheLog(): void
    {
        $logger = new BufferingLogger();
        $this->logger = $logger;

        $failure = $this->failureOfACliThatEchoesItsLogin();

        $logged = array_values(array_filter(array_column(array_column($logger->cleanLogs(), 2), 'exception'), static fn (mixed $exception): bool => $exception instanceof RuntimeException));
        self::assertSame(['Claude Code CLI process failed: "API Error: 401 [redacted] was refused"', 'Claude Code CLI process failed: "success"'], $this->messagesOf($failure));
        self::assertCount(1, $logged);
        self::assertSame($this->messagesOf($failure), $this->messagesOf($logged[0]));
    }

    #[TestWith(['{"type":"result","subtype":"success","is_error":true,"errors":["PLANT-login-token was refused"],"result":"Retry with PLANT-login-token"}', 'Claude Code CLI process failed: "Retry with [redacted]"'], 'in the errors and the result text')]
    #[TestWith(['{"type":"result","subtype":"success","is_error":true,"errors":["PLANT-login-token was refused"],"result":"PLANT-login-token was refused"}', 'Claude Code CLI process failed: "[redacted] was refused"'], 'in a text the bridge names already')]
    #[TestWith(['{"type":"result","subtype":"error_during_execution","errors":["PLANT-login-token was refused"]}', 'Claude Code CLI process failed: "[redacted] was refused"'], 'in the errors alone')]
    #[TestWith(['{"type":"result","subtype":"success","is_error":true,"result":"PLANT-login-token was refused"}', 'Claude Code CLI process failed: "[redacted] was refused"'], 'in an escaped result text')]
    public function testNoMessageOfAFailureHoldsALoginTheCliReported(string $event, string $message): void
    {
        $failure = $this->failureOf(['sh', '-c', 'printf "%s\n" "$0"; exit 1', $event]);

        self::assertSame($message, $failure->getMessage());
        self::assertStringNotContainsString('PLANT', implode("\n", $this->messagesOf($failure)));
    }

    public function testACutOffStreamDoesNotRepeatALoginFromTheClisErrorOutput(): void
    {
        $failure = $this->failureOf(['sh', '-c', 'echo "PLANT-login-token was refused" >&2; exit 1']);

        self::assertInstanceOf(IncompleteStreamException::class, $failure);
        self::assertStringContainsString('[redacted] was refused', $failure->getMessage());
        self::assertStringNotContainsString('PLANT', implode("\n", $this->messagesOf($failure)));
    }

    /**
     * @param array<string, mixed> $event
     */
    #[DataProvider('resultsWithoutAReason')]
    public function testAFailureWhoseResultGivesNoReasonKeepsTheBridgesMessage(array $event): void
    {
        $process = new Process(['sh', '-c', 'printf "%s\n" "$0"; exit 1', json_encode(['type' => 'result', 'subtype' => 'error_during_execution', ...$event], JSON_THROW_ON_ERROR)]);
        $process->start();

        $this->expectExceptionObject(new RuntimeException('Claude Code CLI process failed: "error_during_execution"'));

        new FinishedProcessResult(new RawProcessResult($process), $this->redactor())->getData();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function resultsWithoutAReason(): iterable
    {
        yield 'no result text' => [['is_error' => true]];
        yield 'a blank result text' => [['is_error' => true, 'result' => " \n"]];
        yield 'a result that is no text' => [['is_error' => true, 'result' => ['text' => 'Not logged in']]];
        yield 'an answer not marked as an error' => [['is_error' => false, 'result' => 'The answer.']];
        yield 'an error flag that is no boolean' => [['is_error' => 'true', 'result' => 'The answer.']];
    }

    public function testATruncatedRecordedStreamMakesTheBridgeRaiseIncompleteStream(): void
    {
        $platform = $this->claudeCodePlatform(RecordedClaudeCodeCli::replaying('truncated'));

        $result = $platform->invoke('sonnet', 'Review.', ['stream' => true])->getResult();

        self::assertInstanceOf(StreamResult::class, $result);
        $this->expectException(IncompleteStreamException::class);
        iterator_to_array($result->getContent());
    }

    public function testACompleteRecordedStreamIsReadToTheEndByTheBridge(): void
    {
        $platform = $this->claudeCodePlatform(RecordedClaudeCodeCli::replaying('complete'));

        $result = $platform->invoke('sonnet', 'Review.', ['stream' => true])->getResult();

        self::assertInstanceOf(StreamResult::class, $result);
        $text = '';
        foreach ($result->getContent() as $delta) {
            self::assertInstanceOf(TextDelta::class, $delta);
            $text .= $delta->getText();
        }
        self::assertStringContainsString('"verdict"', $text);
    }

    public function testATruncatedStreamEndsTheReviewerAsBlockedWithTheReason(): void
    {
        $verdict = $this->vendor(RecordedClaudeCodeCli::replaying('truncated'))->review('alpha', Tier::Strong, $this->request())->verdict;

        self::assertSame(Decision::Blocked, $verdict->verdict);
        self::assertSame(Verdict::INCOMPLETE_STREAM, $verdict->findings[0]->id);
        self::assertStringContainsString('ended before its final result', $verdict->findings[0]->text);
    }

    public function testATruncatedStreamCountsItsUsageOnceAsUnsettled(): void
    {
        $ledger = new InMemoryLedger();

        $this->vendor(RecordedClaudeCodeCli::replaying('truncated'), $ledger)->review('alpha', Tier::Strong, $this->request());

        self::assertSame(['started', 'unsettled'], array_column($ledger->payloads(), 'phase'));
        self::assertSame(IncompleteStreamException::class, $ledger->payloads()[1]['failure']);
    }

    private function requestWithoutRound(): ReviewRequest
    {
        $request = $this->request();

        return new ReviewRequest($request->checkout, $request->brief, new ReviewerConversation('You review for correctness.', new UuidV7()));
    }

    /**
     * @return array{arguments: list<string>, file: string, configuration: string}
     */
    private function scriptedRun(): array
    {
        $root = sys_get_temp_dir().'/intakt-claude-code-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->dumpFile($root.'/bin/claude', sprintf(self::SCRIPTED_CLI, var_export($root.'/run.json', true), var_export(__DIR__.'/Fixtures/claude-code/complete.jsonl', true)));
        $files->chmod($root.'/bin/claude', 0o700);
        $path = (string) getenv('PATH');
        putenv('PATH='.$root.'/bin:'.$path);

        try {
            $this->vendor(new IsolatedClaudeCodeCli($root.'/home', 'login'), servers: $this->servers())->review('alpha', Tier::Strong, $this->request());

            /** @var array{arguments: list<string>, file: string, configuration: string} $run */
            $run = json_decode($files->readFile($root.'/run.json'), true, flags: JSON_THROW_ON_ERROR);

            return $run;
        } finally {
            putenv('PATH='.$path);
            $files->remove($root);
        }
    }

    private function failureOfACliThatEchoesItsLogin(): RuntimeException
    {
        $root = sys_get_temp_dir().'/intakt-claude-code-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->dumpFile($root.'/bin/claude', self::ECHOING_CLI);
        $files->chmod($root.'/bin/claude', 0o700);
        // Before the login is set, because a kernel booted with it would compile a claude_code account into the container the other tests share.
        $vendor = $this->vendor(new IsolatedClaudeCodeCli($root.'/home', self::LOGIN));
        $path = (string) getenv('PATH');
        $login = getenv(self::LOGIN_VARIABLE);
        putenv('PATH='.$root.'/bin:'.$path);
        putenv(self::LOGIN_VARIABLE.'='.self::LOGIN);

        try {
            $vendor->review('alpha', Tier::Strong, $this->request());
        } catch (RuntimeException $failure) {
            return $failure;
        } finally {
            putenv('PATH='.$path);
            putenv(false === $login ? self::LOGIN_VARIABLE : self::LOGIN_VARIABLE.'='.$login);
            $files->remove($root);
        }

        self::fail('A failed CLI run gave a verdict.');
    }

    /**
     * @param list<string> $command
     */
    private function failureOf(array $command): RuntimeException
    {
        $process = new Process($command);
        $process->start();

        try {
            new FinishedProcessResult(new RawProcessResult($process), $this->redactor())->getData();
        } catch (RuntimeException $failure) {
            return $failure;
        }

        self::fail('A failed CLI run gave an answer.');
    }

    /**
     * @return list<string>
     */
    private function messagesOf(Throwable $failure): array
    {
        $previous = $failure->getPrevious();

        return [$failure->getMessage(), ...($previous instanceof Throwable ? $this->messagesOf($previous) : [])];
    }

    private function redactor(): Redactor
    {
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnCallback(static fn (string $text): string => str_replace(self::LOGIN, Redaction::MARKER, $text));

        return $redactor;
    }

    private function claudeCodePlatform(ModelClientInterface $cli): PlatformInterface
    {
        $models = new ProjectModelCatalog(['alpha' => ['tiers' => ['strong' => ['provider' => 'claude_code', 'model' => 'sonnet']]]])->models(Provider::ClaudeCode);

        return new ClaudeCodePlatformFactory(ScriptedReviewer::in(self::getContainer())->dispatcher, self::getContainer()->get(Redactor::class))->create($cli, $models);
    }

    private function stringOption(RecordedClaudeCodeCli $cli, string $name): string
    {
        $option = $cli->options[$name] ?? null;
        self::assertIsString($option);

        return $option;
    }

    private function verdictSchema(): string
    {
        return json_encode(new ResponseFormatFactory()->create(ReviewerAnswer::class)['json_schema']['schema'], JSON_THROW_ON_ERROR);
    }

    private function servers(): ReviewServerAccesses
    {
        $servers = self::createStub(ReviewServerAccesses::class);
        $servers->method('forRound')->willReturn(new ReviewServerAccess('intakt-review', 'http://localhost:7780/mcp/review', 'round-credential', new ReviewTools('read_file', 'list_directory', 'search_files')));

        return $servers;
    }

    // The real accesses with an empty APP_SECRET, so the credential itself refuses to be issued.
    private function unsignedServers(): ReviewServerAccesses
    {
        return new IssuedReviewServerAccesses(new ReviewCredential(''), 'http://localhost:7780/mcp/review');
    }

    private function vendor(ModelClientInterface $cli, InMemoryLedger $ledger = new InMemoryLedger(), ?ReviewServerAccesses $servers = null): SymfonyAiVendor
    {
        return $this->vendorOn($this->claudeCodePlatform($cli), $ledger, $servers);
    }

    private function request(): ReviewRequest
    {
        return new ReviewRequest(new Checkout(sys_get_temp_dir()), new ReviewBrief(new ChangeUnderReview('alpha', 'Review the change.', 'diff --git a/a b/a'), [$this->openFinding('F1'), $this->openFinding('F2')], 1), new ReviewerConversation('You review for correctness.', new UuidV7(), new UuidV7()));
    }

    private function requestIn(AgentSession $session): ReviewRequest
    {
        $request = $this->request();

        return new ReviewRequest($request->checkout, $request->brief, $request->conversation, $session);
    }

    private function resumed(): AgentSession
    {
        return AgentSession::resuming('session-1', 'claude_code.default', static function (): void {});
    }

    private function openFinding(string $id): Finding
    {
        return new Finding($id, Severity::P2, null, null, null, 'Earlier.', FixableBy::Developer, false, null, null);
    }

    private function vendorOn(PlatformInterface $platform, InMemoryLedger $ledger = new InMemoryLedger(), ?ReviewServerAccesses $servers = null): SymfonyAiVendor
    {
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['strong' => ['provider' => 'claude_code', 'model' => 'sonnet']]]], []);
        $platforms = new ServiceLocator([Provider::ClaudeCode->value => static fn (): PlatformInterface => $platform]);
        $reviewer = new ReviewerAgent(RemembersNothing::prompt(), new ReviewerToolboxFactory()->create(...), new ReviewerRuns(new InMemoryMessageStore(), new StreamingFallbacks(new InMemoryLedger(), new NullLogger()), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests(new InMemoryLedger(), new LedgerPayloads(StoredSerializerFactory::create())))));

        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

        return new SymfonyAiVendor(new TierPlatform($resolver, $platforms, new NoCooldowns(), new NullLogger(), new MockClock(self::NOW)), $resolver, $reviewer, new VerdictStepAgent(new VerdictStepPrompt(new Fence())), new UsageLedger($ledger, new MockClock(self::NOW), $this->logger ?? new NullLogger(), StoredSerializerFactory::create()), $limit, new MockClock(self::NOW), $servers ?? $this->servers());
    }
}
