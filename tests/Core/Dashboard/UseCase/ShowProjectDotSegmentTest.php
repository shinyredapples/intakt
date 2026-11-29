<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use Uri\WhatWg\Url;

#[CoversClass(ProjectPaths::class)]
final class ShowProjectDotSegmentTest extends DashboardPageTestCase
{
    public function testACardWithADotSegmentOpensItsOwnProject(): void
    {
        $this->ledger->startRound('round-1', 'team/../alpha');
        $this->ledger->startRound('round-2', 'alpha');
        $this->browser->disableReboot();
        $cards = $this->browser->request('GET', '/projects');
        $href = $cards->filter('[data-project="team/../alpha"] a.pdetail')->attr('href') ?? '';

        $page = $this->browser->request('GET', new Url('http://localhost:7780'.$href)->getPath());

        self::assertResponseIsSuccessful();
        self::assertSame('team/../alpha', $page->filter('h1')->text(), $href);
    }
}
