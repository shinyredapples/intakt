<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\PrepareReviewProxy;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\ReviewProxyCheck;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRoundHandler;
use Intakt\Core\Server\Contract\ServerStatus;
use Intakt\Tests\Core\Job\MismatchedReviewProxy;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Server\RecordedAdminApi;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

// One engine behind the round's start and the board, because each half has a test of its own and only together do they show that the review that waits is the one the board explains.
#[Group('persistence')]
#[CoversClass(RunReviewRoundHandler::class)]
#[CoversClass(ShowBoardController::class)]
#[UsesClass(ReviewProxyCheck::class)]
#[UsesClass(ReviewProxyUnavailable::class)]
#[UsesClass(PrepareReviewProxy::class)]
final class RefusedReviewOnTheBoardTest extends WebTestCase
{
    private KernelBrowser $browser;
    private MismatchedReviewProxy $proxy;
    private RoundFixture $fixture;

    public function testNoReviewerStartsOnAnEarlierReleasesImageAndTheBoardNamesTheCommandOfTheRefusal(): void
    {
        $refusal = $this->refusalOfAStart();

        self::assertSame([[], [], []], [$this->fixture->storedRounds(), $this->fixture->ledgerKinds(), $this->fixture->bus->messages]);
        self::assertEquals([new PrepareReviewProxy()], $this->proxy->queued);
        self::assertSame('docker build -t '.MismatchedReviewProxy::releaseImage().' docker/egress-proxy', $refusal->command);
        self::assertSame([$refusal->command], $this->commandsOnTheBoard());
    }

    public function testTheReviewerIsQueuedAndTheBoardIsQuietOnceTheReleasesImageIsBuilt(): void
    {
        $this->refusalOfAStart();
        $this->proxy->runTheQueuedBuild();

        $this->fixture->start(1);

        self::assertCount(1, $this->fixture->bus->messages);
        self::assertSame([], $this->commandsOnTheBoard());
    }

    protected function setUp(): void
    {
        $this->browser = self::createClient(server: ['HTTP_HOST' => 'localhost:7780']);
        $this->proxy = new MismatchedReviewProxy();
        $check = $this->proxy->check();
        $this->fixture = new RoundFixture(
            self::getContainer(),
            engine: new ContainerEngine('docker'),
            proxy: $check,
        );
        self::getContainer()->set(ReviewProxy::class, $check);
        // Recorded answers, because the board reads the server status on every load and no test may reach a live admin API.
        self::getContainer()->set(ServerStatus::class, new RecordedAdminApi()->status());
    }

    private function refusalOfAStart(): ReviewProxyUnavailable
    {
        try {
            $this->fixture->start(1);
        } catch (ReviewProxyUnavailable $refusal) {
            return $refusal;
        }

        self::fail('The round opened on an engine that holds only an image of an earlier release.');
    }

    /**
     * @return list<string|null>
     */
    private function commandsOnTheBoard(): array
    {
        $page = $this->browser->request('GET', '/?board=1');
        self::assertResponseIsSuccessful();

        return $page->filter('.banner.broken button[data-copy]')->each(static fn (Crawler $button): ?string => $button->attr('data-copy'));
    }
}
