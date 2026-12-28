<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor;

use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\Reviewer;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\VerdictStep;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(SymfonyAiVendor::class)]
#[UsesClass(AccountChoice::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(UsageLedger::class)]
#[UsesClass(VendorAccountLimit::class)]
final class AccountChoiceVendorTest extends TestCase
{
    #[TestWith([null])]
    #[TestWith(['anthropic.default'])]
    public function testTheModelOfAReviewIsChosenWithoutTheAccountTheReviewMayNotRunOn(?string $except): void
    {
        $refused = 'never asked';
        $tiers = self::createStub(TierInvoker::class);
        $tiers->method('answering')->willReturnCallback(static function (string $project, Tier $tier, ?string $left = null) use (&$refused): never {
            $refused = $left;

            throw EveryAccountCoolingDown::besideTheRefusedOne(Provider::Anthropic);
        });

        try {
            $this->vendor($tiers)->review('alpha', Tier::Strong, $this->requestWith(new AccountChoice($except)));
            self::fail('A review without a free account was answered.');
        } catch (ProviderRateLimited) {
            self::assertSame($except, $refused);
        }
    }

    private function vendor(TierInvoker $tiers): SymfonyAiVendor
    {
        $clock = new MockClock('2026-10-28T12:00:00+00:00');
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);
        $usage = new UsageLedger(new InMemoryLedger(), $clock, new NullLogger(), StoredSerializerFactory::create());

        return new SymfonyAiVendor($tiers, self::createStub(TierResolver::class), self::createStub(Reviewer::class), self::createStub(VerdictStep::class), $usage, $limit, $clock, self::createStub(ReviewServerAccesses::class));
    }

    private function requestWith(AccountChoice $accounts): ReviewRequest
    {
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', 'Review the change.', 'diff --git a/a b/a'), [], 1);

        return new ReviewRequest(new Checkout(sys_get_temp_dir()), $brief, new ReviewerConversation('You review for correctness.', new UuidV7()), accounts: $accounts);
    }
}
