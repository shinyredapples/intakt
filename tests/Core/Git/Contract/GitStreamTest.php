<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\Contract;

use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\GitCommand;
use Intakt\Core\Git\Contract\GitEnvironment;
use Intakt\Core\Git\Contract\GitStream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(GitStream::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(GitCommand::class)]
#[UsesClass(GitEnvironment::class)]
final class GitStreamTest extends TestCase
{
    public function testOutputPrintedFasterThanItIsReadArrivesWholeInBoundedPieces(): void
    {
        $lengths = new GitStream()->read($this->call('exec dd if=/dev/zero bs=4096 count=16384'), '', $this->lengths(...)) ?? [];

        self::assertSame(67108864, array_sum($lengths));
        self::assertSame([], array_filter($lengths, static fn (int $length): bool => $length > 65536));
    }

    public function testACommandThatFailsAfterItPrintedGivesNothing(): void
    {
        self::assertNull(new GitStream()->read($this->call('echo one; exit 3'), '', $this->joined(...)));
    }

    public function testWhatAFailedCommandSaysGoesToTheErrorsFile(): void
    {
        $errors = new Filesystem()->tempnam(sys_get_temp_dir(), 'intakt-git-stream-');

        self::assertNull(new GitStream(errorsFile: $errors)->read($this->call('echo broken object >&2; exit 3'), '', $this->joined(...)));
        self::assertStringEqualsFile($errors, "broken object\n");

        new Filesystem()->remove($errors);
    }

    public function testACommandThatDoesNotExistGivesNothing(): void
    {
        self::assertNull(new GitStream()->read(new GitCall(new GitCommand('/nonexistent/git'), '/', GitEnvironment::of()), '', $this->joined(...)));
    }

    public function testAReaderThatRefusesTheOutputStopsACommandThatNeverEnds(): void
    {
        $started = hrtime(true);

        self::assertNull(new GitStream()->read($this->call('exec cat /dev/zero'), '', static function (iterable $output): ?string {
            foreach ($output as $piece) {
                return '' === $piece ? 'empty' : null;
            }

            return 'none';
        }));
        self::assertLessThan(10, intdiv(hrtime(true) - $started, 1_000_000_000));
    }

    public function testAReaderThatStopsBeforeTheEndGivesNothing(): void
    {
        self::assertNull(new GitStream()->read($this->call('exec cat /dev/zero'), '', static function (iterable $output): string {
            foreach ($output as $piece) {
                return 'stopped';
            }

            return 'none';
        }));
    }

    public function testOutputThatNeverEndsAndIsReadAsFastAsItComesStopsAtTheDeadline(): void
    {
        $started = hrtime(true);

        self::assertNull(new GitStream(1)->read($this->call('exec cat /dev/zero'), '', $this->counted(...)));
        self::assertLessThan(10, intdiv(hrtime(true) - $started, 1_000_000_000));
    }

    public function testACommandThatPrintsNothingStopsAtTheDeadline(): void
    {
        $started = hrtime(true);

        self::assertNull(new GitStream(1)->read($this->call('exec sleep 60'), '', $this->counted(...)));
        self::assertLessThan(10, intdiv(hrtime(true) - $started, 1_000_000_000));
    }

    // Forced by the command, not by time, because a signal before the wait would prove nothing: it signals only once this process sleeps there, and prints only after the handler ran.
    public function testASignalWhileTheCommandIsStillQuietDoesNotEndTheRead(): void
    {
        $handled = sys_get_temp_dir().'/intakt-git-stream-'.bin2hex(random_bytes(6));
        $async = pcntl_async_signals(true);
        $before = pcntl_signal_get_handler(SIGUSR1);
        pcntl_signal(SIGUSR1, static function () use ($handled): void {
            touch($handled);
        });

        try {
            $script = sprintf('until grep -q "^State:.S" /proc/$PPID/status; do sleep 0.01; done; kill -USR1 $PPID; until [ -e %s ]; do sleep 0.01; done; echo whole', escapeshellarg($handled));
            $printed = new GitStream(10)->read($this->call($script), '', $this->joined(...));
            $interrupted = is_file($handled);
        } finally {
            pcntl_signal(SIGUSR1, $before);
            pcntl_async_signals($async);
            new Filesystem()->remove($handled);
        }

        self::assertSame(["whole\n", true], [$printed, $interrupted]);
    }

    public function testACommandThatClosesItsOutputAndRunsOnStopsAtTheDeadline(): void
    {
        $started = hrtime(true);

        self::assertNull(new GitStream(1)->read($this->call('echo done; exec >&-; exec sleep 60'), '', $this->joined(...)));
        self::assertLessThan(10, intdiv(hrtime(true) - $started, 1_000_000_000));
    }

    public function testACommandThatClosesItsOutputAndEndsInTimeGivesItsOutput(): void
    {
        self::assertSame("done\n", new GitStream()->read($this->call('echo done; exec >&-; sleep 0.2'), '', $this->joined(...)));
    }

    public function testACommandThatClosesItsOutputAndThenFailsGivesNothing(): void
    {
        self::assertNull(new GitStream()->read($this->call('echo done; exec >&-; sleep 0.2; exit 3'), '', $this->joined(...)));
    }

    public function testACommandThatEndsAfterTheDeadlineWhileTheReaderIsBusyGivesNothing(): void
    {
        self::assertNull(new GitStream(1)->read($this->call('echo done; exec >&-; exec sleep 1.2'), '', $this->joinedLate(...)));
    }

    public function testAReaderThatThrowsLeavesNoCommandRunning(): void
    {
        $marker = sys_get_temp_dir().'/intakt-git-stream-'.bin2hex(random_bytes(6));
        $thrown = null;

        try {
            new GitStream()->read($this->call('echo one; sleep 1; : > '.escapeshellarg($marker)), '', static function (iterable $output): string {
                foreach ($output as $piece) {
                    throw new RuntimeException('The reader fails on '.trim($piece));
                }

                return 'none';
            });
        } catch (RuntimeException $failure) {
            $thrown = $failure->getMessage();
        }

        usleep(1_500_000);
        $written = is_file($marker);
        new Filesystem()->remove($marker);

        self::assertSame('The reader fails on one', $thrown);
        self::assertFalse($written);
    }

    public function testInputLongerThanAPipeHoldsReachesTheCommandWhole(): void
    {
        $input = str_repeat("0123456789abcdef\n", 20000);

        self::assertSame($input, new GitStream()->read($this->call('cat'), $input, $this->joined(...)));
    }

    public function testTheCommandGetsTheInheritedEnvironmentWithTheCallsVariablesAndWithoutTheUnsetOnes(): void
    {
        putenv('INTAKT_STREAM_KEPT=kept');
        putenv('INTAKT_STREAM_UNSET=unset');

        try {
            $environment = GitEnvironment::of(INTAKT_STREAM_SET: 'set')->unsetting('INTAKT_STREAM_UNSET');
            $printed = new GitStream()->read(new GitCall(new GitCommand('/bin/sh', '-c', 'echo "$INTAKT_STREAM_KEPT-$INTAKT_STREAM_SET-${INTAKT_STREAM_UNSET-gone}"'), '/', $environment), '', $this->joined(...));
        } finally {
            putenv('INTAKT_STREAM_KEPT');
            putenv('INTAKT_STREAM_UNSET');
        }

        self::assertSame("kept-set-gone\n", $printed);
    }

    public function testAnInheritedVariableWithAnEmptyValueStaysEmptyAndAnUnsetOneIsGone(): void
    {
        putenv('INTAKT_STREAM_EMPTY=');
        putenv('INTAKT_STREAM_UNSET=');

        try {
            $environment = GitEnvironment::of()->unsetting('INTAKT_STREAM_UNSET');
            $printed = new GitStream()->read(new GitCall(new GitCommand('/bin/sh', '-c', 'echo "${INTAKT_STREAM_EMPTY-gone}-${INTAKT_STREAM_UNSET-gone}"'), '/', $environment), '', $this->joined(...));
        } finally {
            putenv('INTAKT_STREAM_EMPTY');
            putenv('INTAKT_STREAM_UNSET');
        }

        self::assertSame("-gone\n", $printed);
    }

    public function testAnInheritedEmptyVariableWhoseNameStartsWithAHyphenIsNoOption(): void
    {
        putenv('-INTAKT_STREAM_EMPTY=');

        try {
            $printed = new GitStream()->read($this->call('echo done'), '', $this->joined(...));
        } finally {
            putenv('-INTAKT_STREAM_EMPTY');
        }

        self::assertSame("done\n", $printed);
    }

    public function testInheritedVariablesWhoseNamesAreNumbersAreLeftOut(): void
    {
        putenv('95821=');
        putenv('95822=kept');

        try {
            $call = new GitCall(new GitCommand(PHP_BINARY, '-r', 'echo json_encode([getenv("95821"), getenv("95822")]);'), '/', GitEnvironment::of());
            $printed = new GitStream()->read($call, '', $this->joined(...));
        } finally {
            putenv('95821');
            putenv('95822');
        }

        self::assertSame('[false,false]', $printed);
    }

    public function testNamesThatOnlyLookLikeNumbersAreKept(): void
    {
        putenv('01=');
        putenv('1e5=kept');

        try {
            $call = new GitCall(new GitCommand(PHP_BINARY, '-r', 'echo json_encode([getenv("01"), getenv("1e5")]);'), '/', GitEnvironment::of());
            $printed = new GitStream()->read($call, '', $this->joined(...));
        } finally {
            putenv('01');
            putenv('1e5');
        }

        self::assertSame('["","kept"]', $printed);
    }

    public function testAVariableWithAnEmptyValueReachesTheCommandAsEmptyNotAsUnset(): void
    {
        $call = new GitCall(new GitCommand('/bin/sh', '-c', 'echo "${INTAKT_STREAM_EMPTY-unset}"'), '/', GitEnvironment::of(INTAKT_STREAM_EMPTY: ''));

        self::assertSame("\n", new GitStream()->read($call, '', $this->joined(...)));
    }

    private function call(string $script): GitCall
    {
        return new GitCall(new GitCommand('/bin/sh', '-c', $script), '/', GitEnvironment::of());
    }

    /**
     * @param iterable<string> $output
     */
    private function joined(iterable $output): string
    {
        $joined = '';
        foreach ($output as $piece) {
            $joined .= $piece;
        }

        return $joined;
    }

    /**
     * @param iterable<string> $output
     */
    private function joinedLate(iterable $output): string
    {
        $joined = $this->joined($output);
        usleep(1_400_000);

        return $joined;
    }

    /**
     * @param iterable<string> $output
     *
     * @return list<int>
     */
    private function lengths(iterable $output): array
    {
        $lengths = [];
        foreach ($output as $piece) {
            $lengths[] = strlen($piece);
        }

        return $lengths;
    }

    /**
     * @param iterable<string> $output
     */
    private function counted(iterable $output): int
    {
        $count = 0;
        foreach ($output as $piece) {
            $count += strlen($piece);
        }

        return $count;
    }
}
