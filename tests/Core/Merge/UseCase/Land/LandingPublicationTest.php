<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\Land;

use Closure;
use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\UseCase\PushBranch\MergeMainIntoBranch;
use Intakt\Core\Merge\Contract\MergeLeftUnlanded;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Core\Merge\UseCase\Land\LandingHeld;
use Intakt\Core\Merge\UseCase\Land\LandingReadiness;
use Intakt\Core\Merge\UseCase\Land\MergedHead;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Tests\Core\Git\UseCase\PushBranch\MergeScenario;
use Intakt\Tests\Core\Merge\LandingRig;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;

// Real git on a bare remote behind recorded forge answers, because only the remote's own branches show what a landing pushed, how often, and when main moved (test_fixpass_git.py).
#[Group('persistence')]
#[CoversClass(LandHandler::class)]
#[CoversClass(MergedHead::class)]
#[UsesClass(LandingReadiness::class)]
#[UsesClass(LandingSlots::class)]
#[UsesClass(LandingHeld::class)]
#[UsesClass(MergeLeftUnlanded::class)]
#[UsesClass(MergeMainIntoBranch::class)]
#[UsesClass(BranchMerge::class)]
#[UsesClass(PreparedMerge::class)]
#[UsesClass(MainConflicts::class)]
final class LandingPublicationTest extends KernelTestCase
{
    private LandingRig $rig;

    private MergeScenario $scenario;

    public function testACleanMergeIsPushedToTheBranchAndLeavesMainWhereItWas(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $main = $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->hand('alpha', '7', $head);

        self::assertNotNull($this->rig->deliver(new Land('alpha', '7', $head, 1)));

        $merged = $this->scenario->tipOf('task');
        self::assertSame([$head, $main], $this->scenario->parentsOf($merged));
        self::assertSame([$merged, $main], [$this->rig->slots()->holderOf('alpha')?->merged, $this->scenario->tipOf('main')]);
    }

    // Both heads and each CI answer in a forced order, because only that shows the second branch untouched until the first landing ended.
    public function testTwoHeadsReadyAtOnceLandOneAfterTheOtherWithOneMergeOfMainEach(): void
    {
        $first = $this->scenario->branch('task', 'b.txt', "two\n");
        $second = $this->scenario->branch('other', 'd.txt', "four\n");
        $main = $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->world->pullBranches['8'] = 'other';
        $this->rig->hand('alpha', '7', $first);
        $this->rig->hand('alpha', '8', $second);
        [$landFirst, $landSecond] = [new Land('alpha', '7', $first, 1), new Land('alpha', '8', $second, 2)];

        self::assertNotNull($this->rig->deliver($landFirst));
        self::assertNull($this->rig->deliver($landSecond));
        self::assertSame(['7', ['8'], $second], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha'), $this->scenario->tipOf('other')]);

        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        self::assertNull($this->rig->deliver($landFirst));
        $firstMerged = $this->scenario->tipOf('task');
        self::assertSame(['8', $firstMerged], [$this->rig->holderOf('alpha'), $this->scenario->tipOf('main')]);

        $this->rig->world->mergedCi = [CiRunState::Unfinished];
        self::assertNotNull($this->rig->deliver($landSecond));
        $this->rig->world->mergedCi = [CiRunState::Succeeded];
        self::assertNull($this->rig->deliver($landSecond));

        self::assertSame([[$first, $main], [$second, $firstMerged]], [$this->scenario->parentsOf($firstMerged), $this->scenario->parentsOf($this->scenario->tipOf('other'))]);
        self::assertSame([2, 2], [count($this->rig->world->prepared), count($this->rig->world->published)]);
        self::assertSame([
            'landing_slot_taken alpha 7',
            'landing_merge_prepared alpha 7',
            'landing_attempted alpha 7',
            'head_landed alpha 7',
            'landing_slot_released alpha 7 merged',
            'landing_slot_taken alpha 8',
            'landing_merge_prepared alpha 8',
            'landing_attempted alpha 8',
            'head_landed alpha 8',
            'landing_slot_released alpha 8 merged',
        ], $this->rig->lines());
    }

    // Main stays after the failure, so the second head has to merge the very commit the first one merged.
    public function testFailedCiOnTheFirstMergedHeadLandsTheSecondHeadWithItsOwnMergeOfMain(): void
    {
        [$first, $second, $main] = $this->handTwoHeadsBehindMain();
        $landFirst = $this->lastQueuedJob();
        self::assertNotNull($this->deliverWithCi($landFirst, CiRunState::Unfinished));
        $firstMerged = $this->scenario->tipOf('other');

        self::assertNull($this->deliverWithCi($landFirst, CiRunState::Failed));
        self::assertSame(['7', [], $second, $main], [$this->rig->holderOf('alpha'), $this->rig->waitingIn('alpha'), $this->scenario->tipOf('task'), $this->scenario->tipOf('main')]);

        $landSecond = $this->lastQueuedJob();
        self::assertNotNull($this->deliverWithCi($landSecond, CiRunState::Unfinished));
        self::assertNull($this->deliverWithCi($landSecond, CiRunState::Succeeded));

        self::assertSame([[$first, $main], [$second, $main]], [$this->scenario->parentsOf($firstMerged), $this->scenario->parentsOf($this->scenario->tipOf('task'))]);
        self::assertSame([2, 2, $firstMerged, $this->scenario->tipOf('task')], [count($this->rig->world->prepared), $this->rig->world->publications, $this->scenario->tipOf('other'), $this->scenario->tipOf('main')]);
        self::assertEquals([new MergeLeftUnlanded('alpha', '8', $firstMerged)], $this->rig->unlanded);
        self::assertSame([
            'landing_slot_taken alpha 8',
            'landing_merge_prepared alpha 8',
            'landing_slot_released alpha 8 merged_head_ci_failed',
            'landing_slot_taken alpha 7',
            'landing_merge_prepared alpha 7',
            'landing_attempted alpha 7',
            'head_landed alpha 7',
            'landing_slot_released alpha 7 merged',
        ], $this->rig->lines());
    }

    // Green CI at the second delivery, because a job that still acted for its ended turn would then hand its head off.
    public function testAJobDeliveredAgainAfterItsMergedHeadFailedLeavesTheNextHolderAndBothBranchesAlone(): void
    {
        $this->handTwoHeadsBehindMain();
        $failed = $this->lastQueuedJob();
        $this->deliverWithCi($failed, CiRunState::Failed);
        $before = $this->stateOfBothHeads();

        self::assertNull($this->deliverWithCi($failed, CiRunState::Succeeded));

        self::assertSame($before, $this->stateOfBothHeads());
        self::assertSame('7', $this->rig->holderOf('alpha'));
    }

    public function testAJobDeliveredAgainThroughPendingAndGreenCiMovesTheBranchOnce(): void
    {
        $job = $this->handAHeadBehindMain();
        self::assertNotNull($this->rig->deliver($job));
        [$merged, $updates] = [$this->scenario->tipOf('task'), $this->scenario->updatesOf('task')];

        self::assertNotNull($this->deliverWithCi($job, CiRunState::Queued));
        self::assertNotNull($this->deliverWithCi($job, CiRunState::Unfinished));
        self::assertNull($this->deliverWithCi($job, CiRunState::Succeeded));
        self::assertNull($this->deliverWithCi($job, CiRunState::Succeeded));

        self::assertSame([$merged, $updates], [$this->scenario->tipOf('task'), $this->scenario->updatesOf('task')]);
        self::assertSame([1, 1], [count($this->rig->world->prepared), $this->rig->world->publications]);
        self::assertSame(['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7', 'landing_attempted alpha 7', 'head_landed alpha 7', 'landing_slot_released alpha 7 merged'], $this->rig->lines());
    }

    // Moved forward onto a commit that still holds the approved head, because a check for lost commits alone would let the push through (test_fixpass_git.py).
    public function testABranchThatMovedForwardAfterTheMergeWasPreparedIsNotOverwrittenAndLosesTheSlot(): void
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->hand('alpha', '7', $head);
        $newer = null;
        $this->rig->world->publishing = function (PreparedMerge $merge) use (&$newer): void {
            $newer = $this->scenario->commitOn('task', 'e.txt', "five\n");
            $this->scenario->merges()->publish($merge, $this->scenario->remote);
        };

        self::assertNull($this->rig->deliver(new Land('alpha', '7', $head, 1)));

        self::assertSame($newer, $this->scenario->tipOf('task'));
        self::assertSame(['landing_slot_taken alpha 7', 'landing_merge_prepared alpha 7', 'landing_refused alpha 7 merge_not_published', 'landing_slot_released alpha 7 no_longer_ready'], $this->rig->lines());
    }

    public function testAMergeTheForgeShowsAfterTheJobDiedIsNeitherMergedNorPushedAgain(): void
    {
        $job = $this->handAHeadBehindMain();
        $this->dieAfterThePush($job, $this->rig->world->showOnThePullRequest(...));
        $pushed = $this->scenario->tipOf('task');

        self::assertNotNull($this->rig->deliver($job));

        self::assertSame([$pushed, $pushed], [$this->scenario->tipOf('task'), $this->rig->slots()->holderOf('alpha')?->merged]);
        self::assertSame([1, 1], [count($this->rig->world->prepared), $this->rig->world->publications]);
    }

    // The forge still shows the approved head, so the job has to ask for the push again and only the remote's own log shows that the branch did not move twice.
    public function testAMergeTheForgeDoesNotShowYetIsAskedForAgainWithoutMovingTheBranchTwice(): void
    {
        $job = $this->handAHeadBehindMain();
        $this->dieAfterThePush($job, static function (): void {});
        [$pushed, $updates] = [$this->scenario->tipOf('task'), $this->scenario->updatesOf('task')];

        self::assertNotNull($this->rig->deliver($job));

        self::assertSame([$pushed, $updates], [$this->scenario->tipOf('task'), $this->scenario->updatesOf('task')]);
        self::assertSame([1, 2], [count($this->rig->world->prepared), $this->rig->world->publications]);
    }

    protected function setUp(): void
    {
        $this->rig = new LandingRig(self::getContainer());
        $this->scenario = new MergeScenario();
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

    // The higher number first, because the slot goes by the hand-off and not by the pull request's number.
    /**
     * @return array{string, string, string}
     */
    private function handTwoHeadsBehindMain(): array
    {
        $first = $this->scenario->branch('other', 'd.txt', "four\n");
        $second = $this->scenario->branch('task', 'b.txt', "two\n");
        $main = $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->world->pullBranches['8'] = 'other';
        $this->rig->hand('alpha', '8', $first);
        $this->rig->hand('alpha', '7', $second);

        return [$first, $second, $main];
    }

    // Taken from the queue instead of built by the test, because only that shows the hand-off queued the next head's job itself.
    private function lastQueuedJob(): Land
    {
        return array_last($this->rig->queued) ?? self::fail('No landing job is queued.');
    }

    private function deliverWithCi(Land $job, CiRunState $state): ?LandingHeld
    {
        $this->rig->world->mergedCi = [$state];

        return $this->rig->deliver($job);
    }

    /**
     * @return array{string, string, int, int, list<string>}
     */
    private function stateOfBothHeads(): array
    {
        return [$this->scenario->tipOf('other'), $this->scenario->tipOf('task'), count($this->rig->world->prepared), $this->rig->world->publications, $this->rig->lines()];
    }

    private function handAHeadBehindMain(): Land
    {
        $head = $this->scenario->branch('task', 'b.txt', "two\n");
        $this->scenario->commitOn('main', 'c.txt', "three\n");
        $this->rig->hand('alpha', '7', $head);

        return new Land('alpha', '7', $head, 1);
    }

    // An exception no step expects, because it ends the job right after the push as a killed worker would.
    /**
     * @param Closure(PreparedMerge): void $forge
     */
    private function dieAfterThePush(Land $job, Closure $forge): void
    {
        $publishing = $this->rig->world->publishing;
        $this->rig->world->publishing = function (PreparedMerge $merge) use ($forge): never {
            $this->scenario->merges()->publish($merge, $this->scenario->remote);
            $forge($merge);

            throw new RuntimeException('killed');
        };

        try {
            $this->rig->deliver($job);
            self::fail('The job must stop after the push.');
        } catch (RuntimeException $killed) {
            self::assertSame('killed', $killed->getMessage());
        }

        $this->rig->world->publishing = $publishing;
    }
}
