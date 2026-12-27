<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ListProtectedChanges;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ProtectedHeadsOfMirrors;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\UseCase\DecideRound\DecideRoundHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdictHandler;
use Intakt\Core\Review\UseCase\ReviewChange\RoundDecision;
use Intakt\Core\Review\UseCase\RunReviewRound\AwaitingReviewerAnswers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRound;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\Opening;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubForge;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Core\Review\UseCase\PublishVerdict\ReadinessWorld;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

// On the tables the migrations build, with a head on a bare remote and scripted reviewers, because only the whole path shows that a round a substitute completed leaves nothing that holds a handed head back; the landing's checks are scripted green, whatever status the round published (test_gpt_substitute.py).
#[Group('persistence')]
#[CoversClass(RoundDecision::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[UsesClass(DecideRoundHandler::class)]
#[UsesClass(PublishVerdictHandler::class)]
#[UsesClass(LandHandler::class)]
final class SubstitutedRoundLandsTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string BRANCH = 'feat/7';
    private const string OUT = 'Look at part 1.';

    private RoundFixture $fixture;
    private LandingRig $rig;
    private MergeScenario $git;
    private ScriptedGitHub $github;
    private string $main;
    private string $head;

    public function testASubstitutesApprovalCompletesTheUnanimousPanelAndTheHandedHeadLandsWithOneCatchUpOwed(): void
    {
        $vendor = new OwnModelOutForRole(new VerdictPerRole(), [self::OUT]);

        $round = $this->publishedRoundReviewedBy($vendor);

        self::assertSame([self::OUT], $vendor->substituted);
        self::assertSame(['approve', 'approve'], $this->countedVotesOf($round));
        self::assertSame([['POST https://api.github.com/repos/acme/widgets/statuses/'.$this->head, 'success']], $this->statuses());

        $this->landTheApprovedHead();

        self::assertNotSame($this->main, $this->head);
        self::assertSame($this->head, $this->git->tipOf('main'));
        self::assertSame([$this->head], $this->landedHeads());
        $this->assertOneCatchUpIsOwedFor($round);
    }

    public function testASubstitutesRequestForChangesRejectsAPanelWhoseOtherReviewerApproved(): void
    {
        $vendor = new OwnModelOutForRole(new VerdictPerRole([self::OUT => $this->rejection()]), [self::OUT]);

        $round = $this->publishedRoundReviewedBy($vendor);

        self::assertSame([self::OUT], $vendor->substituted);
        self::assertSame(['changes', 'approve'], $this->countedVotesOf($round));
        self::assertSame([['POST https://api.github.com/repos/acme/widgets/statuses/'.$this->head, 'failure']], $this->statuses());
        $this->assertOneCatchUpIsOwedFor($round);
    }

    protected function setUp(): void
    {
        $this->git = new MergeScenario();
        $this->main = $this->git->tipOf('main');
        $this->head = $this->git->branch(self::BRANCH, 'src/Thing.php', "<?php\n\nreturn 1;\n");
        $this->github = new ScriptedGitHub();
        self::bootKernel();
        self::getContainer()->set(GitHubForge::class, $this->github->forge());
        // Answers that no dependency bot opened the pull request, because an approved head without protected paths is published only once its author is read.
        self::getContainer()->set(ChangeAuthorship::class, new ReadinessWorld());
        $protected = $this->protectedHeads();
        self::getContainer()->set(ProtectedHeads::class, $protected);
        $this->rig = new LandingRig(self::getContainer());
        $this->fixture = new RoundFixture(self::getContainer());
        // After both fixtures, because each empties the database into the mapping's own schema.
        $this->migrateAnEmptyDatabase();
        $this->recordTheOpenedPullRequest();
        $this->rig->world->pullBranch = self::BRANCH;
        $this->rig->world->mainTip = fn (): string => $this->git->tipOf('main');
        $this->rig->world->preparing = fn (BranchMerge $merge): PreparedMerge|MainConflicts => $this->git->merges()->prepare($merge, $this->git->remote);
        $this->rig->world->protecting = $protected->ofLanding(...);
        $this->rig->world->movingMain = fn (BranchMerge $landing): MainStanding => $this->git->advances()->advance($landing, $this->git->remote);
    }

    protected function tearDown(): void
    {
        $this->git->remove();
        parent::tearDown();
    }

    // Over the scenario's own mirror, because a head whose paths cannot be read counts as protected and waits for the owner.
    private function protectedHeads(): ProtectedHeadsOfMirrors
    {
        $this->git->fetchIntoTheMirror(self::BRANCH);

        return new ProtectedHeadsOfMirrors(new ListProtectedChanges(new ChangedPaths(new HardenedGit())), $this->git->mirrors(), [MergeScenario::PROJECT => ['bin/']]);
    }

    // The out reviewer comes first and comes back after the other answered, because a substitute is asked only then.
    private function publishedRoundReviewedBy(OwnModelOutForRole $vendor): string
    {
        $round = $this->startedRound();
        [$out, $other] = $this->fixture->bus->messages;

        try {
            $this->fixture->deliver($out, $vendor);
            self::fail('A substitute was asked before the other reviewer answered.');
        } catch (AwaitingReviewerAnswers) {
        }

        $this->fixture->deliver($other, $vendor);
        self::assertSame([], $vendor->substituted);
        $this->fixture->deliver($out, $vendor);
        $this->fixture->judge($vendor)($this->fixture->judgings()[0]);
        self::getContainer()->get(PublishVerdictHandler::class)(new PublishVerdict($round));

        return $round;
    }

    private function startedRound(): string
    {
        $sample = $this->fixture->commandFor(self::PULL, 2);
        $this->git->work->checkout(self::BRANCH);
        $subject = new ReviewSubject(MergeScenario::PROJECT, $this->git->work->path, RoundFixture::TASK, $this->git->work->diff($this->main, $this->head));
        $identity = new VerdictIdentity(new CommitRange(new CommitId($this->main), new CommitId($this->head)), $sample->target->identity->terms);

        return $this->fixture->startHandlerOn($this->fixture->bus)(new RunReviewRound(new ReviewTarget($subject, $identity), $sample->panel, $sample->round));
    }

    // Looked up by reviewer id, because the quorum counts a vote only under the seat it was given for.
    /**
     * @return list<mixed>
     */
    private function countedVotesOf(string $round): array
    {
        $judged = $this->payloads(LedgerEventKind::JudgeDone);
        self::assertSame([$round], array_column($judged, 'round'));
        $votes = $judged[0]['votes'];
        self::assertIsArray($votes);
        self::assertCount(2, $votes);

        return array_map(static fn (string $reviewer): mixed => $votes[$reviewer] ?? null, $this->reviewerIds());
    }

    /**
     * @return list<array<mixed>>
     */
    private function payloads(LedgerEventKind $kind): array
    {
        $payloads = [];
        foreach ($this->fixture->ledger()->readOfKind($kind) as $recorded) {
            $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    /**
     * @return list<string>
     */
    private function reviewerIds(): array
    {
        return [$this->fixture->bus->messages[0]->reviewerId, $this->fixture->bus->messages[1]->reviewerId];
    }

    /**
     * @return list<array{string, mixed}>
     */
    private function statuses(): array
    {
        $statuses = array_filter($this->github->writes, static fn (array $write): bool => str_contains($write[0], '/statuses/'));

        return array_values(array_map(static fn (array $write): array => [$write[0], $write[1]['state'] ?? null], $statuses));
    }

    // Handed over as `intakt:lanes:land` hands a head a person checked, because nothing hands an approved head to landing by itself yet.
    private function landTheApprovedHead(): void
    {
        $this->rig->hand(MergeScenario::PROJECT, self::PULL, $this->head);
        self::assertCount(1, $this->rig->queued);

        self::assertNull($this->rig->deliver($this->rig->queued[0]));
    }

    /**
     * @return list<mixed>
     */
    private function landedHeads(): array
    {
        return array_column($this->payloads(LedgerEventKind::HeadLanded), 'head');
    }

    private function assertOneCatchUpIsOwedFor(string $round): void
    {
        self::assertSame([[
            'round' => $round,
            'reviewer' => $this->reviewerIds()[0],
            'role' => 'role-1',
            'tier' => 'standard',
            'substitute' => 'openai',
            'model' => RoundFixture::SUBSTITUTE_MODEL,
        ]], $this->payloads(LedgerEventKind::CatchUpOwed));
    }

    private function rejection(): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('A', Severity::P2, 'src/Thing.php', 3, null, 'Fix the guard.', FixableBy::Developer, false, 'The task asks for the guard.', null)], [], []);
    }

    private function migrateAnEmptyDatabase(): void
    {
        EmptyDatabase::in(self::getContainer());
        $application = new Application(self::$kernel ?? self::fail('The kernel is booted in setUp().'));
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);
        $console->run(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $console->assertCommandIsSuccessful($console->getDisplay());
        // Closed, because MySQL and MariaDB commit at every DDL statement, which leaves the migrations' transactions counted as open.
        $this->rig->connection()->close();
    }

    // The rows a build of this install and the watcher leave behind, because the publication asks them whose pull request it is.
    private function recordTheOpenedPullRequest(): void
    {
        $rows = [
            [LedgerEventKind::ChangeOpened, ['project' => MergeScenario::PROJECT, 'branch' => self::BRANCH, 'head' => $this->head, 'change' => self::PULL, 'opening' => Opening::Created->value]],
            [LedgerEventKind::ChangeHandedToIntakt, ['project' => MergeScenario::PROJECT, 'change' => self::PULL, 'head' => $this->head]],
        ];

        foreach ($rows as [$kind, $payload]) {
            self::assertTrue($this->fixture->ledger()->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
        }
    }
}
