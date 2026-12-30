<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(TaskRemote::class)]
#[UsesClass(SavedVariable::class)]
#[UsesClass(TemporaryRepository::class)]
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

    public function testTheWatchedCloneFetchesFromTheRemoteAndHoldsMain(): void
    {
        $this->remote->cloneTo($this->folder.'/watched');

        $clone = new TaskRemote($this->folder.'/watched');
        self::assertSame([$this->remote->path], $clone->lines('remote', 'get-url', 'origin'));
        self::assertSame($this->remote->lines('rev-parse', 'main'), $clone->lines('rev-parse', 'refs/remotes/origin/main'));
    }

    public function testAnOpenedPullRequestShowsItsBranchsHeadWhileMainStays(): void
    {
        $main = $this->remote->lines('rev-parse', 'main');
        $head = $this->pushTheChange();

        self::assertSame($head, $this->remote->showPullRequest('intakt/issue-7'));
        self::assertSame($head, $this->remote->pullRequestHead());
        self::assertFalse($this->remote->holdsPullRequestOnMain());
        self::assertSame($main, $this->remote->lines('rev-parse', 'main'));
    }

    public function testMainHoldsThePullRequestOnceItMovedToItsHeadAlsoWhenTheBranchIsGone(): void
    {
        $this->pushTheChange();
        $this->remote->showPullRequest('intakt/issue-7');

        $this->remote->lines('update-ref', 'refs/heads/main', $this->remote->pullRequestHead());
        $this->remote->lines('update-ref', '-d', 'refs/heads/intakt/issue-7');

        self::assertTrue($this->remote->holdsPullRequestOnMain());
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('inheritedLocations')]
    public function testARepositoryTheCallersGitVariablesNameIsLeftAlone(array $names): void
    {
        $caller = new TemporaryRepository();
        $caller->commitFile('README.md', "The caller's project\n");
        new Filesystem()->dumpFile($caller->path.'/pending.txt', "unrelated work\n");
        $before = [$caller->log('--all', '--format=%H %D'), hash_file('sha256', $caller->path.'/.git/index')];
        $locations = ['GIT_DIR' => $caller->path.'/.git', 'GIT_WORK_TREE' => $caller->path, 'GIT_INDEX_FILE' => $caller->path.'/.git/index'];
        $saved = array_map(SavedVariable::of(...), $names);

        try {
            foreach ($names as $name) {
                $_ENV[$name] = $locations[$name];
            }

            $remote = new TaskRemote($this->folder.'/second.git');
            $remote->create();
            $remote->handBack('intakt/issue-7', $this->folder.'/output');

            self::assertSame(['Add the shop helpers'], $remote->lines('log', '--format=%s', 'main'));
            self::assertSame($before, [$caller->log('--all', '--format=%H %D'), hash_file('sha256', $caller->path.'/.git/index')]);
        } finally {
            array_walk($saved, static fn (SavedVariable $variable) => $variable->restore());
            $caller->remove();
        }
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function inheritedLocations(): iterable
    {
        yield 'a repository and its work tree' => [['GIT_DIR', 'GIT_WORK_TREE']];
        yield 'an index file' => [['GIT_INDEX_FILE']];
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

    private function pushTheChange(): string
    {
        $this->remote->handBack('intakt/issue-7', $this->folder.'/output');
        $this->remote->lines('fetch', '--quiet', $this->folder.'/output/'.RunBuildJob::BUNDLE, 'intakt/issue-7:refs/heads/intakt/issue-7');

        return $this->remote->lines('rev-parse', 'refs/heads/intakt/issue-7')[0];
    }
}
