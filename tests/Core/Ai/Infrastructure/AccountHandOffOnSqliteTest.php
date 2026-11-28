<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\LimitHandOffs;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Infrastructure\AccountHandedOff;
use Intakt\Core\Budget\Infrastructure\AccountPicked;
use Intakt\Core\Budget\Infrastructure\LedgerAccountPicks;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;

// The install's own ledger on SQLite, so the pick and the hand-off of one call are shown where the Team page and the ledger reader read them, not only in memory.
#[Group('persistence')]
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(LedgerAccountPicks::class)]
#[UsesClass(TypedRejectionConverter::class)]
#[UsesClass(LimitHandOffs::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(MeasuredRoomRanking::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(AccountPicked::class)]
#[UsesClass(AccountHandOff::class)]
#[UsesClass(AccountHandedOff::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(Account::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class AccountHandOffOnSqliteTest extends KernelTestCase
{
    public function testACallLimitedOnTheFirstAccountIsAnsweredByTheSecondAndTheSqliteLedgerHoldsThePickAndTheHandOff(): void
    {
        $connection = $this->freshDatabase();
        $clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $readings = new ReadingsInMemory($clock);
        $readings->record(new WindowReading(new Account(Provider::ClaudeCode, Account::DEFAULT), UsageWindow::Weekly, new Usage(10.0, $clock->now()->modify('+2 days'))));
        $readings->record(new WindowReading(new Account(Provider::ClaudeCode, 'team'), UsageWindow::Weekly, new Usage(40.0, $clock->now()->modify('+2 days'))));
        $picks = self::getContainer()->get(AccountPicks::class);
        self::assertInstanceOf(AccountPicks::class, $picks);
        $ranking = new MeasuredRoomRanking(new HoldsInMemory($clock), new CeilingStartGuard($readings, $clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $picks, $clock);
        $platform = new AccountFailoverPlatform(Provider::ClaudeCode, [Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(3600)), 'team' => MockPlatformFactory::createPlatform('from team')], new NoCooldowns(), $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking);
        $before = $connection->fetchAllAssociative('SELECT kind, payload FROM ledger_event ORDER BY position');

        $answer = $platform->invoke('big', 'Review.')->asText();

        self::assertSame([], $before);
        self::assertSame('from team', $answer);
        self::assertSame(
            [
                ['kind' => 'account_picked', 'payload' => '{"provider":"claude_code","picked":"default","left_out":[],"at":"2026-11-28T12:00:00+00:00"}'],
                ['kind' => 'account_handed_off', 'payload' => '{"provider":"claude_code","left":"default","cause":"limit","taken_by":"team","at":"2026-11-28T12:00:00+00:00"}'],
            ],
            $connection->fetchAllAssociative('SELECT kind, payload FROM ledger_event ORDER BY position'),
        );
    }

    private function freshDatabase(): Connection
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $manager = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $tool = new SchemaTool($manager);
        $tool->dropDatabase();
        $tool->createSchema($manager->getMetadataFactory()->getAllMetadata());

        return $manager->getConnection();
    }
}
