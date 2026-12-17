<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Closure;
use Throwable;

final readonly class GateChildren
{
    public const string FULL_RESULT_VARIABLE = 'INTAKT_GATE_FULL_RESULT';

    public const string TEST_IDS_VARIABLE = 'INTAKT_GATE_TEST_IDS';

    private const string ENTRY = 'config/gates/run-gate.php';

    private const string SCRATCH_PREFIX = 'intakt-gate-results';

    private const int POLL_MICROSECONDS = 10000;

    // Because no outside timing can put a stop between two starts of one launch round, a test needs to act right after each start; `afterEachStart` is that test seam only, not an extension point, and bin/check never passes it.
    /**
     * @param list<string>                              $runningTheChangesCode
     * @param Closure(RunningChild|ProcessResult): void $afterEachStart
     * @param Closure(GateReport): void                 $afterEachEnd
     */
    public function __construct(
        private string $home,
        private string $root,
        private GateSlots $slots,
        private array $runningTheChangesCode,
        private ProcessRunner $runner = new ProcessRunner(),
        private Closure $afterEachStart = static function (RunningChild|ProcessResult $child): void {
        },
        private Closure $afterEachEnd = static function (GateReport $report): void {
        },
        private TestIdsLine $testIds = TestIdsLine::NotAsked,
        private ShownGates $shown = ShownGates::Every,
    ) {
    }

    /**
     * @param list<string> $gates
     * @param list<string> $arguments
     *
     * @return list<GateReport>
     */
    // Because the folder holds every child's whole result, it goes whatever ends the run, also when starting a child throws.
    public function reportsOf(array $gates, array $arguments, ?ScratchDirectory $scratch): array
    {
        try {
            $reports = $this->reportsAsTheyEnd($this->slots->launchOrder($gates, $this->runningTheChangesCode), $this->childrenOf($gates, $arguments, $scratch), $scratch);

            return array_map(static fn (string $gate): GateReport => $reports[$gate], $gates);
        } finally {
            $scratch?->discard();
        }
    }

    // Because gates scan every file under the checked tree, a scratch folder there would put one gate's whole result into the scan of the next.
    public function scratchOutsideTheTree(): ?ScratchDirectory
    {
        $scratch = ScratchDirectory::create(self::SCRATCH_PREFIX);
        $tree = realpath($this->root);

        if (!$scratch instanceof ScratchDirectory || false === $tree || !str_starts_with((string) realpath($scratch->path), rtrim($tree, '/').'/')) {
            return $scratch;
        }

        $scratch->discard();

        return null;
    }

    /**
     * @param list<string> $gates
     * @param list<string> $arguments
     *
     * @return array<string, ChildCommand>
     */
    private function childrenOf(array $gates, array $arguments, ?ScratchDirectory $scratch): array
    {
        $children = [];

        foreach ($gates as $gate) {
            // Because a child inherits bin/check's environment, a hand-off set outside would otherwise still name a file when there is no scratch folder, or ask for test ids this run does not read.
            $handOff = [
                self::FULL_RESULT_VARIABLE => $scratch instanceof ScratchDirectory ? $this->wholeResultFile($scratch, $gate) : false,
                self::TEST_IDS_VARIABLE => TestIdsLine::Asked === $this->testIds ? '1' : false,
                RawResult::VARIABLE => false,
            ];
            $children[$gate] = new ChildCommand([PHP_BINARY, $this->home.'/'.self::ENTRY, $gate, ...$arguments], $this->directory(), [...LowPriority::environmentFor($gate, $this->runningTheChangesCode, $this->slots), ...$handOff]);
        }

        return $children;
    }

    private function wholeResultFile(ScratchDirectory $scratch, string $gate): string
    {
        return $scratch->path.'/'.$gate.'.json';
    }

    /**
     * @param list<string>                $order
     * @param array<string, ChildCommand> $children
     *
     * @return array<string, GateReport>
     */
    // Because a run cancelled from outside never reaches its summary, each gate's report goes out the moment its child ends, so the log names every gate that finished.
    private function reportsAsTheyEnd(array $order, array $children, ?ScratchDirectory $scratch): array
    {
        $waiting = array_combine($order, array_map(static fn (string $gate): ChildCommand => $children[$gate], $order));
        $running = [];
        $reports = [];
        $stderr = ChildStderr::keptOutside($this->root);
        // Because one Ctrl-C or kill meant for bin/check must reach every child running at that moment, and bin/check then dies of that signal before any finally runs.
        $forwarding = StopSignalForwarding::through(static function () use (&$running, $scratch): void {
            self::stopAll($running);
            $scratch?->discard();
        });

        try {
            while ([] !== $waiting || [] !== $running) {
                $waiting = $this->launched($waiting, $running, $forwarding);
                $ended = $this->reportsOfTheEnded($running, $scratch, $stderr);
                $running = array_diff_key($running, $ended);
                $reports += $ended;
                usleep(self::POLL_MICROSECONDS);
            }

            $stderr->writeAll();
            // Boundary: the gates still running, which the caller never learns of, so a collection that fails stops them itself, or their sessions outlive bin/check.
        } catch (Throwable $failure) {
            self::stopAll($running);

            throw $failure;
        } finally {
            $forwarding->end();
        }

        return $reports;
    }

    /**
     * @param array<string, RunningChild|ProcessResult> $running
     */
    private static function stopAll(array $running): void
    {
        ProcessGroup::stopTogether(array_values(array_map(static fn (RunningChild $child): ProcessGroup => $child->group, array_filter($running, static fn (RunningChild|ProcessResult $child): bool => $child instanceof RunningChild))));
    }

    // Because the stop handler reads the same set, each child joins it the moment it starts, not once the whole round has started, and a stop waits until it has joined.
    /**
     * @param array<string, ChildCommand>               $waiting
     * @param array<string, RunningChild|ProcessResult> $running
     *
     * @return array<string, ChildCommand>
     */
    private function launched(array $waiting, array &$running, StopSignalForwarding $forwarding): array
    {
        while ([] !== $waiting && $this->mayStart(array_keys($waiting), array_keys($running))) {
            $gate = array_key_first($waiting);
            $child = $waiting[$gate];
            unset($waiting[$gate]);
            $forwarding->deferredAcross(function () use (&$running, $gate, $child): void {
                $running[$gate] = $this->started($child);
            });
            ($this->afterEachStart)($running[$gate]);
        }

        return $waiting;
    }

    /**
     * @param non-empty-list<string> $waiting
     * @param list<string>           $running
     */
    private function mayStart(array $waiting, array $running): bool
    {
        $staticGatesLeft = [] !== array_diff([...$waiting, ...$running], $this->runningTheChangesCode);

        return $this->slots->allow($running, $waiting[0]) && (!$staticGatesLeft || !in_array($waiting[0], $this->runningTheChangesCode, true));
    }

    private function started(ChildCommand $child): RunningChild|ProcessResult
    {
        // Because the preflight finds `setsid` and `sh` from the workspace root, the child's launcher is searched from there too.
        return $this->runner->startToItsEndWithToolsFrom($this->root, $child);
    }

    // Because a stop can land at any point of a round, each ended child is reported the moment it is found ended, not once the round has collected every ended child.
    /**
     * @param array<string, RunningChild|ProcessResult> $running
     *
     * @return array<string, GateReport>
     */
    private function reportsOfTheEnded(array $running, ?ScratchDirectory $scratch, ChildStderr $stderr): array
    {
        $reports = [];

        foreach ($running as $gate => $child) {
            $result = $child instanceof ProcessResult ? $child : $this->runner->endOf($child);

            if ($result instanceof ProcessResult) {
                $reports[$gate] = $this->reportedAtItsEnd($gate, $result, $scratch);
                $this->queueShownStderr($stderr, $reports[$gate], $result);
            }
        }

        return $reports;
    }

    private function reportedAtItsEnd(string $gate, ProcessResult $result, ?ScratchDirectory $scratch): GateReport
    {
        $report = GateReport::fromChild($gate, $result, $this->testIds);

        if ($this->shown->shows($report)) {
            ($this->afterEachEnd)($report);
        }

        return $this->keptIn($scratch, $report);
    }

    // Because writing the child's stderr blocks for as long as nobody reads it, it only joins the queue here, so nothing stands between a later child's end and its line.
    private function queueShownStderr(ChildStderr $stderr, GateReport $report, ProcessResult $result): void
    {
        if ($this->shown->shows($report)) {
            $stderr->queue($report->gate, $result->errors);
        }
    }

    private function keptIn(?ScratchDirectory $scratch, GateReport $report): GateReport
    {
        $file = $scratch instanceof ScratchDirectory ? $this->wholeResultFile($scratch, $report->gate) : null;

        if (null === $file || !is_file($file) || !is_readable($file)) {
            return $report;
        }

        $kept = file_get_contents($file);

        return false === $kept ? $report : $report->keeping($kept);
    }

    // Because a gate ran in bin/check's own directory before it had a child process, the child starts there too.
    private function directory(): string
    {
        $directory = getcwd();

        return is_string($directory) ? $directory : $this->home;
    }
}
