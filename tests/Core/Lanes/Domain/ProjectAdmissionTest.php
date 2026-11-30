<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\Candidate;
use Intakt\Core\Lanes\Domain\ProjectAdmission;
use Intakt\Plugin\WorkSource\Contract\Task;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProjectAdmission::class)]
#[UsesClass(Candidate::class)]
final class ProjectAdmissionTest extends TestCase
{
    public function testAProjectBelowItsWeeklyShareGetsTheSlotBeforeOneAboveIt(): void
    {
        $admission = new ProjectAdmission(['alpha' => 50, 'beta' => 50]);

        $first = $admission->first([$this->fresh('alpha'), $this->fresh('beta')], ['alpha' => 2, 'beta' => 1]);

        self::assertSame('beta', $first?->project);
    }

    public function testTheSharesWeighTheStartsSoALargerShareMayStartMore(): void
    {
        $admission = new ProjectAdmission(['alpha' => 75, 'beta' => 25]);

        $first = $admission->first([$this->fresh('alpha'), $this->fresh('beta')], ['alpha' => 2, 'beta' => 1]);

        self::assertSame('alpha', $first?->project);
    }

    public function testAProjectWithNothingToBuildLeavesItsShareToTheOtherProject(): void
    {
        $admission = new ProjectAdmission(['alpha' => 90, 'beta' => 10]);

        $first = $admission->first([$this->fresh('beta')], ['beta' => 5]);

        self::assertSame('beta', $first?->project);
    }

    public function testAnUrgentTaskTakesTheFreeSlotBeforeTheShareOrder(): void
    {
        $admission = new ProjectAdmission(['alpha' => 90, 'beta' => 10]);

        $first = $admission->first([$this->fresh('alpha'), $this->fresh('beta', TaskPriority::Urgent)], ['beta' => 3]);

        self::assertSame('beta', $first?->project);
    }

    public function testAnUrgentReworkGoesBeforeAnUrgentNewTaskOfAProjectFurtherBelowItsShare(): void
    {
        $admission = new ProjectAdmission(['alpha' => 50, 'beta' => 50]);

        $first = $admission->first([$this->fresh('alpha', TaskPriority::Urgent), $this->rework('beta', TaskPriority::Urgent)], ['beta' => 3]);

        self::assertSame('beta', $first?->project);
    }

    public function testAnUrgentReworkGoesBeforeAHighRework(): void
    {
        $admission = new ProjectAdmission(['alpha' => 50, 'beta' => 50]);

        $first = $admission->first([$this->rework('alpha', TaskPriority::High), $this->rework('beta', TaskPriority::Urgent)], ['beta' => 3]);

        self::assertSame('beta', $first?->project);
    }

    public function testANormalReworkInAProjectWithASmallShareGoesBeforeAnUrgentNewTaskInAProjectWithALargeOne(): void
    {
        $admission = new ProjectAdmission(['alpha' => 90, 'beta' => 10]);

        $first = $admission->first([$this->fresh('alpha', TaskPriority::Urgent), $this->rework('beta', TaskPriority::Normal)], ['beta' => 4]);

        self::assertSame('beta', $first?->project);
    }

    public function testReworksOfTheSameGroupFollowTheShares(): void
    {
        $admission = new ProjectAdmission(['alpha' => 50, 'beta' => 50]);

        $first = $admission->first([$this->rework('alpha', TaskPriority::Low), $this->rework('beta', TaskPriority::High)], ['beta' => 1]);

        self::assertSame('alpha', $first?->project);
    }

    public function testAProjectAtShareZeroIsNeverAdmittedEvenWithUrgentWork(): void
    {
        $admission = new ProjectAdmission(['alpha' => 0]);

        self::assertNull($admission->first([$this->rework('alpha', TaskPriority::Urgent)], []));
    }

    public function testAProjectWithoutAShareIsNeverAdmitted(): void
    {
        $admission = new ProjectAdmission(['alpha' => 20]);

        self::assertNull($admission->first([$this->fresh('beta')], []));
    }

    public function testOnlyProjectsWithAShareAboveZeroAreAskedForWork(): void
    {
        $admission = new ProjectAdmission(['alpha' => 0, 'beta' => 1, 'gamma' => 100]);

        self::assertSame(['beta', 'gamma'], $admission->projectsThatBuild());
    }

    public function testEqualUseGoesToTheLargerShare(): void
    {
        $admission = new ProjectAdmission(['alpha' => 40, 'beta' => 60]);

        $first = $admission->first([$this->fresh('alpha'), $this->fresh('beta')], ['alpha' => 2, 'beta' => 3]);

        self::assertSame('beta', $first?->project);
    }

    public function testEqualUseAndEqualSharesGoToTheFirstProjectByNameWhateverOrderTheyCameIn(): void
    {
        $admission = new ProjectAdmission(['beta' => 20, 'alpha' => 20]);

        $first = $admission->first([$this->fresh('beta'), $this->fresh('alpha')], []);

        self::assertSame('alpha', $first?->project);
    }

    public function testProjectNamesThatLookLikeNumbersAreComparedAsText(): void
    {
        $admission = new ProjectAdmission(['9' => 20, '10' => 20]);

        $first = $admission->first([$this->fresh('9'), $this->fresh('10')], []);

        self::assertSame('10', $first?->project);
        self::assertSame(['9', '10'], $admission->projectsThatBuild());
    }

    public function testNoCandidateAdmitsNothing(): void
    {
        self::assertNull(new ProjectAdmission(['alpha' => 20])->first([], []));
    }

    private function fresh(string $project, TaskPriority $priority = TaskPriority::Normal): Candidate
    {
        return new Candidate($project, new Task(7, 'Task', null, null, $priority));
    }

    private function rework(string $project, TaskPriority $priority): Candidate
    {
        return new Candidate($project, new Task(8, 'Rework', 42, 'feat/8-rework', $priority));
    }
}
