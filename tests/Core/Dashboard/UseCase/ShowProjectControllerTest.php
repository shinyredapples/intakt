<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Domain\ProjectCard;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Intakt\Core\Dashboard\UseCase\ShowProject\ShowProjectController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

// The test environment has no hub key, so the page without live updates is the one under test here; the pushed update is in ProjectDetailLiveUpdatesTest.
#[CoversClass(ShowProjectController::class)]
#[UsesClass(LivePageRendering::class)]
#[UsesClass(ProjectCards::class)]
#[UsesClass(ProjectCard::class)]
final class ShowProjectControllerTest extends DashboardPageTestCase
{
    public function testTheProjectPageCountsTheRoundsOfThatProjectOnly(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->ledger->startRound('round-2', 'alpha');
        $this->ledger->judgeRound('round-2');
        $this->ledger->startRound('round-3', 'beta');

        $page = $this->browser->request('GET', '/projects/alpha/overview');

        self::assertResponseIsSuccessful();
        self::assertSame('1', $page->filter('.psum dl.kv dt:contains("Running") + dd')->text());
        self::assertSame('1', $page->filter('.psum dl.kv dt:contains("Judged") + dd')->text());
    }

    public function testAnUnknownProjectAnswersNotFound(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $this->browser->request('GET', '/projects/missing/overview');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheProjectPageLeadsBackToTheProjectsList(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $crumbs = $this->browser->request('GET', '/projects/alpha/overview')->filter('nav.crumbs li');

        self::assertSame('Projects', trim($crumbs->first()->text()));
        self::assertSame('/projects', $crumbs->first()->filter('a')->attr('href'));
        self::assertSame('page', $crumbs->last()->filter('[aria-current]')->attr('aria-current'));
    }

    public function testALongProjectNameIsShownInFullOnTheProjectPage(): void
    {
        $name = str_repeat('a-very-long-project-name-', 6);
        $this->ledger->startRound('round-1', $name);

        $page = $this->browser->request('GET', '/projects/'.rawurlencode($name).'/overview');

        self::assertSame($name, $page->filter('h1')->text());
    }

    public function testAProjectNameWithASlashHasAPage(): void
    {
        $this->ledger->startRound('round-1', 'owner/repo');

        $page = $this->browser->request('GET', '/projects/owner/repo/overview');

        self::assertResponseIsSuccessful();
        self::assertSame('owner/repo', $page->filter('h1')->text());
    }

    public function testTheListLinksAProjectNameWithASlashToItsPage(): void
    {
        $this->ledger->startRound('round-1', 'owner/repo');

        $page = $this->browser->request('GET', '/projects');

        self::assertResponseIsSuccessful();
        self::assertSame('/projects/owner/repo/overview', $page->filter('[data-project="owner/repo"] a:contains("Open project page")')->attr('href'));
    }

    public function testTheProjectPageListsTheTiersOfTheProject(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/alpha/overview');

        self::assertGreaterThan(0, $page->filter('ul.tiers li')->count());
    }

    public function testTheProjectsListLinksToTheProjectPage(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects');

        self::assertSame('/projects/alpha/overview', $page->filter('[data-project="alpha"] a:contains("Open project page")')->attr('href'));
    }

    public function testTheAddProjectPageIsNotTakenForAProjectNamedNew(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/new');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-project]'));
    }

    public function testTheListLinksAProjectNamedNewToItsOwnPage(): void
    {
        $this->ledger->startRound('round-1', 'new');
        $this->browser->disableReboot();
        $link = $this->browser->request('GET', '/projects')->filter('[data-project="new"] a:contains("Open project page")')->attr('href');

        $page = $this->browser->request('GET', (string) $link);

        self::assertResponseIsSuccessful();
        self::assertSame('new', $page->filter('h1')->text());
    }

    public function testTheProjectPageRendersWhenTheHubCannotAuthorizeAListener(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/alpha/overview');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('turbo-mercure-stream-source'));
        self::assertCount(1, $page->filter('[data-project="alpha"]'));
    }
}
