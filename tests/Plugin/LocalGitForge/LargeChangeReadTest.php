<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Closure;
use Intakt\Plugin\Forge\Contract\Change;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeTooLargeToRead;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\Diff;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\LocalGitForge\Contract\LocalRepository;
use Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge;
use Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser;
use Intakt\Plugin\LocalGitForge\Infrastructure\ReadAllowance;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

#[CoversClass(LocalGitForge::class)]
#[CoversClass(ReadAllowance::class)]
#[CoversClass(ChangeTooLargeToRead::class)]
#[CoversClass(Diff::class)]
final class LargeChangeReadTest extends TestCase
{
    private const int UNBOUNDED = 1_000_000;

    private TemporaryRepository $repository;

    #[TestWith(['changeAt', 'src/New.php'])]
    #[TestWith(['changeAt', 'docs/new.md'])]
    #[TestWith(['changeWithWholeDocsAt', 'src/New.php'])]
    #[TestWith(['changeWithWholeDocsAt', 'docs/new.md'])]
    public function testAChangeAtTheBoundIsReadAndOneByteLessRoomRefusesIt(string $read, string $path): void
    {
        $content = str_repeat("a line of the new file\n", 50);
        $head = $this->headOnABranch($path, $content);
        $patch = $this->read($read, $head, self::UNBOUNDED)->diff->patch;
        // Counted by hand, because these are all that git prints: the patch, the new file's blob and the list of changed files; a page under docs/ comes in a second patch, and the whole read lists the head's own commit, the one it stands on and the one where the branch left main.
        $patches = 'changeWithWholeDocsAt' === $read && str_starts_with($path, 'docs/') ? 2 : 1;
        $main = $this->repository->objectAt('main');
        $commits = 'changeWithWholeDocsAt' === $read ? strlen($head."\n-".$main."\n".$main."\n") : 0;
        $bytes = $patches * strlen($patch) + strlen($content) + strlen("A\0".$path."\0") + $commits;

        self::assertSame($patch, $this->read($read, $head, $bytes)->diff->patch);
        self::assertSame($this->repository->objectAt('main'), $this->refused($read, $head, $bytes - 1)?->base->hash);
    }

    #[TestWith(['changeAt'])]
    #[TestWith(['changeWithWholeDocsAt'])]
    public function testASmallEditInAFileWhoseBlobsArePastTheBoundIsRefused(string $read): void
    {
        $lines = str_repeat("steady\n", 2000);
        $this->repository->commitFile('src/Large.php', $lines."old\n");
        $head = $this->headOnABranch('src/Large.php', $lines."new\n");

        self::assertLessThan(1000, strlen($this->read($read, $head, self::UNBOUNDED)->diff->patch));
        self::assertInstanceOf(ChangeTooLargeToRead::class, $this->refused($read, $head, 20_000));
    }

    public function testTheLinesMainAddedUnderDocsCountTowardTheBoundOfTheWholeRead(): void
    {
        $this->repository->checkoutNewBranch('feature');
        $this->repository->commitFile('src/New.php', "new\n");
        $this->repository->checkout('main');
        $this->repository->commitFile('docs/page.md', str_repeat("a line of main\n", 2000));
        $this->repository->checkout('feature');
        $head = $this->repository->merge('main');

        self::assertStringNotContainsString('a line of main', $this->read('changeAt', $head, 20_000)->diff->patch);
        self::assertSame($this->repository->objectAt('main'), $this->refused('changeWithWholeDocsAt', $head, 20_000)?->base->hash);
        self::assertStringContainsString("\n+a line of main\n", $this->forge(self::UNBOUNDED)->changeWithWholeDocsAt(new ChangeId('feature'), new CommitId($head))->mainsDocsPatch);
    }

    public function testTheLinesOfAPatchOfManyShortLinesAreCountedWithoutHoldingThemAll(): void
    {
        $patch = "diff --git a/x b/x\n--- a/x\n+++ b/x\n@@ -1 +1 @@\n--- removed\n".str_repeat("+\n", 1_000_000).'+last';
        $diff = new Diff($patch, new ChangedFiles());
        memory_reset_peak_usage();
        $before = memory_get_usage();

        self::assertSame([1_000_001, 1], [$diff->addedLines(), $diff->removedLines()]);
        self::assertLessThan(1_000_000, memory_get_peak_usage() - $before);
    }

    public function testThePathsOfAHeadMoveAreReadWithinTheBoundToo(): void
    {
        $this->repository->checkoutNewBranch('feature');
        $earlier = $this->repository->commitFile('a.txt', "a\n");
        $this->repository->commitFile('b.txt', "b\n");
        $change = $this->read('changeAt', $this->repository->commitFile('c.txt', "c\n"), self::UNBOUNDED);

        try {
            $this->forge(strlen("A\0b.txt\0"))->headMoveSince(new CommitId($earlier), $change);
            self::fail('Two changed paths were read with room for one.');
        } catch (ForgeReadFailed $failed) {
            self::assertInstanceOf(ChangeTooLargeToRead::class, ChangeTooLargeToRead::causeOf($failed));
        }
    }

    public function testAFailedReadStillNamesTheCommandAndWhatGitSaid(): void
    {
        $head = $this->headOnABranch('src/New.php', "new\n");
        $blob = $this->repository->objectAt($head.':src/New.php');
        unlink($this->repository->path.'/.git/objects/'.substr($blob, 0, 2).'/'.substr($blob, 2));

        try {
            $this->read('changeAt', $head, self::UNBOUNDED);
            self::fail('A change without its blob was read.');
        } catch (ForgeReadFailed $failed) {
            self::assertMatchesRegularExpression('/^git diff failed or took more than 60 seconds on the patch of the change from [0-9a-f]{40} to '.$head.': .*'.$blob.'/s', $failed->getMessage());
            self::assertNotInstanceOf(ChangeTooLargeToRead::class, ChangeTooLargeToRead::causeOf($failed));
        }
    }

    // Silent as a git that ran out of time, because two pull requests with the same message would count as one failure of the whole install and hold every project.
    #[TestWith(['diff'])]
    #[TestWith(['cat-file blob'])]
    public function testFailedReadsOfTwoChangesWithoutAWordFromGitHaveDifferentMessages(string $silent): void
    {
        $first = $this->headOnABranch('src/New.php', "first\n");
        // The same file in both, because two changes can share the blob whose read fails.
        $second = $this->repository->commitFile('src/Other.php', "second\n");
        $wrapper = sprintf('case " $* " in *" %s "*) exit 1 ;; esac', $silent);

        $messages = $this->withGit($wrapper, fn (): array => [$this->failureOf($first)->getMessage(), $this->failureOf($second)->getMessage()]);

        self::assertStringContainsString('failed or took more than 60 seconds on ', $messages[0]);
        self::assertNotSame($messages[0], $messages[1]);
    }

    // Killed at the question the hardened call asks first, because that question can fail to run too: at the first call of the read, or only at the diff, which goes through the bounded read.
    #[TestWith([true, '/^git (?!diff)[a-z-]+ did not run: /'])]
    #[TestWith([false, '/^git diff did not run: /'])]
    public function testAGitThatIsKilledBeforeTheCallItselfIsAFailedRead(bool $fromTheStart, string $message): void
    {
        $head = $this->headOnABranch('src/New.php', "new\n");
        $wrapper = sprintf('[ -z "%s" ] || : > "$0.armed"; case " $* " in *" --show-object-format "*) [ ! -e "$0.armed" ] || kill -KILL $$ ;; *" merge-base "*) : > "$0.armed" ;; esac', $fromTheStart ? 'armed' : '');

        $failure = $this->withGit($wrapper, fn (): ForgeReadFailed => $this->failureOf($head));

        self::assertMatchesRegularExpression($message, $failure->getMessage());
        self::assertInstanceOf(ProcessSignaledException::class, $failure->getPrevious());
    }

    // In a process of its own, because PHP asks for the folder of temporary files only once.
    public function testAReadThatCannotKeepGitsErrorsIsAFailedRead(): void
    {
        $head = $this->headOnABranch('src/New.php', "new\n");
        $script = <<<'PHP'
            require $argv[1];
            $forge = new Intakt\Plugin\LocalGitForge\Infrastructure\LocalGitForge(Intakt\Plugin\LocalGitForge\Contract\LocalRepository::existingAt($argv[2], 'main'), new Intakt\Plugin\LocalGitForge\Infrastructure\NameStatusParser());
            try {
                $forge->changeAt(new Intakt\Plugin\Forge\Contract\ChangeId('feature'), new Intakt\Plugin\Forge\Contract\CommitId($argv[3]));
            } catch (Intakt\Plugin\Forge\Contract\ForgeReadFailed $failed) {
                echo $failed->getMessage();
            }
            PHP;
        $process = new Process([PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 3).'/vendor/autoload.php', $this->repository->path, $head], env: ['TMPDIR' => '/nonexistent']);

        $process->run();

        self::assertStringStartsWith('git diff did not run: A temporary file could not be created: ', $process->getOutput(), $process->getErrorOutput());
    }

    protected function setUp(): void
    {
        $this->repository = new TemporaryRepository();
        $this->repository->commitFile('README.md', "base\n");
    }

    private function headOnABranch(string $path, string $content): string
    {
        $this->repository->checkoutNewBranch('feature');

        return $this->repository->commitFile($path, $content);
    }

    private function read(string $read, string $head, int $mostBytes): Change
    {
        $forge = $this->forge($mostBytes);

        return 'changeAt' === $read ? $forge->changeAt(new ChangeId('feature'), new CommitId($head)) : $forge->changeWithWholeDocsAt(new ChangeId('feature'), new CommitId($head))->change;
    }

    private function forge(int $mostBytes): LocalGitForge
    {
        return new LocalGitForge(LocalRepository::existingAt($this->repository->path, 'main'), new NameStatusParser(), mostBytesRead: $mostBytes);
    }

    private function failureOf(string $head): ForgeReadFailed
    {
        try {
            $this->read('changeAt', $head, self::UNBOUNDED);
        } catch (ForgeReadFailed $failed) {
            return $failed;
        }

        self::fail('The change was read.');
    }

    /**
     * @template T
     *
     * @param Closure(): T $read
     *
     * @return T
     */
    private function withGit(string $before, Closure $read): mixed
    {
        $real = trim(new Process(['git', '--exec-path'])->mustRun()->getOutput()).'/git';
        $folder = sys_get_temp_dir().'/intakt-git-wrapper-'.bin2hex(random_bytes(6));
        mkdir($folder);
        file_put_contents($folder.'/git', sprintf("#!/bin/sh\n%s\nexec %s \"\$@\"\n", $before, escapeshellarg($real)));
        chmod($folder.'/git', 0o700);
        $path = (string) getenv('PATH');
        putenv('PATH='.$folder.':'.$path);

        try {
            return $read();
        } finally {
            putenv('PATH='.$path);
            new Filesystem()->remove($folder);
        }
    }

    private function refused(string $read, string $head, int $mostBytes): ?ChangeTooLargeToRead
    {
        try {
            $this->read($read, $head, $mostBytes);
        } catch (ForgeReadFailed $failed) {
            return ChangeTooLargeToRead::causeOf($failed);
        }

        return null;
    }
}
