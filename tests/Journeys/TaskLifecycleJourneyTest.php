<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\UseCase\SeedSampleProject\SampleProject;
use Intakt\Tests\Journeys\Support\DemoRemote;
use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\ScriptedGitHub;
use Intakt\Tests\Journeys\Support\TaskForge;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

#[CoversNothing]
#[Group('journeys')]
final class TaskLifecycleJourneyTest extends JourneyTestCase
{
    // Not a credential, because the settings are only checked for being there: the build job is scripted and no step calls a provider.
    private const string PLACEHOLDER = 'journey-placeholder';
    private const string TASK = 'Add the shipping costs';
    private const string BRANCH = 'intakt/issue-1';
    private const string TITLE = 'feat(shop): add the shipping costs';
    private const string CHANGED_FILE = 'src/shipping.js';
    private const string CHANGE = 'export const shippingCost = (kilograms) => 3 + Math.ceil(kilograms) * 2;';
    private const int MESSAGE_SECONDS = 30;

    private string $directory = '';

    private string $appKey = '';

    public function testATaskIsPickedBuiltAndOpenedAsAPullRequestOnTheDemoRepository(): void
    {
        $this->step('create the database', $this->createTheDatabase(...));
        $this->step('set up the demo repository and its task', $this->setUpTheDemoRepository(...));
        $this->step('the task is picked', $this->pickTheTask(...));
        $this->step('the build passes', $this->buildTheTask(...));
        $this->step('the pull request is opened', $this->readTheOpenedPullRequest(...));
    }

    protected function tearDown(): void
    {
        if ('' !== $this->directory) {
            new Filesystem()->remove($this->directory);
        }
    }

    protected function journey(): string
    {
        return 'a task picked, built and opened as a pull request';
    }

    private function createTheDatabase(): void
    {
        self::assertStringContainsString('[OK]', $this->console(['doctrine:migrations:migrate']));
    }

    private function setUpTheDemoRepository(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-journey-'.bin2hex(random_bytes(6));
        $this->appKey = AppKey::generate()->private;
        $this->forge()->fileIssue(self::TASK, 'The shop needs a price for the parcel.', 'intakt');
        $this->rebuildContainer($this->environment());
        self::assertStringContainsString('Built the sample repository', $this->console(['intakt:sample:seed', $this->directory.'/sample', $this->configuration()], $this->environment()));

        $remote = new DemoRemote($this->forge());
        $remote->createFrom($this->directory.'/sample');
        $remote->scriptTheBuild(self::BRANCH, self::TITLE, [self::CHANGED_FILE => self::CHANGE."\n"]);
        $this->letIntaktBuildTheSampleProject();
        $this->rebuildContainer($this->environment());
        $this->restartTheDashboard();
    }

    private function forge(): TaskForge
    {
        return new TaskForge($this->directory.'/forge');
    }

    /**
     * @return array<string,string>
     */
    private function environment(): array
    {
        $permissions = array_map(static fn (string $name, string $level): string => $name.':'.$level, array_keys(ScriptedGitHub::PERMISSIONS), ScriptedGitHub::PERMISSIONS);

        return [
            'ANTHROPIC_API_KEY' => self::PLACEHOLDER,
            'CLAUDE_CODE_OAUTH_TOKEN' => self::PLACEHOLDER,
            'INTAKT_CONFIG' => $this->configuration(),
            'INTAKT_JOURNEY_FORGE' => $this->forge()->directory,
            'BUILD_RECORDING' => $this->forge()->issueRecording(),
            'BUILD_JOB_OUTPUT' => new DemoRemote($this->forge())->jobOutput(),
            'GITHUB_APP_ID' => ScriptedGitHub::APP_ID,
            'GITHUB_APP_INSTALLATION_ID' => ScriptedGitHub::INSTALLATION,
            'GITHUB_APP_PRIVATE_KEY' => $this->appKey,
            'GITHUB_APP_PERMISSIONS' => implode(',', $permissions),
            'GITHUB_APP_REPOSITORIES' => TaskForge::REPOSITORY,
        ];
    }

    private function configuration(): string
    {
        return $this->directory.'/intakt.yaml';
    }

    // Added to the seeded project, because Intakt picks and builds tasks only of a project with these sections.
    private function letIntaktBuildTheSampleProject(): void
    {
        $written = Yaml::parseFile($this->configuration());
        self::assertIsArray($written);
        $projects = $written['projects'] ?? null;
        self::assertIsArray($projects);
        $project = $projects[SampleProject::NAME] ?? null;
        self::assertIsArray($project);
        $tiers = $project['tiers'] ?? null;
        self::assertIsArray($tiers);

        $projects[SampleProject::NAME] = [
            ...$project,
            // A tier no sample reviewer uses, because a build runs only on a subscription CLI and the reviewers keep the seeded models.
            'tiers' => [...$tiers, 'light' => ['provider' => 'claude_code', 'model' => 'claude-haiku-5-5']],
            'build' => ['tier' => 'light'],
            'review_job' => ['image' => 'intakt-job/sample:review'],
            'watch' => ['repository' => $this->forge()->remote(), 'base' => TaskForge::MAIN, 'task' => SampleProject::TASK, 'github' => TaskForge::REPOSITORY],
        ];
        new Filesystem()->dumpFile($this->configuration(), Yaml::dump([...$written, 'projects' => $projects], 6, 4));
    }

    private function pickTheTask(): void
    {
        self::assertStringContainsString('1. #'.TaskForge::ISSUE.' '.self::TASK, $this->console(['intakt:queue:show', SampleProject::NAME], $this->environment()));

        $this->console(['intakt:lanes:fill', SampleProject::NAME], [...$this->environment(), 'MESSENGER_TRANSPORT_DSN' => 'doctrine://default']);
        $this->runOneQueuedMessage($this->environment(), self::MESSAGE_SECONDS);

        self::assertStringContainsString('building', $this->console(['dbal:run-sql', 'SELECT state FROM lane_task WHERE task = '.TaskForge::ISSUE]));
    }

    private function buildTheTask(): void
    {
        $this->runOneQueuedMessage($this->environment(), self::MESSAGE_SECONDS);
        $passed = array_filter($this->ledgerRows(LedgerEventKind::BuildStepEnded), static fn (array $row): bool => BuildStepOutcome::Passed->value === $row['outcome']);

        self::assertSame([BuildStep::BuildJob->value, BuildStep::HandBackCheck->value, BuildStep::PrePushCheck->value, BuildStep::Push->value], array_slice(array_column($passed, 'step'), 3, 4));
        self::assertSame(self::CHANGE, $this->forge()->fileOn(self::BRANCH, self::CHANGED_FILE));
    }

    private function readTheOpenedPullRequest(): void
    {
        $head = $this->forge()->headOf(self::BRANCH);
        $pull = $this->forge()->pullRequest();
        self::assertNotNull($pull);
        self::assertSame([self::TITLE, ['ref' => TaskForge::MAIN], ['ref' => self::BRANCH, 'sha' => $head]], [$pull['title'], $pull['base'], $pull['head']]);

        $opened = $this->ledgerRows(LedgerEventKind::ChangeOpened);
        self::assertSame([[$this->forge()->pullRequestAddress(), $head]], array_map(static fn (array $row): array => [$row['change'], $row['head']], $opened));

        // Nothing runs, because the build ended with its pull request and no review of it started yet.
        self::assertSame('Nothing is running.', $this->visit('/?board=1')->filter('#board-headline')->text());
    }

    /**
     * @return list<array<mixed>>
     */
    private function ledgerRows(LedgerEventKind $kind): array
    {
        $rows = [];
        foreach (explode("\n", $this->console(['intakt:ledger:events'], $this->environment())) as $line) {
            $fields = explode(' ', $line, 4);
            $row = $kind->value === ($fields[2] ?? null) ? json_decode($fields[3] ?? '', true, flags: JSON_THROW_ON_ERROR) : null;

            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
