<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Closure;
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
        $longest = 0;
        $length = $this->read($this->call('head -c 67108864 /dev/zero'), static function (iterable $output) use (&$longest): int {
            $length = 0;
            foreach ($output as $piece) {
                $length += strlen($piece);
                $longest = max($longest, strlen($piece));
            }

            return $length;
        });

        self::assertSame(67108864, $length);
        self::assertLessThanOrEqual(65536, $longest);
    }

    public function testACommandThatFailsAfterItPrintedGivesNothing(): void
    {
        self::assertNull($this->read($this->call('echo one; exit 3'), self::joined(...)));
    }

    public function testACommandThatDoesNotExistGivesNothing(): void
    {
        self::assertNull($this->read(new GitCall(new GitCommand('/nonexistent/git'), '/', GitEnvironment::of()), self::joined(...)));
    }

    public function testAReaderThatRefusesTheOutputStopsACommandThatNeverEnds(): void
    {
        $started = hrtime(true);

        self::assertNull($this->read($this->call('exec cat /dev/zero'), static function (iterable $output): ?string {
            foreach ($output as $piece) {
                return '' === $piece ? 'empty' : null;
            }

            return 'none';
        }));
        self::assertLessThan(10, intdiv(hrtime(true) - $started, 1_000_000_000));
    }

    public function testAReaderThatStopsBeforeTheEndGivesNothing(): void
    {
        self::assertNull($this->read($this->call('exec cat /dev/zero'), static function (iterable $output): string {
            foreach ($output as $piece) {
                return 'stopped';
            }

            return 'none';
        }));
    }

    public function testInputLongerThanAPipeHoldsReachesTheCommandWhole(): void
    {
        $input = str_repeat("0123456789abcdef\n", 20000);

        self::assertSame($input, new GitStream()->read($this->call('cat'), $input, self::joined(...)));
    }

    public function testTheCommandGetsTheInheritedEnvironmentWithTheCallsVariablesAndWithoutTheUnsetOnes(): void
    {
        putenv('INTAKT_STREAM_KEPT=kept');
        putenv('INTAKT_STREAM_UNSET=unset');

        try {
            $environment = GitEnvironment::of(INTAKT_STREAM_SET: 'set')->unsetting('INTAKT_STREAM_UNSET');
            $printed = $this->read(new GitCall(new GitCommand('/bin/sh', '-c', 'echo "$INTAKT_STREAM_KEPT-$INTAKT_STREAM_SET-${INTAKT_STREAM_UNSET-gone}"'), '/', $environment), self::joined(...));
        } finally {
            putenv('INTAKT_STREAM_KEPT');
            putenv('INTAKT_STREAM_UNSET');
        }

        self::assertSame("kept-set-gone\n", $printed);
    }

    public function testAVariableWithAnEmptyValueReachesTheCommandAsEmptyNotAsUnset(): void
    {
        $call = new GitCall(new GitCommand('/bin/sh', '-c', 'echo "${INTAKT_STREAM_EMPTY-unset}"'), '/', GitEnvironment::of(INTAKT_STREAM_EMPTY: ''));

        self::assertSame("\n", $this->read($call, self::joined(...)));
    }

    private function call(string $script): GitCall
    {
        return new GitCall(new GitCommand('/bin/sh', '-c', $script), '/', GitEnvironment::of());
    }

    private function read(GitCall $call, Closure $reader): mixed
    {
        return new GitStream()->read($call, '', $reader);
    }

    /**
     * @param iterable<string> $output
     */
    private static function joined(iterable $output): string
    {
        $joined = '';
        foreach ($output as $piece) {
            $joined .= $piece;
        }

        return $joined;
    }
}
