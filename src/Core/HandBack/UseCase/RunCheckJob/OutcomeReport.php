<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\RunCheckJob;

use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

// Shared by the commands that run a check job, so a check of main reads like a check of a hand-back.
final readonly class OutcomeReport
{
    // The end of the log, because that is where a failing check says why.
    private const int LOG_LINES = 40;

    public function print(SymfonyStyle $io, CheckJobOutcome $outcome): int
    {
        foreach ($outcome->lostContent as $lost) {
            $io->writeln(sprintf('lost %s: %d lines to %d', OutputFormatter::escape($lost->path), $lost->linesBefore, $lost->linesAfter));
        }

        foreach ($this->endOfLog($outcome->log) as $line) {
            $io->writeln(OutputFormatter::escape($line));
        }

        if ($outcome->passed()) {
            $io->writeln('passed');

            return Command::SUCCESS;
        }

        $io->error('failed: '.$outcome->verdict->reason().(null === $outcome->exitCode ? '' : sprintf(' (exit code %d)', $outcome->exitCode)));

        return Command::FAILURE;
    }

    /**
     * @return list<string>
     */
    private function endOfLog(string $log): array
    {
        $log = rtrim($log, "\n");

        return '' === $log ? [] : array_slice(explode("\n", $log), -self::LOG_LINES);
    }
}
