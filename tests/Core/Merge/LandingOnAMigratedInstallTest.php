<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ChangedPaths;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ListProtectedChanges;
use Intakt\Core\Git\UseCase\ListProtectedChanges\ProtectedHeadsOfMirrors;
use Intakt\Core\Merge\Domain\LandedBranchDecision;
use Intakt\Core\Merge\Infrastructure\LandingAttempts;
use Intakt\Core\Merge\UseCase\FinishLanding\FinishLandingHandler;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\MergedHead;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

// On the tables the migrations build, because the attempts are written by plain statements that a schema made from the mapping cannot prove for an install.
#[Group('persistence')]
#[CoversClass(LandHandler::class)]
#[CoversClass(MergedHead::class)]
#[CoversClass(FinishLandingHandler::class)]
#[CoversClass(LandingAttempts::class)]
final class LandingOnAMigratedInstallTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private LandingRig $rig;

    private MergeScenario $scenario;

    public function testAnApprovedHeadBehindMainLandsSignedAndItsAttemptTaskAndBranchAreFinished(): void
    {
        $approved = $this->scenario->branch('intakt/task', 'b.txt', "two\n");
        $before = $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->hand('alpha', self::PULL, $approved);
        $job = new Land('alpha', self::PULL, $approved, 1);
        self::assertNotNull($this->rig->deliver($job));
        $merged = $this->scenario->tipOf('intakt/task');
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        self::assertNull($this->rig->deliver($job));
        $this->rig->world->pullState = BranchChangeState::Merged;
        $forge = new LandedForge(['intakt/task' => $merged], $this->rig->world);

        self::assertNull($this->rig->deliverFinish($this->rig->finishing[0], $forge));

        self::assertSame([$merged, [$approved, $before]], [$this->scenario->tipOf('main'), $this->scenario->parentsOf('main')]);
        self::assertStringContainsString('Good "git" signature for orchestrator', $this->scenario->verifiedSignatureOf('main'));
        self::assertSame(
            [['head' => $merged, 'main_commit' => $before, 'branch' => 'intakt/task', 'main_branch' => 'main', 'identity' => 'app', 'outcome' => MainStanding::Landed->value, 'branch_decision' => LandedBranchDecision::Delete->value]],
            $this->rig->connection()->fetchAllAssociative('SELECT head, main_commit, branch, main_branch, identity, outcome, branch_decision FROM landing_attempt WHERE finished_at IS NOT NULL AND task_done_at IS NOT NULL'),
        );
        self::assertSame(array_map(static fn (string $line): string => sprintf($line, self::PULL), ['landing_slot_taken alpha %s', 'landing_merge_prepared alpha %s', 'landing_attempted alpha %s', 'head_landed alpha %s', 'landing_slot_released alpha %s merged']), $this->rig->lines());
        self::assertSame(['close 12', 'archive intakt/task', 'delete intakt/task'], $forge->writes);
    }

    // The owner's list changes between two deliveries of one job, because the check at the preparation has passed by then and only a look right before the push can see the new entry.
    public function testARecordedMergeWhoseChangedPathBecomesProtectedWhileCiRunsNeverReachesMain(): void
    {
        $approved = $this->scenario->branch('intakt/task', 'b.txt', "two\n");
        $before = $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->protect('c.txt');
        $this->rig->hand('alpha', self::PULL, $approved);
        $job = new Land('alpha', self::PULL, $approved, 1);
        self::assertNotNull($this->rig->deliver($job));
        $merged = $this->rig->slots()->holderOf('alpha')?->mergeOfThisTurn();
        self::assertSame($this->scenario->tipOf('intakt/task'), $merged);

        $this->protect('c.txt', 'b.txt');
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        self::assertNull($this->rig->deliver($job));

        self::assertSame($before, $this->scenario->tipOf('main'));
        self::assertSame(array_map(static fn (string $line): string => sprintf($line, self::PULL), ['landing_slot_taken alpha %s', 'landing_merge_prepared alpha %s', 'landing_refused alpha %s protected_paths', 'landing_slot_released alpha %s no_longer_ready']), $this->rig->lines());
        self::assertNull($this->rig->holderOf('alpha'));
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->migrateAnEmptyDatabase();
        $this->scenario = new MergeScenario();
        $this->rig->world->pullBranch = 'intakt/task';
        $this->rig->world->mainTip = fn (): string => $this->scenario->tipOf('main');
        $this->rig->world->preparing = fn (BranchMerge $merge): PreparedMerge|MainConflicts => $this->scenario->merges()->prepare($merge, $this->scenario->remote);
        $this->rig->world->publishing = fn (PreparedMerge $merge) => $this->scenario->merges()->publish($merge, $this->scenario->remote);
        $this->rig->world->movingMain = fn (BranchMerge $landing): MainStanding => $this->scenario->advances()->advance($landing, $this->scenario->remote);
    }

    protected function tearDown(): void
    {
        $this->scenario->remove();
        parent::tearDown();
    }

    // A new reader each time, because the list is fixed when Intakt starts and only a restart brings a changed one.
    private function protect(string ...$paths): void
    {
        $this->rig->world->protecting = new ProtectedHeadsOfMirrors(new ListProtectedChanges(new ChangedPaths(new HardenedGit())), $this->scenario->mirrors(), ['alpha' => array_values($paths)])->ofLanding(...);
    }

    // On the kernel of the rig, because the migrations must build the database its connection uses.
    private function migrateAnEmptyDatabase(): void
    {
        EmptyDatabase::in(self::getContainer());
        $application = new Application(self::$kernel ?? self::fail('The rig boots the kernel.'));
        $application->setAutoExit(false);
        $console = new ApplicationTester($application);
        $console->run(['command' => 'doctrine:migrations:migrate', '--no-interaction' => true]);
        $console->assertCommandIsSuccessful($console->getDisplay());
        // MySQL and MariaDB commit at every DDL statement, which leaves the migrations' transactions counted as open; the landing would then ask for a savepoint that no longer exists.
        $this->rig->connection()->close();
    }
}
