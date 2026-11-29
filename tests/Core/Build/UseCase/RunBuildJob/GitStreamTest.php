<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Build\UseCase\RunBuildJob\GitStream;
use Intakt\Core\Git\Contract\GitCall;
use Intakt\Core\Git\Contract\GitCommand;
use Intakt\Core\Git\Contract\GitEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitStream::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(GitCommand::class)]
#[UsesClass(GitEnvironment::class)]
final class GitStreamTest extends TestCase
{
    public function testOutputPrintedFasterThanItIsReadArrivesWholeInBoundedPieces(): void
    {
        $lengths = new GitStream()->read($this->call('head -c 67108864 /dev/zero'), '', $this->lengths(...)) ?? [];

        self::assertSame(67108864, array_sum($lengths));
        self::assertSame([], array_filter($lengths, static fn (int $length): bool => $length > 65536));
    }

    public function testACommandThatFailsAfterItPrintedGivesNothing(): void
    {
        self::assertNull(new GitStream()->read($this->call('echo one; exit 3'), '', $this->joined(...)));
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
