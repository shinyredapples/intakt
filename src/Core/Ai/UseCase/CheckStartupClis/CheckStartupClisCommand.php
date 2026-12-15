<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\UseCase\CheckStartupClis;

use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

// Run by docker/entrypoint.sh before any worker, because a judge or sizing call whose CLI is missing is a setup error: failing every reviewed head with an error status later would hide it (#4713).
#[AsCommand(name: 'intakt:ai:check-startup-clis', description: 'Check that the CLI of every tier with a caller in Intakt\'s own process can run here')]
final readonly class CheckStartupClisCommand
{
    private const float PROBE_SECONDS = 30.0;

    // The shell's own status for a command it cannot find on PATH.
    private const int NOT_FOUND = 127;

    public function __construct(
        private TierResolver $resolver,
        private CliCallSites $callSites,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $failures = $this->failures($io);

        foreach ($failures as $failure) {
            $io->getErrorStyle()->error($failure);
        }

        return [] === $failures ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @return list<string>
     */
    private function failures(SymfonyStyle $io): array
    {
        $reasons = [];
        $failures = [];

        foreach ($this->resolver->projects() as $project) {
            foreach (Tier::cases() as $tier) {
                $callers = $this->inProcessCallers($project, $tier);
                $cli = [] === $callers ? null : $this->cliOf($project, $tier);

                if (null === $cli) {
                    continue;
                }

                if (!array_key_exists($cli, $reasons)) {
                    $reasons[$cli] = $this->whyItCannotRun($cli);
                }

                if (null === $reasons[$cli]) {
                    $io->writeln(sprintf('Project "%s", tier "%s": the %s CLI runs in Intakt\'s container.', $project, $tier->value, $cli));

                    continue;
                }

                $failures[] = sprintf(
                    'Project "%s", tier "%s": the %s CLI cannot run in Intakt\'s container (%s); its callers in Intakt\'s own process: %s. Install %s in the container, or map the tier to another provider.',
                    $project,
                    $tier->value,
                    $cli,
                    $reasons[$cli],
                    implode(', ', $callers),
                    $cli,
                );
            }
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function inProcessCallers(string $project, Tier $tier): array
    {
        $inProcess = array_filter($this->callSites->of($project, $tier), static fn (CliCallSite $site): bool => CliCallLocation::InProcess === $site->location);

        return array_values(array_map(static fn (CliCallSite $site): string => $site->caller, $inProcess));
    }

    private function cliOf(string $project, Tier $tier): ?string
    {
        try {
            return $this->resolver->configured($project, $tier)->provider->cliCommand();
        } catch (TierResolutionFailure) {
            return null;
        }
    }

    // The same name from PATH that the platform bridge starts, so a CLI that answers here is the one the callers get.
    private function whyItCannotRun(string $cli): ?string
    {
        $probe = new Process([$cli, '--version'], timeout: self::PROBE_SECONDS);

        try {
            $probe->run();
        } catch (ProcessStartFailedException $notStarted) {
            return 'it could not be started: '.$notStarted->getMessage();
        } catch (ProcessTimedOutException) {
            return sprintf('"%s --version" did not answer within %d seconds', $cli, self::PROBE_SECONDS);
        }

        return match ($probe->getExitCode()) {
            0 => null,
            self::NOT_FOUND => 'not found on PATH',
            default => sprintf('"%s --version" exited with %d', $cli, $probe->getExitCode()),
        };
    }
}
