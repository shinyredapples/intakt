<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use ArrayObject;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\AccountWaits;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\PinnedProviderCooldownWindows;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Budget\Contract\AccountRanking;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Tests\Core\Budget\PicksInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

// A wait is judged at the moment the call ends, never by a read made earlier in the same call: a hold or a ceiling that ended in between must neither shorten nor hide the wait an unsaved pinned limit still owes.
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(AccountPlatform::class)]
#[CoversClass(ModelWaits::class)]
#[UsesClass(AccountWaits::class)]
#[UsesClass(PinnedProviderCooldownWindows::class)]
#[UsesClass(PinnedProvider::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(TypedRejectionConverter::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(LeftOutAccount::class)]
final class PinnedProviderWaitAtCompareTest extends TestCase
{
    public function testAnUntriedAccountsHoldThatEndsDuringTheScanDoesNotShortenTheUnsavedPinnedLimit(): void
    {
        $clock = new MockClock('2026-11-19T12:00:00+00:00');
        $provider = Provider::OpenAiCompatible;
        $team = new Account($provider, 'team');
        $until = $clock->now()->getTimestamp() + 30;
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('secondsUntilFree')->willReturnCallback(
            static fn (Account $account): int => 'team' === $account->name ? max(0, $until - $clock->now()->getTimestamp()) : 0,
        );
        $pins = new ClockMovingAfterARead(
            new PinnedProviderCooldownWindows(new RefusingPool(), $clock, new LockFactory(new InMemoryStore())),
            $clock,
            new PinnedProvider($team, 'router'),
            20,
        );
        $limited = new FailingWhenRead(new RateLimitExceededException(120));
        $platform = new AccountFailoverPlatform(
            $provider,
            [Account::DEFAULT => $limited, 'team' => $limited],
            $accounts,
            $clock,
            new NullLogger(),
            $pins,
            new OwnersOrderRanking(),
            new PicksInMemory(),
        );

        $answer = $platform->invoke('owner/model:router', 'Review.');

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([100, false], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    public function testTheLastSecondOfAnUnsavedPinnedLimitOutlastsACeilingThatHasEnded(): void
    {
        $clock = new MockClock('2026-11-19T12:00:00+00:00');
        // Free while the call is sent and cooling down once it ends, because only then does the ranking leave it out, for a ceiling that ends while it ranks.
        /** @var ArrayObject<int, bool> $cooling */
        $cooling = new ArrayObject([false]);
        $accounts = self::createStub(AccountCooldowns::class);
        $accounts->method('secondsUntilFree')->willReturnCallback(static fn (): int => true === $cooling[0] ? 110 : 0);
        $ranking = self::createStub(AccountRanking::class);
        $ranking->method('rank')->willReturnCallback(static function (array $ranked) use ($clock, $cooling): RankedAccounts {
            /** @var list<Account> $ranked */
            if (true !== $cooling[0] || [] === $ranked) {
                return new RankedAccounts($ranked, []);
            }

            $ceiling = new LeftOutAccount($ranked[0], LeftOutCause::AtWeeklyCeiling, $clock->now()->modify('+118 seconds'));
            $clock->sleep(119);

            return new RankedAccounts([], [$ceiling]);
        });
        $pins = new PinnedProviderCooldownWindows(new RefusingPool(), $clock, new LockFactory(new InMemoryStore()));
        $platform = new AccountFailoverPlatform(
            Provider::OpenAiCompatible,
            [Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(120))],
            $accounts,
            $clock,
            new NullLogger(),
            $pins,
            $ranking,
            new PicksInMemory(),
        );

        $answer = $platform->invoke('owner/model:router', 'Review.');
        $cooling[0] = true;

        $out = $this->failureOf(static fn (): string => $answer->asText());

        self::assertInstanceOf(EveryAccountCoolingDown::class, $out);
        self::assertSame([1, false], [$out->secondsUntilAnAccountIsFree, $out->isInAStore]);
    }

    private function failureOf(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $failure) {
            return $failure;
        }

        self::fail('The call was expected to fail.');
    }
}
