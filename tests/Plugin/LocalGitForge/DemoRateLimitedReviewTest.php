<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Closure;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewTools;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Mcp\Contract\OwnerToken;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\ReviewChange;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLimits;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerMovesToAnotherAccount;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\DemoReviewCommand;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\HeadProbes;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\LocalChangeReview;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewReport;
use Intakt\Plugin\LocalGitForge\UseCase\RunProbe\ProbeRun;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Ai\Infrastructure\FailingWhenRead;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\UseCase\ReviewChange\WorkerOnSleep;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\ScriptedDemoVendor;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

// From a scripted 429 through the real vendor stack and review path to the demo's exit, with the workers run on the command's own sleeps, so the order is forced and the wait is read off the clock.
#[Group('persistence')]
#[CoversClass(DemoReviewCommand::class)]
#[UsesClass(LocalChangeReview::class)]
#[CoversClass(ReviewChange::class)]
#[UsesClass(ReviewerLimits::class)]
#[UsesClass(FailureInWords::class)]
final class DemoRateLimitedReviewTest extends KernelTestCase
{
    private const int PROVIDER_WAIT_SECONDS = 300;

    private TemporaryRepository $sample;

    public function testADemoReviewWhoseProviderAnswers429EndsWithTheBusyMessageLongBeforeTheProvidersWait(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $provider = new FailingWhenRead(new RateLimitExceededException(self::PROVIDER_WAIT_SECONDS));
        $startedAt = $fixture->clock->now();

        $tester = $this->whenTheDemoRuns($fixture, $provider);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The AI provider is busy', $tester->getDisplay());
        self::assertStringNotContainsString('Open the review', $tester->getDisplay());
        self::assertStringStartsWith("Waiting for correctness: 0 of 1 Code reviewers finished.\n", $tester->getDisplay());
        self::assertSame(1, $provider->calls);
        self::assertLessThan(10, $fixture->clock->now()->getTimestamp() - $startedAt->getTimestamp());
    }

    public function testADemoReviewWhoseReviewerWasRateLimitedEndsWhileItsJudgingIsStillQueued(): void
    {
        $fixture = new RoundFixture(self::getContainer());
        $provider = new FailingWhenRead(new RateLimitExceededException(self::PROVIDER_WAIT_SECONDS));
        $startedAt = $fixture->clock->now();

        $tester = $this->whenTheDemoRuns($fixture, $provider, judges: false);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The AI provider is busy', $tester->getDisplay());
        self::assertLessThan(10, $fixture->clock->now()->getTimestamp() - $startedAt->getTimestamp());
    }

    protected function setUp(): void
    {
        $this->sample = new TemporaryRepository();
        $this->sample->commitFile('README.md', "base\n");
        $this->sample->checkoutNewBranch(SampleChange::CHANGE);
        $this->sample->commitFile('src/Shipping.php', "<?php\n");
        $this->sample->checkout(SampleChange::BASE);
    }

    protected function tearDown(): void
    {
        $this->sample->remove();
        parent::tearDown();
    }

    private function whenTheDemoRuns(RoundFixture $fixture, FailingWhenRead $provider, bool $judges = true): CommandTester
    {
        $servers = self::createStub(ReviewServerAccesses::class);
        $servers->method('forRound')->willReturn(new ReviewServerAccess('intakt-review', 'http://localhost:7780/mcp/review', 'round-credential', new ReviewTools('read_file')));
        $vendor = new ScriptedDemoVendor($fixture, $servers)->of($provider);
        $work = $this->workersOn($fixture, $vendor, $judges);
        $serializer = self::getContainer()->get('serializer.stored');
        $reviews = new ReviewChange(
            new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RunReviewRound::class => [$fixture->startHandlerOn($fixture->bus)]]))]),
            $fixture->transactions(),
            new StoredFindings($fixture->entities, $serializer, $fixture->machine('state_machine.review_round')),
            new RoundLedgerReading($fixture->ledger(), $fixture->ledgerPayloads(), new ConfiguredPrices([])),
            new ChangeDecision(),
            new StoredVerdicts($serializer),
            new WorkerOnSleep($fixture->clock, $work),
            new FailureInWords(),
            $vendor,
            $fixture->noFailedJudgings(),
            $fixture->deployAdmission,
        );

        return $this->demoOn(new LocalChangeReview($this->onePanel(), $reviews));
    }

    // Without judging, the judge stays queued as it does behind a busy worker, so only the reviewer's failure can end the wait in time.
    private function workersOn(RoundFixture $fixture, Vendor $vendor, bool $judges): Closure
    {
        $delivers = $this->deliveryOn($fixture, $vendor);

        return static function () use ($fixture, $vendor, $judges, $delivers): void {
            if (!$delivers() || !$judges) {
                return;
            }

            foreach ($fixture->judgings() as $judging) {
                $fixture->judge($vendor)($judging);
            }
        };
    }

    // The closure answers true once every queued message was delivered, so judging waits for a reviewer handed to another account.
    /**
     * @return Closure(): bool
     */
    private function deliveryOn(RoundFixture $fixture, Vendor $vendor): Closure
    {
        $delivered = 0;

        return static function () use ($fixture, $vendor, &$delivered): bool {
            foreach (array_slice($fixture->bus->messages, $delivered) as $message) {
                try {
                    $fixture->deliver($message, $vendor);
                } catch (ReviewerMovesToAnotherAccount) {
                    // Messenger delivers it again, so the next sleep does.
                    return false;
                }

                ++$delivered;
            }

            return true;
        };
    }

    private function onePanel(): Panels
    {
        $reviewer = new PanelReviewer(new ReviewerRole('correctness', 'Review the change.'), new ReviewerModel(Tier::Standard, Provider::Anthropic), 1);
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn(new Panel([$reviewer], QuorumPolicy::All));

        return $panels;
    }

    private function demoOn(LocalChangeReview $review): CommandTester
    {
        $routes = new RouteCollection();
        $routes->add(DashboardRoutes::SHOW_REVIEW, new Route('/reviews/{round}'));
        $report = new ReviewReport(StoredSerializerFactory::create());
        $application = new Application();
        $application->addCommand(new DemoReviewCommand($review, $report, new UrlGenerator($routes, new RequestContext()), $this->sample->path, 7781, 'http://localhost:7781', new OwnerToken('demo-token', null), new HeadProbes(new ContainerEngine(null), new ProbeRun(), new NullLogger())));
        $tester = new CommandTester($application->find('intakt:demo'));
        $tester->execute([]);

        return $tester;
    }
}
