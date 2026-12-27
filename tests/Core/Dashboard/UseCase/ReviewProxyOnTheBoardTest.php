<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\ProjectNames;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\ReviewProxyCheck;
use Intakt\Tests\Core\Job\MismatchedReviewProxy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DomCrawler\Crawler;

#[CoversClass(ShowBoardController::class)]
#[UsesClass(ReviewProxyCheck::class)]
#[UsesClass(ReviewProxyUnavailable::class)]
final class ReviewProxyOnTheBoardTest extends DashboardPageTestCase
{
    private MismatchedReviewProxy $proxy;

    public function testTheBoardNamesTheCommandThatBuildsTheReleasesProxyImage(): void
    {
        $command = 'docker build -t '.MismatchedReviewProxy::releaseImage().' docker/egress-proxy';

        $banner = $this->banners();

        self::assertSame('Reviews in containers wait', $banner->filter('.banner-toggle span')->text());
        self::assertStringStartsWith('Reviews in containers wait. The Docker Engine does not have this release\'s egress proxy image.', $banner->filter('p')->text());
        self::assertStringContainsString($command, $banner->filter('p')->text());
        self::assertSame($command, $banner->filter('button[data-copy]')->attr('data-copy'));
    }

    public function testLoadingTheBoardStartsNoBuild(): void
    {
        $this->banners();

        self::assertSame([[], []], [$this->proxy->queued, $this->proxy->engine->images->asked()]);
    }

    public function testTheBannerIsGoneOnceTheEngineHasTheImage(): void
    {
        self::assertCount(1, $this->banners());

        $this->proxy->runTheQueuedBuild();

        self::assertCount(0, $this->banners());
    }

    public function testAnEngineThatDoesNotAnswerIsNamedWithoutACommand(): void
    {
        $this->proxy->engine->goDown();

        $banner = $this->banners();

        self::assertStringContainsString('Connection refused', $banner->filter('p')->text());
        self::assertCount(0, $banner->filter('button[data-copy]'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Kept over the second request, because a rebooted kernel would drop the scripted engine.
        $this->browser->disableReboot();
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('projects')->willReturn(new ProjectNames(MismatchedReviewProxy::PROJECT_IN_JOBS));
        $this->proxy = new MismatchedReviewProxy();
        self::getContainer()->set(ReviewProxy::class, $this->proxy->check($tiers));
    }

    private function banners(): Crawler
    {
        $page = $this->browser->request('GET', '/');
        self::assertResponseIsSuccessful();

        return $page->filter('.page-head ~ .banner.broken');
    }
}
