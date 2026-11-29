<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Ai\Contract\ProjectNames;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\ProjectCard;
use Intakt\Core\Dashboard\Infrastructure\LiveProjectCards;
use Intakt\Core\Dashboard\Infrastructure\MercureLiveUpdates;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Intakt\Core\Dashboard\Infrastructure\ProjectCardsRoundUpdates;
use Intakt\Core\Dashboard\UseCase\ShowProject\ShowProjectController;
use Intakt\Core\Review\Contract\RoundProgress;
use Intakt\Core\Review\Contract\RoundUpdates;
use Intakt\Tests\Journeys\Support\StreamedPage;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ShowProjectController::class)]
#[UsesClass(LiveProjectCards::class)]
#[UsesClass(ProjectCardsRoundUpdates::class)]
#[UsesClass(StreamedPage::class)]
#[UsesClass(ProjectCards::class)]
#[UsesClass(ProjectCard::class)]
#[UsesClass(MercureLiveUpdates::class)]
#[UsesClass(LiveEvent::class)]
#[UsesClass(RoundProgress::class)]
#[UsesClass(ProjectNames::class)]
#[UsesClass(ResolvedModel::class)]
final class ProjectDetailLiveUpdatesTest extends DashboardPageTestCase
{
    use DownloadedScriptStandIns;

    private const string ROUND = '0199a5b4-0000-7000-8000-000000000001';

    private ?string $secretBefore = null;

    /**
     * @var list<Update>
     */
    private array $published = [];

    public function testThePageListensToItsOwnProjectTopicBesidesTheShell(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $source = $this->browser->request('GET', '/projects/alpha/overview')->filter('turbo-mercure-stream-source');

        self::assertCount(1, $source);
        self::assertStringContainsString('match='.rawurlencode(DashboardTopics::projectPage('project-'.hash('sha256', 'alpha'))), (string) $source->attr('src'));
    }

    public function testAReviewerStartedAfterThePageLoadedChangesItsFiguresThroughThePushedUpdate(): void
    {
        $this->ledger->startRound('round-0', 'alpha');
        $this->ledger->judgeRound('round-0');
        $page = $this->browser->request('GET', '/projects/alpha/overview');
        self::assertSame('0', $page->filter('dl.kv dt:contains("Running") + dd')->text());

        $this->ledger->startRoundOf('feat/a', self::ROUND, 1);
        $this->ledger->startReviewer(self::ROUND, 'security');
        $this->roundUpdates()->reviewerStarted(Uuid::fromString(self::ROUND), 'security');

        $shown = new StreamedPage()->afterTopic(DashboardTopics::projectPage('project-'.hash('sha256', 'alpha')), $this->projectPageUpdates(), $page);
        self::assertSame('Running', $shown->filter('[data-project="alpha"] .state')->text());
    }

    public function testThePushedPageIsTheOneAPageLoadedAfterwardsShows(): void
    {
        $this->ledger->startRoundOf('feat/a', self::ROUND, 1);
        $this->ledger->startReviewer(self::ROUND, 'security');
        $this->roundUpdates()->reviewerStarted(Uuid::fromString(self::ROUND), 'security');
        $pushed = new Crawler(array_last($this->projectPageUpdates())?->getData() ?? '');

        $loaded = $this->browser->request('GET', '/projects/alpha/overview');

        self::assertSame(
            $this->withoutTipIds($loaded->filter('[data-project="alpha"]')->outerHtml()),
            $this->withoutTipIds(trim($pushed->filter('turbo-stream template')->html())),
        );
    }

    #[Override]
    protected function setUp(): void
    {
        $before = $_SERVER['MERCURE_JWT_SECRET'] ?? null;
        $this->secretBefore = is_string($before) ? $before : null;
        // A fresh random key, because a committed one would be a secret; the page only signs a listener's token with it.
        $_SERVER['MERCURE_JWT_SECRET'] = $_ENV['MERCURE_JWT_SECRET'] = bin2hex(random_bytes(16));
        parent::setUp();
        $this->browser->disableReboot();
        $hub = new MockHub('http://localhost/.well-known/mercure', new StaticTokenProvider('token'), function (Update $update): string {
            $this->published[] = $update;

            return 'id-'.count($this->published);
        });
        self::getContainer()->set(LiveUpdates::class, new MercureLiveUpdates($hub, new NullLogger()));
        $this->givenTheDownloadedScriptsExist();
    }

    #[Override]
    protected function tearDown(): void
    {
        $secret = $this->secretBefore ?? '';
        $_SERVER['MERCURE_JWT_SECRET'] = $_ENV['MERCURE_JWT_SECRET'] = $secret;
        $this->removeTheStandIns();
        parent::tearDown();
    }

    // A term's tooltip id and a figure's id are random or name their place, so two renders of one page differ there.
    private function withoutTipIds(string $html): string
    {
        return (string) preg_replace('/(term|figure)-([a-z]+-)?\d+/', '$1', $html);
    }

    private function roundUpdates(): RoundUpdates
    {
        $updates = self::getContainer()->get(RoundUpdates::class);
        self::assertInstanceOf(RoundUpdates::class, $updates);

        return $updates;
    }

    /**
     * @return list<Update>
     */
    private function projectPageUpdates(): array
    {
        return array_values(array_filter(
            $this->published,
            static fn (Update $update): bool => [DashboardTopics::projectPage('project-'.hash('sha256', 'alpha'))] === $update->getTopics(),
        ));
    }
}
