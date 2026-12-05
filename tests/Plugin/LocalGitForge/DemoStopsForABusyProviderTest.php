<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Closure;
use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Mcp\Contract\OwnerToken;
use Intakt\Core\Review\Contract\DemoProviderBusy;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Core\Review\Contract\RoundJudgingFailed;
use Intakt\Core\Review\Contract\SampleChange;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\JudgeRound\RecordFailedJudging;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\DemoReviewCommand;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\KeptSnapshots;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\LocalChangeReview;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\RemoveSnapshotOfFailedJudging;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewReport;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\ScriptedRound;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[Group('persistence')]
#[CoversClass(LocalChangeReview::class)]
#[UsesClass(DemoReviewCommand::class)]
#[UsesClass(KeptSnapshots::class)]
#[UsesClass(DemoProviderBusy::class)]
#[UsesClass(RemoveSnapshotOfFailedJudging::class)]
final class DemoStopsForABusyProviderTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private ScriptedRound $script;
    private TemporaryRepository $sample;

    public function testAReviewerStillQueuedWhenTheDemoStopsForABusyProviderCanStillReadTheSnapshot(): void
    {
        $limited = new VerdictPerRole(failure: new ProviderRateLimited(300, new RuntimeException('429')));
        $started = $this->fixture->clock->now()->getTimestamp();

        $tester = $this->whenTheDemoRuns(fn () => $this->fixture->deliver($this->fixture->bus->messages[0], $limited));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('The provider is busy', $tester->getDisplay());
        self::assertLessThan(10, $this->fixture->clock->now()->getTimestamp() - $started);
        $pending = $this->fixture->bus->messages[1];
        $this->fixture->deliver($pending, new VerdictPerRole());
        $reviewer = $this->fixture->reviewer($pending->reviewerId);
        self::assertSame(ReviewerState::Verdict, $reviewer->state(), (string) $reviewer->failure());
        new KeptSnapshots(new NullLogger())->remove('test', $reviewer->round()->checkoutRoot());
    }

    public function testADemoStoppedForABusyProviderWhoseJudgingFailsForGoodRemovesItsSnapshot(): void
    {
        $limited = new VerdictPerRole(failure: new ProviderRateLimited(300, new RuntimeException('429')));
        $this->whenTheDemoRuns(fn () => $this->fixture->deliver($this->fixture->bus->messages[0], $limited));
        $this->fixture->events->addListener(RoundJudgingFailed::class, new RemoveSnapshotOfFailedJudging(new KeptSnapshots(new NullLogger())));
        $pending = $this->fixture->bus->messages[1];
        $this->fixture->deliver($pending, new VerdictPerRole());
        $round = $this->fixture->reviewer($pending->reviewerId)->round();
        self::assertDirectoryExists($round->checkoutRoot());

        $this->fixture->failedJudgingRecorder($this->commands(), $this->fixture->log)(new RecordFailedJudging($round->id()->toRfc4122()));

        self::assertDirectoryDoesNotExist($round->checkoutRoot());
    }

    public function testADemoThatEndsJudgedRemovesItsSnapshot(): void
    {
        $tester = $this->whenTheDemoRuns(function (): void {
            $this->script->consume(new VerdictPerRole());

            foreach ($this->fixture->judgings() as $judging) {
                $this->fixture->judge(new VerdictPerRole())($judging);
            }
        });

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertDirectoryDoesNotExist($this->fixture->reviewer($this->fixture->bus->messages[0]->reviewerId)->round()->checkoutRoot());
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->script = new ScriptedRound($this->fixture, self::getContainer());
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

    private function commands(): MessageBusInterface
    {
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }

    /**
     * @param Closure(): void $work
     */
    private function whenTheDemoRuns(Closure $work): CommandTester
    {
        $panels = self::createStub(Panels::class);
        $panels->method('panelForChange')->willReturn($this->fixture->commandFor(RoundFixture::CHANGE, 2)->panel);
        $routes = new RouteCollection();
        $routes->add(DashboardRoutes::SHOW_REVIEW, new Route('/reviews/{round}'));
        $review = new LocalChangeReview($panels, $this->script->reviewChange($work, new VerdictPerRole()));
        $application = new Application();
        $application->addCommand(new DemoReviewCommand($review, new ReviewReport(StoredSerializerFactory::create()), new UrlGenerator($routes, new RequestContext()), $this->sample->path, 7781, 'http://localhost:7781/', new OwnerToken('demo-token', null)));
        $tester = new CommandTester($application->find('intakt:demo'));
        $tester->execute([]);

        return $tester;
    }
}
