<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\ChildStderr;
use Intakt\Gates\FullReport;
use Intakt\Gates\GateChildren;
use Intakt\Gates\GateReport;
use Intakt\Gates\GateSlots;
use Intakt\Gates\ShownGates;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Process\Process;

#[CoversClass(ShownGates::class)]
#[CoversClass(GateChildren::class)]
#[CoversClass(CheckCommand::class)]
#[UsesClass(ChildStderr::class)]
#[UsesClass(FullReport::class)]
#[UsesClass(GateReport::class)]
#[UsesClass(GateSlots::class)]
final class FailingGatesOnlyTest extends SandboxTestCase
{
    private const string SECRETS_LINE = '{"gate":"secrets","ok":false,"findings":["src/Report.php:3 broken"],"omitted":0}';

    private const string COMMENTS_LINE = '{"gate":"comments","ok":true,"findings":[],"omitted":0}';

    // Because a line held back until every gate ends never arrives within the limit, the limit decides only that it came too late, never the order.
    private const int LINE_LIMIT_NANOSECONDS = 30_000_000_000;

    private const int SAFETY_LIMIT_NANOSECONDS = 90_000_000_000;

    public function testAFailuresOnlyCheckShowsTheFailingGateAndTheResultLineButNotThePassingGate(): void
    {
        $check = $this->finishedCheck($this->fakeGatesHome(), '1', 'comments,secrets');

        self::assertSame([
            self::SECRETS_LINE,
            '{"result":"fail","failed":["secrets"],"report":"var/check/report-<name>.json"}',
        ], $this->linesNamingAnyReport($check->getOutput()));
        self::assertSame(1, $check->getExitCode());
    }

    public function testAFailuresOnlyCheckKeepsTheStderrOfTheFailingGateAndDropsThatOfThePassingGate(): void
    {
        $check = $this->finishedCheck($this->fakeGatesHome(), '1', 'comments,secrets');

        self::assertSame("[secrets] secrets diagnostic\n", $check->getErrorOutput());
    }

    public function testTheReportOfAFailuresOnlyCheckStillHoldsThePassingGate(): void
    {
        $root = $this->emptySandbox();
        $check = $this->finishedCheckOf($this->fakeGatesHome(), $root, '1', 'comments,secrets');

        $summary = json_decode(array_last($this->linesOf($check->getOutput())) ?? '', true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($summary);
        $report = json_decode((string) file_get_contents($root->root.'/'.$summary['report']), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame(['comments', 'secrets'], array_column($report['gates'], 'gate'));
    }

    public function testAnAllGreenFailuresOnlyCheckPrintsOnlyThePassingResultLine(): void
    {
        $check = $this->finishedCheck($this->fakeGatesHome(), '1', 'comments');

        self::assertSame(['{"result":"pass","failed":[],"report":"var/check/report-<name>.json"}'], $this->linesNamingAnyReport($check->getOutput()));
        self::assertSame('', $check->getErrorOutput());
        self::assertSame(0, $check->getExitCode());
    }

    public function testAnyOtherValueOfTheSettingShowsEveryGate(): void
    {
        $check = $this->finishedCheck($this->fakeGatesHome(), '0', 'comments,secrets');

        self::assertSame([self::COMMENTS_LINE, self::SECRETS_LINE], array_slice($this->linesOf($check->getOutput()), 0, 2));
    }

    public function testAGateChildOfAFailuresOnlyCheckDoesNotSeeTheSetting(): void
    {
        $check = $this->finishedCheck($this->fakeGatesHome(), '1', 'audit');

        self::assertSame('{"gate":"audit","ok":false,"findings":["failures only: unset"],"omitted":0}', $this->linesOf($check->getOutput())[0]);
    }

    public function testAFailingGatesLineComesWhileAnotherGateIsStillRunning(): void
    {
        $home = $this->sandboxWith('gate-lines');
        $home->copyCheckEntry();
        $home->symlink('vendor', dirname(__DIR__, 2).'/vendor');
        $check = new Process([PHP_BINARY, $home->root.'/bin/check', '--root='.$this->emptySandbox()->root, '--only=cs,secrets'], $home->root, [GateSlots::VARIABLE => '2', ShownGates::VARIABLE => '1']);
        $check->start();

        try {
            $early = $this->outputOnceItHoldsALine($check, $home);
        } finally {
            $home->write('cs-release', '');
            $check->wait();
        }

        self::assertSame([self::SECRETS_LINE], $this->linesOf($early));
        self::assertSame([self::SECRETS_LINE, '{"result":"fail","failed":["secrets"],"report":"var/check/report-<name>.json"}'], $this->linesNamingAnyReport($check->getOutput()));
    }

    private function fakeGatesHome(): Sandbox
    {
        $home = $this->sandboxWith('failing-gates-only');
        $home->copyCheckEntry();
        $home->symlink('vendor', dirname(__DIR__, 2).'/vendor');

        return $home;
    }

    private function finishedCheck(Sandbox $home, string $failuresOnly, string $gates): Process
    {
        return $this->finishedCheckOf($home, $this->emptySandbox(), $failuresOnly, $gates);
    }

    private function finishedCheckOf(Sandbox $home, Sandbox $root, string $failuresOnly, string $gates): Process
    {
        $check = new Process([PHP_BINARY, $home->root.'/bin/check', '--root='.$root->root, '--only='.$gates], $home->root, [GateSlots::VARIABLE => '1', ShownGates::VARIABLE => $failuresOnly]);
        $check->run();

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
