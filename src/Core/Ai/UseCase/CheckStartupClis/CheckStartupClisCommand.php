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
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

// Run by docker/entrypoint.sh before any worker, because a judge or sizing call whose CLI is missing is a setup error: failing every reviewed head with an error status later would hide it (#4713).
#[AsCommand(name: 'intakt:ai:check-startup-clis', description: 'Check that the CLI of every tier with a caller in Intakt\'s own process can run here')]
final readonly class CheckStartupClisCommand
{
    private const float PROBE_SECONDS = 30.0;

    // The shell's own statuses for a command it cannot execute and one it cannot find on PATH.
    private const int NOT_EXECUTABLE = 126;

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
        $needs = $this->inProcessNeeds();
        $reasons = $this->probed(array_values(array_unique(array_column($needs, 'cli'))));
        $failures = [];

        foreach ($needs as $need) {
            $reason = $reasons[$need['cli']];

            if (null === $reason) {
                $io->writeln(sprintf('Project "%s", tier "%s": the %s CLI runs in Intakt\'s container.', $need['project'], $need['tier']->value, $need['cli']));

                continue;
            }

            $failures[] = sprintf(
                'Project "%s", tier "%s": the %s CLI cannot run in Intakt\'s container (%s); its callers in Intakt\'s own process: %s. Install %s in the container, or map the tier to another provider.',
                $need['project'],
                $need['tier']->value,
                $need['cli'],
                $reason,
                implode(', ', $need['callers']),
                $need['cli'],
            );
        }

        return $failures;
    }

    /**
     * @return list<array{project: string, tier: Tier, cli: string, callers: list<string>}>
     */
    private function inProcessNeeds(): array
    {
        $needs = [];

        foreach ($this->resolver->projects() as $project) {
            foreach (Tier::cases() as $tier) {
                $need = $this->needOf($project, $tier);

                if (null !== $need) {
                    $needs[] = $need;
                }
            }
        }

        return $needs;
    }

    /**
     * @return array{project: string, tier: Tier, cli: string, callers: list<string>}|null
     */
    private function needOf(string $project, Tier $tier): ?array
    {
        $inProcess = array_filter($this->callSites->of($project, $tier), static fn (CliCallSite $site): bool => CliCallLocation::InProcess === $site->location);
        $cli = [] === $inProcess ? null : $this->cliOf($project, $tier);

        if (null === $cli) {
            return null;
        }

        return ['project' => $project, 'tier' => $tier, 'cli' => $cli, 'callers' => array_values(array_map(static fn (CliCallSite $site): string => $site->caller, $inProcess))];
    }

    private function cliOf(string $project, Tier $tier): ?string
    {
        try {
            return $this->resolver->configured($project, $tier)->provider->cliCommand();
        } catch (TierResolutionFailure) {
            return null;
        }
    }

    /**
     * @param list<string> $clis
     *
     * @return array<string, ?string>
     */
    // Once per CLI, because every tier that names it gets the same binary from PATH.
    private function probed(array $clis): array
    {
        return array_combine($clis, array_map($this->whyItCannotRun(...), $clis));
    }

    // The same name from PATH that the platform bridge starts, so a CLI that answers here is the one the callers get.
    private function whyItCannotRun(string $cli): ?string
    {
        $home = $this->emptyHome();

        try {
            return $this->probe($cli, $home);
        } finally {
            new Filesystem()->remove($home);
        }
    }

    // Its own, because a CLI may write its settings or a login under HOME, and the probe must leave nothing in the container's home.
    private function emptyHome(): string
    {
        $home = sys_get_temp_dir().'/intakt-cli-probe-'.bin2hex(random_bytes(8));
        new Filesystem()->mkdir($home, 0o700);

        return $home;
    }

    private function probe(string $cli, string $home): ?string
    {
        $probe = new Process([$cli, '--version'], $home, $this->isolatedEnvironment($home), timeout: self::PROBE_SECONDS);

        try {
            $probe->run();
        } catch (ProcessStartFailedException $notStarted) {
            return 'it could not be started: '.$notStarted->getMessage();
        } catch (ProcessTimedOutException) {
            return sprintf('"%s --version" did not answer within %d seconds', $cli, self::PROBE_SECONDS);
        } catch (ProcessSignaledException $signaled) {
            return sprintf('"%s --version" ended on signal %d', $cli, $signaled->getSignal());
        }

        return match ($probe->getExitCode()) {
            0 => null,
            self::NOT_EXECUTABLE => 'found on PATH but not executable',
            // Some shells skip a file on PATH that they may not execute, so that case can end here as well.
            self::NOT_FOUND => 'not found on PATH, or not executable',
            default => sprintf('"%s --version" exited with %d', $cli, $probe->getExitCode()),
        };
    }

    /**
     * @return array<string, string|false>
     */
    // Process hands a child every inherited variable unless each is removed by name: the signing secrets the entrypoint exports and every provider key, which a version check needs none of.
    private function isolatedEnvironment(string $home): array
    {
        $inherited = array_fill_keys(array_map(strval(...), array_keys([...getenv(), ...$_ENV])), false);

        return [...$inherited, 'PATH' => (string) getenv('PATH'), 'HOME' => $home];
    }
}
