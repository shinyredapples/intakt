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
use Symfony\Component\Process\ExecutableFinder;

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

    public function testTheLookupRunsInAnEmptyFolderOfItsOwnThatItCreates(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');

        self::assertSame($commit, $this->tags()->commitOf($this->url(), 'v8.0.0'));
        self::assertDirectoryExists($this->lookupFolder());
        self::assertSame([], array_diff((array) scandir($this->lookupFolder()), ['.', '..']));
    }

    public function testGitRunsInTheLookupFolderUnderItsParentAsCeilingAndNamesNoRepository(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');
        $git = (string) new ExecutableFinder()->find('git');
        $bin = $this->lookupFolder().'-bin';
        $record = $this->lookupFolder().'-record';
        mkdir($bin);
        // A git that writes down where it runs before it becomes the real one, because the answer alone would be the same from any folder.
        file_put_contents($bin.'/git', sprintf("#!/bin/sh\n{ pwd -P; printf '%%s\\n' \"\$GIT_CEILING_DIRECTORIES\"; printf '%%s\\n' \"\$*\"; } > %s\nexec %s \"\$@\"\n", escapeshellarg($record), escapeshellarg($git)));
        chmod($bin.'/git', 0755);
        $path = getenv('PATH');
        putenv('PATH='.$bin.':'.$path);

        try {
            $named = $this->tags()->commitOf($this->url(), 'v8.0.0');
            [$directory, $ceiling, $arguments] = explode("\n", (string) file_get_contents($record));
        } finally {
            putenv('PATH='.$path);
            new Filesystem()->remove([$bin, $record]);
        }

        self::assertSame($commit, $named);
        self::assertSame(realpath($this->lookupFolder()), $directory);
        self::assertSame(dirname((string) realpath($this->lookupFolder())), $ceiling);
        self::assertStringContainsString(' --git-dir=/nonexistent ', $arguments);
        self::assertStringContainsString(' ls-remote '.$this->url().' refs/tags/v8.0.0 ', $arguments);
    }

    public function testTheLookupFindsNoRepositoryAboveItsFolder(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');
        // A repository whose info/attributes exist is one HardenedGit refuses to work in; the lookup names no repository, so the one around its folder does not matter.
        file_put_contents($this->upstream->path.'/.git/info/attributes', "*.php -diff\n");
        $tags = new GitUpstreamTags(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), $this->upstream->path.'/var/upstream-tags');

        self::assertSame($commit, $tags->commitOf($this->url(), 'v8.0.0'));
    }

    public function testALookupFolderThatCannotBeCreatedIsATagNotRead(): void
    {
        file_put_contents($this->lookupFolder(), 'a file where the folder would go');
        $tags = new GitUpstreamTags(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), $this->lookupFolder().'/upstream-tags');

        try {
            $_ = $tags->commitOf($this->url(), 'v8.0.0');
            self::fail('A lookup folder that cannot be created must not name a commit.');
        } catch (UpstreamTagNotRead $unread) {
            self::assertStringStartsWith('the upstream tag could not be read: Failed to create', $unread->getMessage());
        }
    }

    public function testTheLookupFindsNoRepositoryAboveAFolderWhoseParentHoldsAColon(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');
        $parent = $this->upstream->path.'/app:cache';
        mkdir($parent);
        file_put_contents($this->upstream->path.'/.git/info/attributes', "*.php -diff\n");
        $tags = new GitUpstreamTags(new HardenedGit(), new NetworkGit(new RecordingClock(), new NullLogger()), $parent.'/lookup');

        self::assertSame($commit, $tags->commitOf($this->url(), 'v8.0.0'));
    }

    public function testAGitProcessThatIsKilledIsATagNotRead(): void
    {
        $bin = $this->lookupFolder().'-bin';
        mkdir($bin);
        file_put_contents($bin.'/git', "#!/bin/sh\nkill -TERM \$\$\n");
        chmod($bin.'/git', 0755);
        $path = getenv('PATH');
        putenv('PATH='.$bin.':'.$path);

        try {
            $_ = $this->tags()->commitOf($this->url(), 'v8.0.0');
            self::fail('A killed git must not name a commit.');
        } catch (UpstreamTagNotRead $unread) {
            self::assertStringStartsWith('the upstream tag could not be read: ', $unread->getMessage());
        } finally {
            putenv('PATH='.$path);
            new Filesystem()->remove($bin);
        }
    }

    public function testALightweightTagNamesItsCommit(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');

        self::assertSame($commit, $this->tags()->commitOf($this->url(), 'v8.0.0'));
    }

    public function testAnAnnotatedTagNamesTheCommitItPointsTo(): void
    {
        $commit = $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->annotatedTag('v8.0.0', $commit);

        self::assertSame($commit, $this->tags()->commitOf($this->url(), 'v8.0.0'));
    }

    public function testATagTheRepositoryLacksNamesNoCommit(): void
    {
        $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('v8.0.0');

        self::assertNull($this->tags()->commitOf($this->url(), 'v8.0.1'));
    }

    public function testATagThatOnlyEndsLikeTheOneAskedForDoesNotCount(): void
    {
        $this->upstream->commitFile('src/Uid.php', 'one');
        $this->upstream->tag('fork/refs/tags/v8.0.0');

        self::assertNull($this->tags()->commitOf($this->url(), 'v8.0.0'));
    }

    public function testARepositoryThatCannotBeReadFailsWithGitsMessageAfterTheRetries(): void
    {
        $clock = new RecordingClock();

        try {
            $_ = new GitUpstreamTags(new HardenedGit(), new NetworkGit($clock, new NullLogger()), $this->lookupFolder())->commitOf('file://'.$this->upstream->path.'/missing', 'v8.0.0');
            self::fail('A repository that cannot be read must not name a commit.');
        } catch (UpstreamTagNotRead $unread) {
            self::assertStringStartsWith('the upstream tag could not be read: ', $unread->getMessage());
            self::assertSame([10, 30], $clock->sleeps);
        }
    }

    protected function setUp(): void
    {
        $this->upstream = new TemporaryRepository();
    }

    protected function tearDown(): void
    {
        $this->upstream->remove();
        new Filesystem()->remove($this->lookupFolder());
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
