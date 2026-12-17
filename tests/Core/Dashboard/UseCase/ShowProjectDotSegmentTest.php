<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(ProjectPaths::class)]
final class ShowProjectDotSegmentTest extends DashboardPageTestCase
{
    #[DataProvider('namesWithADotSegment')]
    public function testACardWithADotSegmentLinksNoProjectPage(string $name, string $neighbor): void
    {
        $this->ledger->startRound('round-1', $name);
        $this->ledger->startRound('round-2', $neighbor);

        $cards = $this->browser->request('GET', '/projects');

        self::assertCount(1, $cards->filter('[data-project="'.$name.'"]'));
        self::assertCount(0, $cards->filter('[data-project="'.$name.'"] a.pdetail'));
    }

    #[DataProvider('escapedAddressesOfADotSegment')]
    public function testTheEscapedAddressOfANameWithADotSegmentIsNotFound(string $path, string $name): void
    {
        // The project the address names exists, so the 404 comes from the router and not from an unknown name.
        $this->ledger->startRound('round-1', $name);

        $this->browser->request('GET', $path);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function namesWithADotSegment(): iterable
    {
        yield 'plain address' => ['team/../alpha', 'alpha'];
        yield 'overview address, name ending in /overview' => ['team/../alpha/overview', 'alpha/overview'];
        yield 'overview address, name of a fixed page' => ['team/../new', 'alpha'];
        yield 'trailing dot segment' => ['alpha/..', 'alpha'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function escapedAddressesOfADotSegment(): iterable
    {
        yield 'plain address' => ['/projects/team%2F..%2Falpha', 'team/../alpha'];
        yield 'overview address' => ['/projects/team%2F..%2Falpha%2Foverview/overview', 'team/../alpha/overview'];
        yield 'trailing dot segment' => ['/projects/alpha%2F..', 'alpha/..'];
    }
}
