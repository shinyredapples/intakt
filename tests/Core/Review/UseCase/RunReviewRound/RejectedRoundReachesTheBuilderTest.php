<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Build\Contract\OwedRework;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\ReworkPullRequest\ReworkPullRequestCommand;
use Intakt\Core\Build\UseCase\ReworkPullRequest\SentBackHead;
use Intakt\Core\Lanes\Contract\PushedHeadSizing;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\Infrastructure\StoredChangeRequests;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\AwaitingReviewerAnswers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\SubstituteTurns;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Lanes\WithinTheSizeLimit;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Lock\LockFactory;

// On the tables the migrations build, with a head on a bare remote, recorded forge answers and scripted reviewers, because only the whole path shows that a round no substitute completed still reaches the builder (test_gpt_substitute.py).
#[Group('persistence')]
#[CoversClass(SubstituteTurns::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[UsesClass(PublishVerdictHandler::class)]
#[UsesClass(StoredChangeRequests::class)]
#[UsesClass(SentBackHead::class)]
#[UsesClass(ReworkPullRequestCommand::class)]
final class RejectedRoundReachesTheBuilderTest extends KernelTestCase
{
    private const array RECORDINGS = ['REWORK_RECORDING' => 'rework-ci-runs.json', 'REWORK_THREAD' => 'rework-thread.json', 'BUILD_RECORDING' => 'rework-issues.json'];
    private const string PROJECT = MergeScenario::PROJECT;
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string BRANCH = 'feat/7';
    private const string OUT = 'Look at part 1.';
    private const string REJECTING = 'Look at part 2.';

    private RoundFixture $fixture;
    private MergeScenario $git;
    private ScriptedGitHub $github;
    private string $main;
    private string $head;

    /**
     * @param list<int> $deliveries
     */
    #[TestWith([[0, 1, 0], 1], 'the vendor is out before the rejection arrives')]
    #[TestWith([[1, 0], 0], 'the rejection arrives before the vendor is out')]
    public function testARejectionBesideAnOutVendorIsPublishedAndReworkedWithoutASubstitute(array $deliveries, int $waits): void
    {
        $vendor = new OwnModelOutForRole(new VerdictPerRole([self::REJECTING => $this->rejection()]), [self::OUT]);
        $round = $this->startedRound();

        self::assertSame($waits, $this->waitsWhileDelivering($deliveries, $vendor));
        $this->fixture->judge($vendor)($this->fixture->judgings()[0]);
        self::assertNull($this->owedRework());
        self::getContainer()->get(PublishVerdictHandler::class)(new PublishVerdict($round));

        self::assertSame(['failure'], array_column(array_column($this->github->writes, 1), 'state'));
        self::assertSame(OwedRework::SentBack, $this->owedRework());
        self::assertStringStartsWith("rework accepted: run 1 of 3\nrework input assembled: 1 findings in the act list, 0 other reviews, 0 failed checks\n", $this->rework());
        self::assertSame([], $vendor->substituted);
        self::assertNotContains(LedgerEventKind::CatchUpOwed, $this->fixture->ledgerKinds());
        self::assertSame([$this->main, $this->head], [$this->git->tipOf('main'), $this->git->tipOf(self::BRANCH)]);
    }

    protected function setUp(): void
    {
        foreach (self::RECORDINGS as $name => $file) {
            $_SERVER[$name] = $_ENV[$name] = dirname(__DIR__, 3).'/Build/Fixtures/'.$file;
        }

        $this->git = new MergeScenario();
        $this->main = $this->git->tipOf('main');
        $this->head = $this->git->branch(self::BRANCH, 'src/Thing.php', "<?php\n\nreturn 1;\n");
        $this->github = new ScriptedGitHub();
        self::bootKernel();
        self::getContainer()->set(GitHubForge::class, $this->github->forge());
        self::getContainer()->set(PushedHeadSizing::class, new WithinTheSizeLimit());
        $this->fixture = new RoundFixture(self::getContainer());
        // After the fixture, because it empties the database into the mapping's own schema.
        $this->migrateAnEmptyDatabase();
        $this->recordTheOpenedPullRequest();
    }

    protected function tearDown(): void
    {
        $this->git->remove();
        foreach (array_keys(self::RECORDINGS) as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
        }

        parent::tearDown();
    }

    private function rejection(): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('A', Severity::P2, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, 'The task asks for the guard.', null)], [], []);
    }

    private function startedRound(): string
    {
        $sample = $this->fixture->commandFor(self::PULL, 2);
        $this->git->work->checkout(self::BRANCH);
        $subject = new ReviewSubject(self::PROJECT, $this->git->work->path, RoundFixture::TASK, $this->git->work->diff($this->main, $this->head));
        $identity = new VerdictIdentity(new CommitRange(new CommitId($this->main), new CommitId($this->head)), $sample->target->identity->terms);

        return $this->fixture->startHandlerOn($this->fixture->bus)(new RunReviewRound(new ReviewTarget($subject, $identity), $sample->panel, $sample->round));
    }

    /**
     * @param list<int> $deliveries
     */
    private function waitsWhileDelivering(array $deliveries, OwnModelOutForRole $vendor): int
    {
        $waits = 0;
        foreach ($deliveries as $reviewer) {
            try {
                $this->fixture->deliver($this->fixture->bus->messages[$reviewer], $vendor);
            } catch (AwaitingReviewerAnswers) {
                ++$waits;
            }
        }

        return $waits;
    }

    private function owedRework(): ?OwedRework
    {
        return self::getContainer()->get(SentBackHead::class)->reworkOwedOn(self::PROJECT, new OpenChange(new ChangeId(self::PULL), new CommitId($this->head), $this->fixture->clock->now()));
    }

    // Under the task's start lock, so the accepted rework ends at its task step instead of starting a build job.
    private function rework(): string
    {
        $lock = self::getContainer()->get(LockFactory::class)->createLock(new BuildRun(self::PROJECT, 42, 'held')->startLockKey(), ttl: null);
        self::assertTrue($lock->acquire(false));

        try {
            $console = $this->console();
            $console->run(['command' => 'intakt:build:rework', 'project' => self::PROJECT, 'number' => '7', '--remote' => $this->git->remote, '--directory' => $this->git->remote.'-clone', '--image' => 'intakt-job-alpha:1']);

            return $console->getDisplay(true);
        } finally {
            $lock->release();
        }
    }

    private function console(): ApplicationTester
    {
        $application = new Application(self::$kernel ?? self::fail('The kernel is booted in setUp().'));
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    private function migrateAnEmptyDatabase(): void
    {
        EmptyDatabase::in(self::getContainer());
        $console = $this->console();
        $console->run(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $console->assertCommandIsSuccessful($console->getDisplay());
        // Closed, because MySQL and MariaDB commit at every DDL statement, which leaves the migrations' transactions counted as open.
        self::getContainer()->get('doctrine.dbal.default_connection')->close();
    }

    // The rows a build of this install and the watcher leave behind, because the publication and the rework both ask them whose pull request it is.
    private function recordTheOpenedPullRequest(): void
    {
        $rows = [
            [LedgerEventKind::ChangeOpened, ['project' => self::PROJECT, 'branch' => self::BRANCH, 'head' => $this->head, 'change' => self::PULL, 'opening' => Opening::Created->value]],
            [LedgerEventKind::BuildStepEnded, ['project' => self::PROJECT, 'task' => '42', 'run' => 'run-1', 'step' => 'pull_request', 'outcome' => 'passed', 'change' => self::PULL]],
            [LedgerEventKind::ChangeHandedToIntakt, ['project' => self::PROJECT, 'change' => self::PULL, 'head' => $this->head]],
        ];

        foreach ($rows as [$kind, $payload]) {
            self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
        }
    }
}
