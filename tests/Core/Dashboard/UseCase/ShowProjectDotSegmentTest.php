<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Uri\WhatWg\Url;

#[CoversClass(ProjectPaths::class)]
final class ShowProjectDotSegmentTest extends DashboardPageTestCase
{
    #[DataProvider('namesWithADotSegment')]
    public function testACardWithADotSegmentOpensItsOwnProject(string $name, string $neighbor, string $expectedHref): void
    {
        $this->ledger->startRound('round-1', $name);
        $this->ledger->startRound('round-2', $neighbor);
        $this->browser->disableReboot();
        $cards = $this->browser->request('GET', '/projects');
        $href = $cards->filter('[data-project="'.$name.'"] a.pdetail')->attr('href') ?? '';
        $sent = new Url('http://localhost:7780'.$href)->getPath();

        $page = $this->browser->request('GET', $sent);

        self::assertSame($expectedHref, $href);
        self::assertResponseIsSuccessful($href.' sent as '.$sent);
        self::assertSame($name, $page->filter('h1')->text(), $href.' sent as '.$sent);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function namesWithADotSegment(): iterable
    {
        yield 'plain address' => ['team/../alpha', 'alpha', '/projects/team%2F..%2Falpha'];
        yield 'overview address, name ending in /overview' => ['team/../alpha/overview', 'alpha/overview', '/projects/team%2F..%2Falpha%2Foverview/overview'];
        yield 'overview address, name of a fixed page' => ['team/../new', 'alpha', '/projects/team%2F..%2Fnew'];
        yield 'trailing dot segment' => ['alpha/..', 'alpha', '/projects/alpha%2F..'];
    }
}
