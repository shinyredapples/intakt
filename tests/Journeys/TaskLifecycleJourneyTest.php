<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Tests\Journeys\Support\InstanceDatabase;
use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\ScriptedForge;
use Intakt\Tests\Journeys\Support\TaskInstall;
use Intakt\Tests\Journeys\Support\TaskRemote;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

#[CoversNothing]
#[Group('journeys')]
final class TaskLifecycleJourneyTest extends JourneyTestCase
{
    // Below the 60 seconds of a console call, because the worker must end by itself before the call is killed.
    private const int WORKER_SECONDS = 40;

    private ?TaskInstall $install = null;

    /** @var list<string> */
    private array $mainBefore = [];

    public function testATaskIsPickedItsBuildPassesAndItsPullRequestOpens(): void
    {
        $this->step('set up the install', $this->setUpTheInstall(...));
        $this->step('the task is picked', $this->pickTheTask(...));
        $this->step('the build passes', $this->passTheBuild(...));
        $this->step('the pull request is opened', $this->openThePullRequest(...));
    }

    protected function tearDown(): void
    {
        if ($this->install instanceof TaskInstall) {
            new Filesystem()->remove($this->install->folder);
        }
    }

    protected function journey(): string
    {
        return 'a task picked, built and opened for review';
    }

    private function setUpTheInstall(): void
    {
        self::assertStringContainsString('[OK]', $this->console(['doctrine:migrations:migrate']));
        $this->install = new TaskInstall(sys_get_temp_dir().'/intakt-journey-'.bin2hex(random_bytes(6)));
        $this->install->prepare();
        $this->mainBefore = $this->install->remote()->lines('rev-parse', 'main');
        $this->rebuildContainer($this->install->variables());
    }

    private function pickTheTask(): void
    {
        $order = $this->console(['intakt:queue:show', TaskInstall::PROJECT], $this->variables());

        self::assertStringContainsString('1. #'.TaskInstall::ISSUE.' '.TaskInstall::ISSUE_TITLE, $order);

        $this->console(['intakt:lanes:fill', TaskInstall::PROJECT], $this->variables());
        $this->runOneQueuedMessage($this->variables(), self::WORKER_SECONDS);

        self::assertSame(1, $this->queuedBuilds(), 'the fill queued no build of the task');
    }

    private function passTheBuild(): void
    {
        $this->runOneQueuedMessage($this->variables(), self::WORKER_SECONDS);

        $this->assertStepsPassed('task', 'mirror', 'clone', 'build_job', 'hand_back_check', 'pre_push_check');
    }

    private function openThePullRequest(): void
    {
        $this->assertStepsPassed('push', 'pull_request');
        $events = $this->console(['intakt:ledger:events'], $this->variables());

        self::assertStringContainsString('branch_pushed', $events);
        self::assertStringContainsString('change_opened', $events);
        self::assertStringContainsString(ScriptedForge::PULL_REQUEST, str_replace('\/', '/', $events));
        self::assertSame(
            [['head' => TaskInstall::BRANCH, 'base' => 'main', 'title' => TaskRemote::TITLE]],
            array_map(static fn (array $request): array => ['head' => $request['head'], 'base' => $request['base'], 'title' => $request['title']], ScriptedForge::requestsIn($this->install()->folder)),
        );
        $this->assertTheChangeIsOnItsBranchOnly();
    }

    /**
     * @return array<string, string>
     */
    private function variables(): array
    {
        return $this->install()->variables();
    }

    private function install(): TaskInstall
    {
        return $this->install ?? self::fail('the install was not set up');
    }

    private function queuedBuilds(): int
    {
        // From the variable, because bin/instance names the instance's database to the journey too.
        $database = str_replace('sqlite:///', '', (string) getenv('DATABASE_URL'));

        return InstanceDatabase::at($database, new PhpSerializer())->queued(BuildClaimedTask::class);
    }

    // From the instance's task page, because that is where the user sees how each step ended.
    private function assertStepsPassed(string ...$steps): void
    {
        $this->restartTheDashboard();
        $page = $this->visit('/tasks/'.TaskInstall::PROJECT.'/'.TaskInstall::ISSUE);

        foreach ($steps as $step) {
            self::assertStringContainsStringIgnoringCase('passed', $page->filter('#step-'.$step)->text('the page shows no such step'), 'the step '.$step.' did not pass');
        }
    }

    private function assertTheChangeIsOnItsBranchOnly(): void
    {
        $remote = $this->install()->remote();

        self::assertSame([TaskRemote::FILE], $remote->lines('diff', '--name-only', 'main', TaskInstall::BRANCH));
        self::assertSame($this->mainBefore, $remote->lines('rev-parse', 'main'), 'main moved before the pull request was merged');
    }
}
