<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(TaskInstall::class)]
#[UsesClass(TaskRemote::class)]
final class TaskInstallTest extends TestCase
{
    private TaskInstall $install;

    protected function setUp(): void
    {
        $this->install = new TaskInstall(sys_get_temp_dir().'/intakt-task-install-'.bin2hex(random_bytes(6)));
        $this->install->prepare();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->install->folder);
    }

    public function testEveryFileAProcessOfTheJourneyReadsLiesInItsFolder(): void
    {
        $variables = $this->install->variables();

        foreach (['INTAKT_CONFIG', 'BUILD_RECORDING', 'REWORK_RECORDING', 'BUILD_JOB_OUTPUT'] as $name) {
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
        self::assertSame(['main'], $this->install->remote()->lines('for-each-ref', '--format=%(refname:short)', 'refs/heads'));
    }

    public function testTheSigningKeyIsAnEd25519KeyOfTheJourneysOwn(): void
    {
        $public = new Process(['ssh-keygen', '-y', '-f', TaskInstall::signingKeyIn($this->install->folder)])->mustRun()->getOutput();

        self::assertStringStartsWith('ssh-ed25519 ', $public);
    }
}
