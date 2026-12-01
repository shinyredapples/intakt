<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Contract;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\PinnedProvider;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\RouterPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PinnedProvider::class)]
#[CoversClass(RouterPolicy::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
final class PinnedProviderTest extends TestCase
{
    public function testTheKeyNamesTheAccountAndTheRouterProvider(): void
    {
        $pinned = new PinnedProvider(new Account(Provider::OpenAiCompatible, Account::DEFAULT), 'deepinfra');

        self::assertSame('openai_compatible.default:deepinfra', $pinned->key());
    }

    public function testTheSameRouterProviderOnAnotherAccountHasAnotherKey(): void
    {
        $default = new PinnedProvider(new Account(Provider::OpenAiCompatible, Account::DEFAULT), 'deepinfra');
        $team = new PinnedProvider(new Account(Provider::OpenAiCompatible, 'team'), 'deepinfra');

        self::assertNotSame($default->key(), $team->key());
    }

    public function testARouterProviderNameHoldingAColonCannotTakeAnotherAccountsKey(): void
    {
        $default = new PinnedProvider(new Account(Provider::OpenAiCompatible, Account::DEFAULT), 'team:deepinfra');
        $team = new PinnedProvider(new Account(Provider::OpenAiCompatible, 'team'), 'deepinfra');

        self::assertNotSame($default->key(), $team->key());
    }

    #[DataProvider('models')]
    public function testOnlyARouterProviderAfterTheColonIsPinned(string $model, ?string $pinned): void
    {
        self::assertSame($pinned, PinnedProvider::pinnedBy($model));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function models(): iterable
    {
        yield 'a router provider' => ['owner/model:router', 'router'];
        yield 'a router provider with options' => ['owner/model:router?temperature=0', 'router'];
        yield 'a colon only in the options' => ['owner/model?stop=a:b', null];
        yield 'a router provider that starts like a policy' => ['owner/model:fastest-host', 'fastest-host'];
        yield 'no router provider' => ['owner/model', null];
        yield 'a tag without an owner' => ['llama3:8b', null];
        yield 'a tag named like a policy without an owner' => ['llama3:fastest', null];
        yield 'a nested owner' => ['owner/group/model:router', null];
        yield 'a line break at the end' => ["owner/model:router\n", null];
        yield 'a policy with options' => ['owner/model:fastest?temperature=0', null];
        yield 'a policy in other letter case' => ['owner/model:FasTest', null];
        yield 'the policy fastest' => ['owner/model:fastest', null];
        yield 'the policy cheapest' => ['owner/model:cheapest', null];
        yield 'the policy preferred' => ['owner/model:preferred', null];
        yield 'the policy nitro' => ['owner/model:nitro', null];
        yield 'the policy floor' => ['owner/model:floor', null];
    }
}
