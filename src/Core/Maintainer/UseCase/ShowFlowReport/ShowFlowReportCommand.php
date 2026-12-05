<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ShowFlowReport;

use Intakt\Core\Maintainer\Contract\MaintainerServices;
use Intakt\Core\Maintainer\Domain\FlowReport;
use Intakt\Core\Maintainer\Domain\FlowReportText;
use Intakt\Core\Maintainer\Infrastructure\FlowReports;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'intakt:maintainer:flow-report', description: 'Print the flow figures of a project: hand-overs by what they hold, overdue milestones with open work and the priority mix')]
final readonly class ShowFlowReportCommand
{
    private const string UNICODE_CONTROLS = '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u';

    public function __construct(
        private FlowReports $reports,
        private FlowReportText $text,
        #[Autowire(param: MaintainerServices::URGENT_SHARE)]
        private float $urgentShare,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('The project, as named in the configuration')] string $project): int
    {
        $report = $this->reports->of($project);
        if (!$report instanceof FlowReport) {
            $io->getErrorStyle()->error(sprintf('The open work of project %s could not be read in full, so no report is shown; the log says why.', $this->printable($project)));

            return Command::FAILURE;
        }

        foreach ($this->text->lines($project, $report, $this->urgentShare) as $line) {
            $this->printLine($io, $line);
        }

        return Command::SUCCESS;
    }

    private function printable(string $line): string
    {
        // Unicode's controls, format characters and line breaks too, the set ShowQueueCommand strips; text that is not UTF-8 keeps only its printable ASCII.
        return preg_replace(self::UNICODE_CONTROLS, ' ', $line) ?? (string) preg_replace('/[^\x20-\x7E]/', '?', $line);
    }

    // Raw and without control characters, because a title is issue text anyone can write and must not restyle or rewrite the terminal.
    private function printLine(SymfonyStyle $io, string $line): void
    {
        $io->writeln($this->printable($line), OutputInterface::OUTPUT_RAW);
    }
}
