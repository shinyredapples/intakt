<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ChildCommand;
use Intakt\Gates\ChildStderr;
use Intakt\Gates\GateChildren;
use Intakt\Gates\GateReport;
use Intakt\Gates\GateSlots;
use Intakt\Gates\LowPriority;
use Intakt\Gates\ProcessGroup;
use Intakt\Gates\ProcessResult;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\RunningChild;
use Intakt\Gates\StopSignalForwarding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Process\Process;

#[CoversClass(GateChildren::class)]
#[UsesClass(ChildCommand::class)]
#[UsesClass(ChildStderr::class)]
#[UsesClass(GateReport::class)]
#[UsesClass(GateSlots::class)]
#[UsesClass(LowPriority::class)]
#[UsesClass(ProcessGroup::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(ProcessRunner::class)]
#[UsesClass(RunningChild::class)]
#[UsesClass(StopSignalForwarding::class)]
final class GateStderrSpoolFailureTest extends SandboxTestCase
{
    // Because cs forks a worker that outlives its gate unless its group is stopped, and docs writes more stderr than the file-size limit lets the queue keep once docs has ended.
    private const string GATE = <<<'PHP'
        <?php
        if ($argv[1] === 'cs') {
            if (0 === pcntl_fork()) {
                fclose(STDOUT);
                fclose(STDERR);
                touch('worker-ready');
                $until = microtime(true) + 10;
                while (!is_file('release') && microtime(true) < $until) {
                    usleep(10000);
                }
                touch('worker-survived');
                exit;
            }
            sleep(10);
        } else {
            $until = microtime(true) + 5;
            while (!is_file('worker-ready') && microtime(true) < $until) {
                usleep(10000);
            }
            fwrite(STDERR, str_repeat('x', 2000000));
        }
        echo json_encode(['gate' => $argv[1], 'ok' => true, 'findings' => [], 'omitted' => 0]), "\n";
        PHP;

    private const string PARENT = <<<'PHP'
        use Intakt\Gates\{GateChildren, GateReport, GateSlots};
        pcntl_signal(SIGXFSZ, SIG_IGN);
        $children = new GateChildren(__DIR__, __DIR__, GateSlots::chosen('2', 2, 1), [],
            afterEachEnd: static function (GateReport $report): void {
                if ('docs' === $report->gate && !posix_setrlimit(POSIX_RLIMIT_FSIZE, 1200000, 1200000)) {
                    throw new LogicException('Could not set the file size limit.');
                }
            });
        try {
            $children->reportsOf(['cs', 'docs'], [], null);
        } catch (RuntimeException $failure) {
            echo json_encode(['failure' => $failure->getMessage(), 'terminate' => pcntl_signal_get_handler(SIGTERM)]), "\n";
        }
        PHP;

    public function testAStderrQueueThatCannotKeepAGatesStderrStopsTheGatesStillRunning(): void
    {
        $home = $this->homeOfFailingGates();

        try {
            $this->failedCollectionIn($home);
            $home->write('release', '');
            $until = hrtime(true) + 2_000_000_000;

            while (!is_file($home->root.'/worker-survived') && hrtime(true) < $until) {
                usleep(10000);
            }
        } finally {
            $home->write('release', '');
        }

        self::assertFileDoesNotExist($home->root.'/worker-survived');
    }

    public function testAStderrQueueThatCannotKeepAGatesStderrGivesBackTheStopSignalHandlers(): void
    {
        $home = $this->homeOfFailingGates();

        try {
            self::assertSame(SIG_DFL, $this->failedCollectionIn($home)['terminate']);
        } finally {
            $home->write('release', '');
        }
    }

    private function homeOfFailingGates(): Sandbox
    {
        $home = $this->emptySandbox();
        $home->write('config/gates/run-gate.php', self::GATE);
        $home->write('parent.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\n".self::PARENT);

        return $home;
    }

    /**
     * @return array<string, mixed>
     */
    private function failedCollectionIn(Sandbox $home): array
    {
        $parent = new Process([PHP_BINARY, '-d', 'display_errors=stderr', $home->root.'/parent.php'], $home->root, timeout: 30);
        $parent->run();
        $outcome = json_decode($parent->getOutput(), true);
        $context = $parent->getOutput().$parent->getErrorOutput();

        self::assertFileExists($home->root.'/worker-ready', $context);
        self::assertIsArray($outcome, $context);
        self::assertSame('Cannot keep the stderr of a gate in the temporary stream.', $outcome['failure'] ?? null, $context);

        return $outcome;
    }
}
