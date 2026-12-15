<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ChooseBuildModel;

use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Build\Contract\BuildFacts;
use Intakt\Core\Build\Contract\BuildRoutingNotConfigured;
use Intakt\Core\Build\Contract\Setback;
use Intakt\Core\Build\UseCase\RunBuildJob\DeveloperNotOnClaudeCode;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\ChangeEscalations;
use Intakt\Core\Review\Contract\EscalationOutcome;
use Intakt\Core\Review\Contract\EscalationStillPending;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\TaskHandedOverAtReviewBudget;
use Intakt\Core\Review\Contract\TaskHandedOverOnRecurringP1;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:build:model', description: 'Choose the model of a build by the routing rules and record it as a model event, without calling a model')]
final readonly class ChooseBuildModelCommand
{
    public function __construct(
        private ChooseBuildModel $chooseBuildModel,
        private ChangeEscalations $escalations,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[MapInput] ChooseBuildModelInput $input): int
    {
        $setback = null === $input->setback ? null : Setback::tryFrom($input->setback);

        if (null !== $input->setback && !$setback instanceof Setback) {
            $io->error(sprintf('Unknown setback "%s": use one of %s.', $input->setback, implode(', ', array_column(Setback::cases(), 'value'))));

            return Command::FAILURE;
        }

        $refusal = BuildAttempt::refusalOf($input->project, $input->task, $input->attempt);

        if (null !== $refusal) {
            $io->error($refusal);

            return Command::FAILURE;
        }

        try {
            $chosen = $this->chooseBuildModel->chooseFor(
                new BuildAttempt($input->project, $input->task, $input->attempt),
                BuildFacts::fromLabels(new Labels(...$input->label), new Paths(...$input->path), $setback)->afterEscalation($this->escalationOf($input)),
            );
        } catch (BuildRoutingNotConfigured|TierResolutionFailure|DeveloperNotOnClaudeCode|ModelChoiceNotRecorded|EscalationStillPending|TaskHandedOverOnRecurringP1|TaskHandedOverAtReviewBudget $failure) {
            $io->error($failure->getMessage());

            return Command::FAILURE;
        }

        $io->writeln(sprintf('tier %s, reason %s, provider %s, model %s', $chosen->choice->tier->value, $chosen->choice->reason->value, $chosen->model->provider->value, $chosen->model->model));

        return Command::SUCCESS;
    }

    private function escalationOf(ChooseBuildModelInput $input): ?EscalationOutcome
    {
        return null === $input->change ? null : $this->escalations->outcomeAtLatestHead($input->project, $input->change);
    }
}
