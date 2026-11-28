<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Closure;
use DateTimeImmutable;
use Generator;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewServerReads;
use Intakt\Core\Ai\Contract\ReviewTools;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\AccountStreamAnswered;
use Intakt\Core\Ai\Infrastructure\AccountStreamFailures;
use Intakt\Core\Ai\Infrastructure\AnsweringRawResult;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\LimitHandOffs;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\StartedStream;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface;
use Symfony\AI\Platform\Result\Stream\Delta\MetadataDelta;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\ListenerInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\StructuredOutput\Streaming\PartialObjectStreamListener;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Throwable;

#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(AnsweringRawResult::class)]
#[CoversClass(StartedStream::class)]
#[CoversClass(TypedRejectionConverter::class)]
#[CoversClass(LimitHandOffs::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(MeasuredRoomRanking::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(AccountStreamAnswered::class)]
#[UsesClass(AccountStreamFailures::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(AccountHandOff::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(Account::class)]
#[UsesClass(ReviewServerAccess::class)]
#[UsesClass(ReviewTools::class)]
#[UsesClass(AccountCooldownWindows::class)]
final class AccountFailoverPlatformHandedOffAnswerTest extends TestCase
{
    private MockClock $clock;
    private PicksInMemory $picks;

    public function testAReviewServerReadOfTheAccountThatTookTheCallCountsAfterAHandOff(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->reviewer(
            limited: true,
            read: false,
        ), 'team' => $this->reviewer(
            limited: false,
            read: true,
        )]);

        $answer = $platform->invoke('big', 'Review.');
        $answer->asText();

        self::assertTrue($this->readThroughTheServer($answer));
    }

    public function testAReviewServerReadOnlyTheLimitedAccountReportedDoesNotCountAfterAHandOff(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->reviewer(
            limited: true,
            read: true,
        ), 'team' => $this->reviewer(
            limited: false,
            read: false,
        )]);

        $answer = $platform->invoke('big', 'Review.');
        $answer->asText();

        self::assertFalse($this->readThroughTheServer($answer));
    }

    public function testARawAnswerThatReportsNoReadsCountsAsNoReviewServerRead(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->reviewer(
            limited: true,
            read: true,
        ), 'team' => MockPlatformFactory::createPlatform('from team')]);

        $answer = $platform->invoke('big', 'Review.');
        $answer->asText();

        self::assertFalse($this->readThroughTheServer($answer));
    }

    public function testTheRawAnswerAfterAHandOffIsTheOneOfTheAccountThatTookTheCall(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->reviewer(
            limited: true,
            read: false,
            named: 'default',
        ), 'team' => $this->reviewer(
            limited: false,
            read: false,
            named: 'team',
        )]);

        $answer = $platform->invoke('big', 'Review.');
        $before = $answer->getRawResult()->getData();
        $answer->asText();
        $raw = $answer->getRawResult();

        self::assertSame(['account' => 'default'], $before);
        self::assertSame(['account' => 'team'], $raw->getData());
        self::assertSame([['account' => 'team']], [...$raw->getDataStream()]);
        self::assertSame($answer->getResult(), $raw->getObject());
    }

    // The reviewers' probe, because a streamed answer reports its provider's limit only when its first delta is read.
    public function testAStreamLimitedBeforeItsFirstDeltaContinuesOnTheNextRankedAccount(): void
    {
        $limited = $this->failingBeforeItsFirstDelta(new RateLimitExceededException(3600));
        $platform = $this->platform([Account::DEFAULT => $this->streaming($limited), 'team' => $this->streaming(static fn (): Generator => yield new TextDelta('team'))]);

        $answer = $platform->invoke('big', 'Review.', ['stream' => true]);

        self::assertSame('team', $this->textOf($answer));
        self::assertSame('claude_code.team', $answer->getMetadata()->get(Account::METADATA));
        self::assertCount(1, $this->picks->handOffs);
    }

    public function testAStreamThatStartsIsPassedOnWholeWithEachDeltaOnce(): void
    {
        $deltas = static function (): Generator {
            yield new TextDelta('one ');
            yield new TextDelta('two');
        };
        $platform = $this->platform([Account::DEFAULT => $this->streaming($deltas), 'team' => MockPlatformFactory::createPlatform('from team')]);

        $answer = $platform->invoke('big', 'Review.', ['stream' => true]);

        self::assertSame('one two', $this->textOf($answer));
        self::assertSame([], $this->picks->handOffs);
    }

    // Through Symfony AI's own listener, because the agent looks the streamed object up on the listeners of the stream it is given.
    public function testTheObjectAStreamBuildsIsFoundOnThePassedOnStreamAndBuiltFromEachDeltaOnce(): void
    {
        $object = new PartialObjectStreamListener(new Serializer([new ObjectNormalizer()], [new JsonEncoder()]), StreamedNote::class);
        $deltas = static function (): Generator {
            yield new TextDelta('{"text":"on');
            yield new TextDelta('ce"}');
        };
        $platform = $this->platform([Account::DEFAULT => $this->streaming($deltas, $object), 'team' => MockPlatformFactory::createPlatform('from team')]);
        $stream = $platform->invoke('big', 'Review.', ['stream' => true])->getResult();
        self::assertInstanceOf(StreamResult::class, $stream);

        $passedOn = array_values(array_filter([...$stream->getContent()], static fn (DeltaInterface $delta): bool => $delta instanceof TextDelta));

        self::assertContains($object, $stream->getListeners());
        self::assertEquals(new StreamedNote('once'), $object->getFinalObjectResult()?->getContent());
        self::assertCount(2, $passedOn);
    }

    public function testAListenerACallerAddsToThePassedOnStreamSeesEachDeltaAsItWasWritten(): void
    {
        $seen = new SeenDeltas();
        $platform = $this->platform([Account::DEFAULT => $this->streaming(static fn (): Generator => yield new TextDelta('as written')), 'team' => MockPlatformFactory::createPlatform('from team')]);
        $stream = $platform->invoke('big', 'Review.', ['stream' => true])->getResult();
        self::assertInstanceOf(StreamResult::class, $stream);
        $stream->addListener($seen);

        [...$stream->getContent()];

        self::assertEquals([new TextDelta('as written')], $seen->deltas);
    }

    public function testAStreamReadTwiceThroughItsConverterIsStartedOnlyOnce(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->streaming(static fn (): Generator => yield new TextDelta('once')), 'team' => MockPlatformFactory::createPlatform('from team')]);
        $answer = $platform->invoke('big', 'Review.', ['stream' => true]);

        $first = $answer->getResult();
        $again = $answer->getResultConverter()->convert($answer->getRawResult());

        self::assertSame($first, $again);
        self::assertSame('once', $this->textOf($answer));
    }

    public function testAStreamThatFailsBeforeItsFirstDeltaForAnotherReasonFailsWhereItIsRead(): void
    {
        $broken = $this->failingBeforeItsFirstDelta(new RuntimeException('The stream broke.'));
        $platform = $this->platform([Account::DEFAULT => $this->streaming($broken), 'team' => MockPlatformFactory::createPlatform('from team')]);
        $stream = $platform->invoke('big', 'Review.', ['stream' => true])->getResult();
        self::assertInstanceOf(StreamResult::class, $stream);

        $this->expectExceptionObject(new RuntimeException('The stream broke.'));

        [...$stream->getContent()];
    }

    public function testAStreamLimitedAfterItsFirstDeltaStaysOnItsAccountAndFailsWhereItIsRead(): void
    {
        $cut = static function (): Generator {
            yield new TextDelta('started');
            throw new RateLimitExceededException(3600);
        };
        $platform = $this->platform([Account::DEFAULT => $this->streaming($cut), 'team' => MockPlatformFactory::createPlatform('from team')]);
        $answer = $platform->invoke('big', 'Review.', ['stream' => true]);

        try {
            $this->textOf($answer);
            self::fail('The stream was cut off, yet it was read whole.');
        } catch (RateLimitExceededException) {
        }

        self::assertSame([], $this->picks->handOffs);
    }

    public function testTheMetadataAStreamReportsWhileItIsReadReachesThePassedOnStream(): void
    {
        $deltas = static function (): Generator {
            yield new TextDelta('answer');
            yield new MetadataDelta('reported', 'late');
        };
        $platform = $this->platform([Account::DEFAULT => $this->streaming($deltas), 'team' => MockPlatformFactory::createPlatform('from team')]);
        $answer = $platform->invoke('big', 'Review.', ['stream' => true]);

        $this->textOf($answer);

        self::assertSame('late', $answer->getResult()->getMetadata()->get('reported'));
    }

    // The reviewers' probe, because the limit of a later conversion step never reaches AccountPlatform's hooks, which save every other cooldown.
    public function testAnAccountLimitedByALaterConversionStepIsNotSentTheNextCallBeforeItsReset(): void
    {
        $sent = 0;
        $platform = $this->platformOn([Account::DEFAULT => $this->limitedByALaterStep($sent, 3600), 'team' => MockPlatformFactory::createPlatform('from team')], $this->storedCooldowns(), new NativeClock());

        $platform->invoke('big', 'Review.')->asText();
        $platform->invoke('big', 'Review.')->asText();

        self::assertSame(1, $sent);
    }

    public function testAPlanAccountLimitedByALaterConversionStepWithoutAResetWaitsForItsPlan(): void
    {
        $sent = 0;
        $cooldowns = self::createMock(AccountCooldowns::class);
        $cooldowns->expects(self::once())->method('coolDownUntilPlanResets')->with(new Account(Provider::ClaudeCode, Account::DEFAULT));
        $cooldowns->expects(self::never())->method('coolDown');
        $platform = $this->platformOn([Account::DEFAULT => $this->limitedByALaterStep($sent, null), 'team' => MockPlatformFactory::createPlatform('from team')], $cooldowns, $this->clock);

        self::assertSame('from team', $platform->invoke('big', 'Review.')->asText());
    }

    public function testACooldownThatCannotBeSavedStillHandsTheCallOff(): void
    {
        $sent = 0;
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('coolDown')->willThrowException(new RuntimeException('The store is down.'));
        $platform = $this->platformOn([Account::DEFAULT => $this->limitedByALaterStep($sent, 3600), 'team' => MockPlatformFactory::createPlatform('from team')], $cooldowns, $this->clock);

        self::assertSame('from team', $platform->invoke('big', 'Review.')->asText());
        self::assertCount(1, $this->picks->handOffs);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $this->picks = new PicksInMemory();
    }

    private function reviewer(bool $limited, bool $read, string $named = 'reviewer'): PlatformInterface
    {
        $platform = self::createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function () use ($limited, $read, $named): DeferredResult {
            $mock = MockPlatformFactory::createPlatform('approve')->invoke('big', 'Review.');
            $answer = new DeferredResult($mock->getResultConverter(), new ReadReportingRawResult($mock->getRawResult(), $named, $read));
            if ($limited) {
                $answer->onConvert(static fn (): never => throw new RateLimitExceededException(3600));
            }

            return $answer;
        });

        return $platform;
    }

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    private function platform(array $platforms): AccountFailoverPlatform
    {
        return $this->platformOn($platforms, new NoCooldowns(), $this->clock);
    }

    // Read from the returned result's raw answer, because the vendor's approval check takes its read proof from there.
    private function readThroughTheServer(DeferredResult $answer): bool
    {
        $raw = $answer->getRawResult();

        return $raw instanceof ReviewServerReads && $raw->readThrough(new ReviewServerAccess('review', 'http://localhost/mcp', 'no-credential', new ReviewTools('read_file')));
    }

    // An empty part is yielded first, because a generator runs its body only when it is first read, as a provider's stream reports a failure.
    /**
     * @return Closure(): Generator
     */
    private function failingBeforeItsFirstDelta(Throwable $failure): Closure
    {
        return static function () use ($failure): Generator {
            yield from [];

            throw $failure;
        };
    }

    /**
     * @param Closure(): Generator $deltas
     */
    private function streaming(Closure $deltas, ListenerInterface ...$listeners): PlatformInterface
    {
        $platform = self::createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function () use ($deltas, $listeners): DeferredResult {
            $answer = MockPlatformFactory::createPlatform('never read')->invoke('big', 'Review.');
            $answer->onConvert(static fn (): StreamResult => new StreamResult($deltas(), array_values($listeners)));

            return $answer;
        });

        return $platform;
    }

    private function textOf(DeferredResult $answer): string
    {
        $text = '';
        foreach ($answer->asStream() as $delta) {
            self::assertInstanceOf(TextDelta::class, $delta);
            $text .= $delta->getText();
        }

        return $text;
    }

    private function limitedByALaterStep(int &$sent, ?int $reset): PlatformInterface
    {
        $platform = self::createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function () use (&$sent, $reset): DeferredResult {
            ++$sent;
            $answer = MockPlatformFactory::createPlatform('never read')->invoke('big', 'Review.');
            $answer->onConvert(static fn (): never => throw new RateLimitExceededException($reset));

            return $answer;
        });

        return $platform;
    }

    private function storedCooldowns(): AccountCooldowns
    {
        $clock = new NativeClock();

        return new AccountCooldownWindows(new ReadingsInMemory($clock), new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock, new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::ClaudeCode->value => [Account::DEFAULT, 'team']]);
    }

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    private function platformOn(array $platforms, AccountCooldowns $cooldowns, ClockInterface $clock): AccountFailoverPlatform
    {
        $ranking = new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard(new ReadingsInMemory($this->clock), $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $this->picks, $this->clock);

        return new AccountFailoverPlatform(Provider::ClaudeCode, $platforms, $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking);
    }
}
