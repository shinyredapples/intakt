<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Tests\Journeys\Support\InstanceDatabase;
use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\MonotonicSeconds;
use Intakt\Tests\Journeys\Support\ScriptedForge;
use Intakt\Tests\Journeys\Support\ScriptedGitHub;
use Intakt\Tests\Journeys\Support\TaskInstall;
use Intakt\Tests\Journeys\Support\TaskRemote;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

#[CoversNothing]
#[Group('journeys')]
final class TaskLifecycleJourneyTest extends JourneyTestCase
{
    // Below the 60 seconds of a console call, because the worker must end by itself before the call is killed.
    private const int WORKER_SECONDS = 40;
    // Short, because a worker that waits for a delayed message only has to look at the queue again; the message it runs is not cut.
    private const int LOOK_SECONDS = 15;
    // For all the messages one step queues, because the watcher's tick alone takes a minute of the journey's 240 seconds.
    private const int QUEUE_SECONDS = 45;

    private ?TaskInstall $install = null;

    /** @var list<string> */
    private array $mainBefore = [];

    public function testATaskIsPickedItsBuildPassesItsReviewApprovesAndItsChangeLands(): void
    {
        $this->step('set up the install', $this->setUpTheInstall(...));
        $this->step('the task is picked', $this->pickTheTask(...));
        $this->step('the build passes', $this->passTheBuild(...));
        $this->step('the pull request is opened', $this->openThePullRequest(...));
        $round = $this->step('the review approves', $this->approveTheReview(...));
        $this->step('the change lands', fn () => $this->landTheChange($round));
    }

    protected function tearDown(): void
    {
        if ($this->install instanceof TaskInstall) {
            new Filesystem()->remove($this->install->folder);
        }
    }

    protected function journey(): string
    {
        return 'a task picked, built, reviewed and merged';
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

    private function approveTheReview(): string
    {
        $head = $this->install()->passCiOfThePullRequest();
        $variables = $this->variables();
        $this->watcherStart($variables)->tick($variables['INTAKT_CONFIG'], $variables['WATCHER_RECORDING']);
        $this->workUntilTheQueueIsEmpty();
        $round = $this->roundShownAsDone();

        self::assertSame('Approved', $this->visit($round)->filter('#verdict-title')->text());
        self::assertSame([['state' => 'success', 'context' => 'intakt/review', 'description' => 'Intakt approves this head.']], $this->sentToGitHub(ScriptedGitHub::STATUSES.$head));
        // The board puts an approved review under Done already, so the history is where the dashboard tells an approval from a landing.
        self::assertCount(0, $this->landingsInTheHistory());
        $this->assertTheChangeIsOnItsBranchOnly();

        return $round;
    }

    // Handed over by the command, because Intakt does not yet hand an approved head to its landing by itself.
    private function landTheChange(string $round): void
    {
        $remote = $this->install()->remote();
        $head = $remote->pullRequestHead();
        $this->console(['intakt:lanes:land', TaskInstall::PROJECT, ScriptedForge::PULL_REQUEST, $head], $this->variables());
        $this->workUntilTheQueueIsEmpty();

        self::assertSame([$head], $remote->lines('rev-parse', 'main'), 'main is not at the approved head');
        self::assertSame([TaskRemote::FILE], $remote->lines('diff', '--name-only', $this->mainBefore[0], 'main'));
        self::assertSame(['main'], $remote->lines('for-each-ref', '--format=%(refname:short)', 'refs/heads'), 'the landed branch was not deleted');
        self::assertSame([['state' => 'closed', 'state_reason' => 'completed']], $this->sentToGitHub(ScriptedGitHub::TASK));
        self::assertSame($round, $this->roundShownAsDone());
        self::assertCount(1, $this->landingsInTheHistory());
        self::assertStringContainsString('Landing: nothing', $this->visit('/projects/'.TaskInstall::PROJECT)->filter('.landing')->text());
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
        return $this->database()->queued(BuildClaimedTask::class);
    }

    private function database(): InstanceDatabase
    {
        // From the variable, because bin/instance names the instance's database to the journey too.
        return InstanceDatabase::at(str_replace('sqlite:///', '', (string) getenv('DATABASE_URL')), new PhpSerializer());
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

    // Delayed messages too, because a step's outcome counts only once no worker still owes a part of it.
    private function workUntilTheQueueIsEmpty(): void
    {
        $until = MonotonicSeconds::now() + self::QUEUE_SECONDS;

        while (!$this->database()->holdsNoMessage()) {
            self::assertLessThan($until, MonotonicSeconds::now(), 'the queue still held a message after '.self::QUEUE_SECONDS.' seconds');
            $this->runOneQueuedMessage($this->variables(), self::LOOK_SECONDS);
        }

        // Asked too, because a message that failed for good leaves the queue as empty as one that ran.
        self::assertStringContainsString('No failed messages were found', $this->console(['messenger:failed:show'], $this->variables()));
    }

    // The page of the review the board shows under Done, because that link is how the user reaches it.
    private function roundShownAsDone(): string
    {
        $board = $this->visit('/');
        $cards = $board->filter('#col-done a.card');

        self::assertCount(1, $cards, 'the board does not show the one review under Done');
        self::assertCount(0, $board->filter('#col-in-review a.card'), 'the board still shows a review in progress');
        self::assertStringContainsString('Review of '.ScriptedForge::PULL_REQUEST, $cards->text());
        self::assertStringContainsString('Approved', $cards->text());

        return $cards->attr('href') ?? self::fail('the card links to no review');
    }

    /**
     * @return list<array<mixed>>
     */
    private function sentToGitHub(string $path): array
    {
        return array_column(array_filter(ScriptedGitHub::writesIn($this->install()->folder), static fn (array $write): bool => $path === $write['path']), 'body');
    }

    private function landingsInTheHistory(): Crawler
    {
        return $this->visit('/history')->filter('tr[data-project="'.TaskInstall::PROJECT.'"]')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'Head landed'));
    }
}
