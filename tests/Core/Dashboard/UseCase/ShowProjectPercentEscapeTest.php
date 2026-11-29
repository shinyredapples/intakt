<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;
use Uri\WhatWg\Url;

#[CoversClass(ProjectPaths::class)]
final class ShowProjectPercentEscapeTest extends DashboardPageTestCase
{
    #[DataProvider('neighborsTheEscapeDecodesTo')]
    public function testACardWithAnEscapedSlashOpensItsOwnProject(string $name, string $neighbor): void
    {
        $this->ledger->startRound('round-1', $name);
        $this->ledger->startRound('round-2', $neighbor);
        $this->browser->disableReboot();
        $cards = $this->browser->request('GET', '/projects');

        $page = $this->browser->request('GET', $this->sentAddressOf($cards, $name));

        self::assertResponseIsSuccessful();
        self::assertSame($name, $page->filter('h1')->text());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function neighborsTheEscapeDecodesTo(): iterable
    {
        yield 'the escaped name' => ['alpha%2Fbeta', 'alpha/beta'];
        yield 'the decoded name' => ['alpha/beta', 'alpha%2Fbeta'];
    }

    public function testANameWithAPercentEscapeLinksToItsPlainAddress(): void
    {
        $this->ledger->startRound('round-1', 'alpha%41beta');
        $this->browser->disableReboot();
        $plain = self::getContainer()->get(RouterInterface::class)->generate(DashboardRoutes::SHOW_PROJECT, ['name' => 'alpha%41beta']);
        $cards = $this->browser->request('GET', '/projects');

        $page = $this->browser->request('GET', $this->sentAddressOf($cards, 'alpha%41beta'));

        self::assertSame($plain, $cards->filter('[data-project="alpha%41beta"] a.pdetail')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertSame('alpha%41beta', $page->filter('h1')->text());
    }

    public function testAnOverviewAddressKeepsALiteralPercent(): void
    {
        $this->ledger->startRound('round-1', 'alpha%41/overview');
        $this->browser->disableReboot();
        $cards = $this->browser->request('GET', '/projects');

        $page = $this->browser->request('GET', $this->sentAddressOf($cards, 'alpha%41/overview'));

        self::assertSame('/projects/alpha%2541/overview/overview', $cards->filter('[data-project="alpha%41/overview"] a.pdetail')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertSame('alpha%41/overview', $page->filter('h1')->text());
    }

    public function testAnOverviewAddressKeepsAnEscapedSlash(): void
    {
        $this->ledger->startRound('round-1', 'alpha%2F/overview');
        $this->browser->disableReboot();
        $cards = $this->browser->request('GET', '/projects');

        $page = $this->browser->request('GET', $this->sentAddressOf($cards, 'alpha%2F/overview'));

        self::assertResponseIsSuccessful();
        self::assertSame('alpha%2F/overview', $page->filter('h1')->text());
    }

    public function testCardsOfDotSegmentNamesHaveNoDetailLink(): void
    {
        $this->ledger->startRound('round-1', '.');
        $this->ledger->startRound('round-2', '..');
        $this->ledger->startRound('round-3', 'alpha');

        $cards = $this->browser->request('GET', '/projects');

        self::assertCount(0, $cards->filter('[data-project="."] a.pdetail'));
        self::assertCount(0, $cards->filter('[data-project=".."] a.pdetail'));
        self::assertSame('/projects/alpha', $cards->filter('[data-project="alpha"] a.pdetail')->attr('href'));
    }

    private function sentAddressOf(Crawler $cards, string $name): string
    {
        $href = $cards->filter('[data-project="'.$name.'"] a.pdetail')->attr('href') ?? '';

        return new Url('http://localhost:7780'.$href)->getPath();
    }
}
