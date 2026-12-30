<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\PhpLanguage\Infrastructure;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\NetworkGit;
use Intakt\Core\Git\Contract\NetworkGitFailed;
use Intakt\Plugin\PhpLanguage\Domain\UpstreamTagNotRead;
use Intakt\Plugin\PhpLanguage\Infrastructure\GitUpstreamTags;
use Intakt\Tests\Core\Git\RecordingClock;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

// A local repository over file:// stands in for GitHub, because no test may reach the network and the network call allows file besides https.
#[CoversClass(GitUpstreamTags::class)]
#[UsesClass(UpstreamTagNotRead::class)]
#[UsesClass(HardenedGit::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(NetworkGit::class)]
#[UsesClass(NetworkGitFailed::class)]
final class GitUpstreamTagsTest extends TestCase
{
    private TemporaryRepository $upstream;

    private string $path = '';

    public function testTheLookupRunsInAnEmptyFolderOfItsOwnThatItCreates(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');

        self::assertSame($commit, $this->tags()->commitOf($this->url(), 'v8.0.0', 10));
        self::assertDirectoryExists($this->lookupFolder());
        self::assertSame([], array_diff((array) scandir($this->lookupFolder()), ['.', '..']));
    }

    public function testTheLookupFindsNoRepositoryAboveItsFolder(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');
        // HardenedGit refuses a repository whose info/attributes exist, so the lookup would fail if git found the repository around its folder.
        file_put_contents($this->upstream->path.'/.git/info/attributes', "*.php -diff\n");
        $tags = new GitUpstreamTags(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), $this->upstream->path.'/var/upstream-tags');

        self::assertSame($commit, $tags->commitOf($this->url(), 'v8.0.0', 10));
    }

    public function testTheLookupRunsGitInsideItsFolder(): void
    {
        $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');
        $wrapper = $this->wrapGit('echo "$PWD" >> "$0.log"; exec '.escapeshellarg($this->realGit()).' "$@"');

        try {
            $_ = $this->tags()->commitOf($this->url(), 'v8.0.0', 10);
        } finally {
            putenv('PATH='.$this->path);
        }

        $directories = array_unique(array_filter(explode("\n", (string) file_get_contents($wrapper.'.log')), static fn (string $line): bool => '' !== $line));
        self::assertSame([(string) realpath($this->lookupFolder())], array_values($directories));
    }

    public function testTheLookupFindsNoRepositoryAboveAParentPathWithAColon(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');
        file_put_contents($this->upstream->path.'/.git/info/attributes', "*.php -diff\n");
        $tags = new GitUpstreamTags(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), $this->upstream->path.'/tag:lookup/upstream-tags');

        self::assertSame($commit, $tags->commitOf($this->url(), 'v8.0.0', 10));
    }

    public function testAnInterruptedLookupIsATagNotRead(): void
    {
        $this->wrapGit('kill -TERM $$');

        try {
            $_ = $this->tags()->commitOf($this->url(), 'v8.0.0', 10);
            self::fail('An interrupted lookup must not name a commit.');
        } catch (UpstreamTagNotRead $unread) {
            self::assertStringStartsWith('the upstream tag could not be read: ', $unread->getMessage());
        } finally {
            putenv('PATH='.$this->path);
        }
    }

    public function testALookupFolderThatCannotBeCreatedIsATagNotRead(): void
    {
        file_put_contents($this->lookupFolder(), 'a file where the folder would go');
        $tags = new GitUpstreamTags(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), $this->lookupFolder().'/upstream-tags');

        try {
            $_ = $tags->commitOf($this->url(), 'v8.0.0', 10);
            self::fail('A lookup folder that cannot be created must not name a commit.');
        } catch (UpstreamTagNotRead $unread) {
            self::assertStringStartsWith('the upstream tag could not be read: Failed to create', $unread->getMessage());
        }
    }

    public function testALightweightTagNamesItsCommit(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');

        self::assertSame($commit, $this->tags()->commitOf($this->url(), 'v8.0.0', 10));
    }

    public function testAnAnnotatedTagNamesTheCommitItPointsTo(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->annotatedTag('v8.0.0', $commit);

        self::assertSame($commit, $this->tags()->commitOf($this->url(), 'v8.0.0', 10));
    }

    public function testATagTheRepositoryLacksNamesNoCommit(): void
    {
        $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');

        self::assertNull($this->tags()->commitOf($this->url(), 'v8.0.1', 10));
    }

    public function testATagThatOnlyEndsLikeTheOneAskedForDoesNotCount(): void
    {
        $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('fork/refs/tags/v8.0.0');

        self::assertNull($this->tags()->commitOf($this->url(), 'v8.0.0', 10));
    }

    public function testARepositoryThatCannotBeReadFailsWithGitsMessageAtOnce(): void
    {
        $clock = new RecordingClock();

        try {
            $_ = new GitUpstreamTags(new HardenedGit(), new NetworkGit($clock, new NullLogger()), $this->lookupFolder())->commitOf('file://'.$this->upstream->path.'/missing', 'v8.0.0', 10);
            self::fail('A repository that cannot be read must not name a commit.');
        } catch (UpstreamTagNotRead $unread) {
            self::assertStringStartsWith('the upstream tag could not be read: ', $unread->getMessage());
            self::assertSame([], $clock->sleeps);
        }
    }

    public function testALookupThatTakesLongerThanTheTimeItWasGivenIsUnread(): void
    {
        $this->wrapGit('case " $* " in *" ls-remote "*) exec sleep 20;; esac'."\n".'exec '.escapeshellarg($this->realGit()).' "$@"');

        try {
            $_ = $this->tags()->commitOf($this->url(), 'v8.0.0', 0.2);
            self::fail('A lookup that ran out of time must not name a commit.');
        } catch (UpstreamTagNotRead $unread) {
            self::assertStringContainsString('git timed out after 0.2 seconds', $unread->getMessage());
        }
    }

    protected function setUp(): void
    {
        $this->path = (string) getenv('PATH');
        $this->upstream = new TemporaryRepository();
    }

    protected function tearDown(): void
    {
        $this->upstream->remove();
        putenv('PATH='.$this->path);
        new Filesystem()->remove([$this->lookupFolder(), $this->upstream->path.'-bin']);
    }

    private function realGit(): string
    {
        foreach (explode(':', $this->path) as $folder) {
            if (is_executable($folder.'/git')) {
                return $folder.'/git';
            }
        }

        self::fail('git is not on the PATH.');
    }

    private function wrapGit(string $body): string
    {
        $folder = $this->upstream->path.'-bin';
        mkdir($folder);
        file_put_contents($folder.'/git', "#!/bin/sh\n".$body."\n");
        chmod($folder.'/git', 0o700);
        putenv('PATH='.$folder.':'.$this->path);

        return $folder.'/git';
    }

    private function tags(): GitUpstreamTags
    {
        return new GitUpstreamTags(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), $this->lookupFolder());
    }

    private function url(): string
    {
        return 'file://'.$this->upstream->path;
    }

    private function lookupFolder(): string
    {
        return $this->upstream->path.'-lookup';
    }
}
