<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(TaskRemote::class)]
final class TaskRemoteTest extends TestCase
{
    private string $folder;

    private TaskRemote $remote;

    public function testAFreshRemoteHoldsTheSampleProjectsBaseOnMain(): void
    {
        self::assertSame(['true'], $this->remote->lines('rev-parse', '--is-bare-repository'));
        self::assertSame(['main'], $this->remote->lines('for-each-ref', '--format=%(refname:short)', 'refs/heads'));
        self::assertSame(['README.md', 'src/cart.js', 'src/discount.js', 'test/cart.test.js'], $this->remote->lines('ls-tree', '-r', '--name-only', 'main'));
    }

    public function testTheHandedBackBundleAddsTheChangeOnTheTasksBranchOnly(): void
    {
        $this->remote->handBack('intakt/issue-7', $this->folder.'/output');

        self::assertSame(['main'], $this->remote->lines('for-each-ref', '--format=%(refname:short)', 'refs/heads'));
        $this->remote->lines('fetch', '--quiet', $this->folder.'/output/'.RunBuildJob::BUNDLE, 'intakt/issue-7:refs/heads/built');
        self::assertSame([TaskRemote::FILE], $this->remote->lines('diff', '--name-only', 'main', 'built'));
        self::assertSame([TaskRemote::TITLE], $this->remote->lines('log', '--format=%s', 'main..built'));
    }

    public function testTheHandBackHoldsThePullRequestTextAndAPassedCheck(): void
    {
        $this->remote->handBack('intakt/issue-7', $this->folder.'/output');

        self::assertStringStartsWith(TaskRemote::TITLE."\n\n", (string) file_get_contents($this->folder.'/output/'.RunBuildJob::PULL_REQUEST_TEXT));
        self::assertSame("passed\n", file_get_contents($this->folder.'/output/'.RunCheckJob::RESULT));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-task-remote-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder);
        $this->remote = new TaskRemote($this->folder.'/remote.git');
        $this->remote->create();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }
}
