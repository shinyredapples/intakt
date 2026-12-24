<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMainHead;

use Intakt\Core\HandBack\UseCase\RunCheckJob\OutcomeReport;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Platform\Contract\ReportableFailure;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:check:main', description: 'Run the project\'s check command on the head of main in a check job with a fresh clone, without a build\'s bundle')]
final readonly class CheckMainHeadCommand
{
    public function __construct(
        private CheckMainHead $check,
        private OutcomeReport $report,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] CheckMainHeadInput $input): int
    {
        try {
            $outcome = $this->check->run($input->repository, $input->image, $input->checkCommand);
        } catch (ReportableFailure|JobRefused $failure) {
            $io->error($failure->getMessage());

            return Command::FAILURE;
        }

        return $this->report->print($io, $outcome);
    }
}
