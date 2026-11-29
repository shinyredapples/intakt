<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Domain\ProjectCard;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Intakt\Core\Dashboard\UseCase\ShowProjectOverview\ShowProjectOverviewController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(ShowProjectOverviewController::class)]
#[UsesClass(LivePageRendering::class)]
#[UsesClass(ProjectCards::class)]
#[UsesClass(ProjectCard::class)]
final class ShowProjectOverviewControllerTest extends DashboardPageTestCase
{
    public function testTheOverviewAddressOpensAProjectNamedLikeAFixedPage(): void
    {
        $this->ledger->startRound('round-1', 'new');

        $page = $this->browser->request('GET', '/projects/new/overview');

        self::assertResponseIsSuccessful();
        self::assertSame('new', $page->filter('h1')->text());
    }

    public function testTheOverviewAddressTakesEverythingBeforeItsLastSegmentAsTheName(): void
    {
        $this->ledger->startRound('round-1', 'alpha/overview');

        $page = $this->browser->request('GET', '/projects/alpha/overview/overview');

        self::assertResponseIsSuccessful();
        self::assertSame('alpha/overview', $page->filter('h1')->text());
    }

    public function testTheOverviewAddressOpensAnOrdinaryProjectToo(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/alpha/overview');

        self::assertResponseIsSuccessful();
        self::assertSame('alpha', $page->filter('h1')->text());
    }

    public function testAnUnknownProjectAtTheOverviewAddressAnswersNotFound(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $this->browser->request('GET', '/projects/missing/overview');

        self::assertResponseStatusCodeSame(404);
    }
}
