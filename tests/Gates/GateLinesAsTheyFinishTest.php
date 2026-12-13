<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Core\HandBack\Domain\CheckResultLine;
use Intakt\Gates\CheckCommand;
use Intakt\Gates\ChildCommand;
use Intakt\Gates\ChildStderr;
use Intakt\Gates\GateChildren;
use Intakt\Gates\GateReport;
use Intakt\Gates\GateSlots;
use Intakt\Gates\LowPriority;
use Intakt\Gates\OwnCgroup;
use Intakt\Gates\ProcessGroup;
use Intakt\Gates\Processors;
use Intakt\Gates\ProcessResult;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\RunningChild;
use Intakt\Gates\StopSignalForwarding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Process\Process;

#[CoversClass(GateChildren::class)]
#[CoversClass(CheckCommand::class)]
#[CoversClass(ChildStderr::class)]
#[UsesClass(CheckResultLine::class)]
#[UsesClass(ChildCommand::class)]
#[UsesClass(GateReport::class)]
#[UsesClass(GateSlots::class)]
#[UsesClass(LowPriority::class)]
#[UsesClass(OwnCgroup::class)]
#[UsesClass(Processors::class)]
#[UsesClass(RunningChild::class)]
#[UsesClass(ProcessGroup::class)]
#[UsesClass(ProcessRunner::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(StopSignalForwarding::class)]
final class GateLinesAsTheyFinishTest extends SandboxTestCase
{
    private const string SECRETS_LINE = '{"gate":"secrets","ok":false,"findings":["src/Report.php:3 broken"],"omitted":0}';

    // Because a line held back until every gate ends never arrives within the limit, the limit decides only that it came too late, never the order.
    private const int LINE_LIMIT_NANOSECONDS = 30_000_000_000;

    private const int SAFETY_LIMIT_NANOSECONDS = 90_000_000_000;

    private const int STDERR_WAIT_NANOSECONDS = 1_000_000_000;

    public function testTheLineOfAGateIsWrittenWhileAnEarlierGateIsStillRunning(): void
    {
        $home = $this->fakeGatesHome();
        $check = $this->startedCheck($home);

        try {
            $early = $this->outputOnceItHoldsALine($check, $home);
        } finally {
            $home->write('cs-release', '');
            $check->wait();
        }

        self::assertSame([self::SECRETS_LINE], $this->linesOf($early));
        self::assertSame([
            self::SECRETS_LINE,
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '{"result":"fail","failed":["secrets"],"report":"var/check/report-<name>.json"}',
        ], $this->linesNamingAnyReport($check->getOutput()));
        self::assertSame(1, $check->getExitCode());
    }

    public function testACancelledCheckStillShowsTheLinesOfTheGatesThatFinishedBeforeTheCancel(): void
    {
        $home = $this->fakeGatesHome();
        $check = $this->startedCheck($home);

        try {
            $this->outputOnceItHoldsALine($check, $home);
            $check->signal(15);
            $check->wait();
        } finally {
            $home->write('cs-release', '');
        }

        self::assertSame([self::SECRETS_LINE], $this->linesOf($check->getOutput()));
    }

    public function testACheckStoppedWhileItWritesAGatesStderrStillShowsThatGatesLine(): void
    {
        $home = $this->fakeGatesHome();
        $check = proc_open([PHP_BINARY, $home->root.'/bin/check', '--root='.$this->emptySandbox()->root, '--only=comments'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $home->root, [...getenv(), GateSlots::VARIABLE => '1']);
        self::assertIsResource($check);
        stream_set_blocking($pipes[1], false);
        $output = '';
        $until = hrtime(true) + self::LINE_LIMIT_NANOSECONDS;

        while (!str_contains($output, "\n") && hrtime(true) < $until) {
            $output .= (string) stream_get_contents($pipes[1]);
            usleep(10000);
        }

        // Because a blocked write is restarted after the signal, bin/check meets the stop only once the test reads its stderr and the write returns.
        proc_terminate($check, 15);
        stream_get_contents($pipes[2]);
        stream_set_blocking($pipes[1], true);
        $output .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($check);

        self::assertSame(['{"gate":"comments","ok":true,"findings":[],"omitted":0}'], $this->linesOf($output));
    }

    public function testInALogThatSharesOnePipeAnEarlierGatesStderrNeverComesBeforeTheLineOfAGateStillRunning(): void
    {
        $home = $this->fakeGatesHome();
        $merged = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($merged);
        $check = proc_open([PHP_BINARY, $home->root.'/bin/check', '--root='.$this->emptySandbox()->root, '--only=cs,comments'], [1 => $merged[1], 2 => $merged[1]], $pipes, $home->root, [...getenv(), GateSlots::VARIABLE => '2']);
        self::assertIsResource($check);
        fclose($merged[1]);
        stream_set_blocking($merged[0], false);

        try {
            $log = $this->outputOnceItHolds(1, $merged[0], '');
            // Because a stderr line written while cs runs shows up within a few polls, a second of reading shows it before cs is released.
            $log = $this->outputAfterAStderrWait($merged[0], $log);
            $home->write('cs-release', '');
            $log = $this->outputOnceItHoldsAGateLineOfCs($merged[0], $log);
        } finally {
            $home->write('cs-release', '');
            proc_terminate($check, 15);
            stream_set_blocking($merged[0], true);
            stream_get_contents($merged[0]);
            fclose($merged[0]);
            proc_close($check);
        }

        self::assertSame([
            '{"gate":"comments","ok":true,"findings":[],"omitted":0}',
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
        ], array_slice($this->linesOf($log), 0, 2));
    }

    public function testAChildsStderrInTheMergedLogNamesItsGateAndNeverJoinsTheNextLine(): void
    {
        $home = $this->fakeGatesHome();
        $merged = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($merged);
        $check = proc_open([PHP_BINARY, $home->root.'/bin/check', '--root='.$this->emptySandbox()->root, '--only=audit'], [1 => $merged[1], 2 => $merged[1]], $pipes, $home->root, [...getenv(), GateSlots::VARIABLE => '1']);
        self::assertIsResource($check);
        fclose($merged[1]);
        $log = (string) stream_get_contents($merged[0]);
        fclose($merged[0]);
        proc_close($check);

        self::assertSame([
            '{"gate":"audit","ok":true,"findings":[],"omitted":0}',
            '[audit] {"gate":"phpstan","ok":true,"findings":[],"omitted":0}',
            '{"result":"pass","failed":[],"report":"var/check/report-<name>.json"}',
        ], $this->linesNamingAnyReport($log));
        self::assertSame(['audit'], CheckResultLine::in($log)?->passedGates);
    }

    /**
     * @param resource $stdout
     */
    private function outputOnceItHolds(int $lines, mixed $stdout, string $output): string
    {
        $until = hrtime(true) + self::LINE_LIMIT_NANOSECONDS;

        while (substr_count($output, "\n") < $lines && hrtime(true) < $until) {
            $output .= (string) stream_get_contents($stdout);
            usleep(10000);
        }

        return $output;
    }

    /**
     * @param resource $stdout
     */
    private function outputAfterAStderrWait(mixed $stdout, string $output): string
    {
        $until = hrtime(true) + self::STDERR_WAIT_NANOSECONDS;

        while (hrtime(true) < $until) {
            $output .= (string) stream_get_contents($stdout);
            usleep(10000);
        }

        return $output;
    }

    /**
     * @param resource $stdout
     */
    private function outputOnceItHoldsAGateLineOfCs(mixed $stdout, string $output): string
    {
        $until = hrtime(true) + self::LINE_LIMIT_NANOSECONDS;

        while (!str_contains($output, '{"gate":"cs"') && hrtime(true) < $until) {
            $output .= (string) stream_get_contents($stdout);
            usleep(10000);
        }

        return $output;
    }

    private function fakeGatesHome(): Sandbox
    {
        $real = dirname(__DIR__, 2);
        $home = $this->sandboxWith('gate-lines');
        $home->copyCheckEntry();
        $home->symlink('vendor', $real.'/vendor');

        return $home;
    }

    private function startedCheck(Sandbox $home): Process
    {
        $check = new Process([PHP_BINARY, $home->root.'/bin/check', '--root='.$this->emptySandbox()->root, '--only=cs,secrets'], $home->root, [GateSlots::VARIABLE => '2']);
        $check->start();

        return $check;
    }

    // Because cs waits for its release, it is still running for as long as the test has not written it.
    private function outputOnceItHoldsALine(Process $check, Sandbox $home): string
    {
        $started = hrtime(true) + self::SAFETY_LIMIT_NANOSECONDS;

        while (!file_exists($home->root.'/cs-started') && $check->isRunning() && hrtime(true) < $started) {
            usleep(10000);
        }

        self::assertFileExists($home->root.'/cs-started', $check->getOutput().$check->getErrorOutput());
        $until = hrtime(true) + self::LINE_LIMIT_NANOSECONDS;

        while (!str_contains($check->getOutput(), "\n") && $check->isRunning() && hrtime(true) < $until) {
            usleep(10000);
        }

        return $check->getOutput();
    }

    /**
     * @return list<string>
     */
    private function linesOf(string $output): array
    {
        return array_values(array_filter(explode("\n", $output), static fn (string $line): bool => '' !== $line));
    }

    /**
     * @return list<string>
     */
    private function linesNamingAnyReport(string $output): array
    {
        return array_map(static fn (string $line): string => (string) preg_replace('~report-[0-9a-f]{16}\.json~', 'report-<name>.json', $line), $this->linesOf($output));
    }
}
