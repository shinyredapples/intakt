<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Core\Watcher\RecordedPullRequests;
use Intakt\Tests\Plugin\GitHubForge\AppKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(TaskInstall::class)]
#[UsesClass(TaskRemote::class)]
#[UsesClass(AppKey::class)]
#[UsesClass(RecordedPullRequests::class)]
final class TaskInstallTest extends TestCase
{
    private TaskInstall $install;

    public function testEveryFileAProcessOfTheJourneyReadsLiesInItsFolder(): void
    {
        $variables = $this->install->variables();

        foreach (['INTAKT_CONFIG', 'BUILD_RECORDING', 'REWORK_RECORDING', 'WATCHER_RECORDING', 'BUILD_JOB_OUTPUT'] as $name) {
            self::assertStringStartsWith($this->install->folder.'/', $variables[$name], $name);
            self::assertFileExists($variables[$name], $name);
        }

        self::assertSame($this->install->folder, $variables['INTAKT_JOURNEY_TASK']);
        self::assertSame('doctrine://default', $variables['MESSENGER_TRANSPORT_DSN']);
    }

    public function testTheProjectFileWatchesTheGithubRepositoryTheBareRemoteStandsFor(): void
    {
        $projects = Yaml::parseFile($this->install->variables()['INTAKT_CONFIG']);
        self::assertIsArray($projects);
        self::assertIsArray($projects['projects']);
        self::assertIsArray($projects['projects'][TaskInstall::PROJECT]);
        self::assertIsArray($projects['projects'][TaskInstall::PROJECT]['watch']);

        self::assertSame('acme/alpha', $projects['projects'][TaskInstall::PROJECT]['watch']['github']);
        self::assertSame($this->install->folder.'/watched', $projects['projects'][TaskInstall::PROJECT]['watch']['repository']);
        self::assertSame(['main'], $this->install->remote()->lines('for-each-ref', '--format=%(refname:short)', 'refs/heads'));
    }

    public function testTheSigningKeyIsAnEd25519KeyOfTheJourneysOwn(): void
    {
        $public = new Process(['ssh-keygen', '-y', '-f', TaskInstall::signingKeyIn($this->install->folder)])->mustRun()->getOutput();

        self::assertStringStartsWith('ssh-ed25519 ', $public);
    }

    public function testTheAppIsOneTheScriptedGithubKnowsWithAKeyOfTheJourneysOwn(): void
    {
        $variables = $this->install->variables();

        self::assertSame(ScriptedGitHub::APP_ID, $variables['GITHUB_APP_ID']);
        self::assertSame('contents:write,issues:write,pull_requests:write', $variables['GITHUB_APP_PERMISSIONS']);
        self::assertNotFalse(openssl_pkey_get_private($variables['GITHUB_APP_PRIVATE_KEY']));
    }

    public function testNoPullRequestIsListedBeforeItsCiPassed(): void
    {
        $recorded = new RecordedPullRequests($this->install->variables()['WATCHER_RECORDING']);

        self::assertSame([], $recorded->listOpen(TaskInstall::PROJECT, null)->changes());
    }

    public function testThePullRequestThatPassedCiIsListedGreenAtTheHeadTheBuildPushed(): void
    {
        $remote = $this->install->remote();
        $remote->lines('fetch', '--quiet', $this->install->folder.'/job-output/'.RunBuildJob::BUNDLE, TaskInstall::BRANCH.':refs/heads/'.TaskInstall::BRANCH);

        $head = new CommitId($this->install->passCiOfThePullRequest());

        $recorded = new RecordedPullRequests($this->install->variables()['WATCHER_RECORDING']);
        self::assertSame($remote->lines('rev-parse', 'refs/heads/'.TaskInstall::BRANCH), [$head->hash]);
        self::assertTrue($recorded->isHeadOf(TaskInstall::PROJECT, new ChangeId(ScriptedForge::PULL_REQUEST), $head));
        self::assertSame(CiRunState::Succeeded, $recorded->ciStateOf(TaskInstall::PROJECT, $head)->decidingState());
    }

    protected function setUp(): void
    {
        $this->install = new TaskInstall(sys_get_temp_dir().'/intakt-task-install-'.bin2hex(random_bytes(6)));
        $this->install->prepare();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->install->folder);
    }
}
