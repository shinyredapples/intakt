<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\UseCase\CheckStartupClis;

use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Job\Contract\ReviewImageClis;
use Intakt\Core\Job\Contract\ReviewImageClisUnknown;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

// Run by docker/entrypoint.sh before any worker, because a judge or sizing call whose CLI is missing is a setup error: failing every reviewed head with an error status later would hide it (#4713).
/**
 * @phpstan-type CliNeed array{project: string, tier: Tier, cli: string, location: CliCallLocation, callers: list<string>}
 */
#[AsCommand(name: 'intakt:ai:check-startup-clis', description: 'Check that the CLI of every tier can run where its callers run: here, or in the review image for a tier only review jobs call')]
final readonly class CheckStartupClisCommand
{
    private const float PROBE_SECONDS = 30.0;

    // The shell's own statuses for a command it cannot execute and one it cannot find on PATH.
    private const int NOT_EXECUTABLE = 126;

    private const int NOT_FOUND = 127;

    private const string NOT_PROVIDED = 'no package the review image installs provides it';

    public function __construct(
        private TierResolver $resolver,
        private CliCallSites $callSites,
        private ReviewImageClis $reviewImage,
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
        $needs = $this->needs();
        $here = $this->probed($this->clisAt($needs, CliCallLocation::InProcess));
        $inImage = $this->inReviewImage($this->clisAt($needs, CliCallLocation::ReviewJob));
        $failures = [];

        foreach ($needs as $need) {
            $reason = (CliCallLocation::ReviewJob === $need['location'] ? $inImage : $here)[$need['cli']];

            if (null === $reason) {
                $io->writeln($this->found($need));

                continue;
            }

            $failures[] = $this->missing($need, $reason);
        }

        return $failures;
    }

    /**
     * @return list<CliNeed>
     */
    private function needs(): array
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
     * @return CliNeed|null
     */
    private function needOf(string $project, Tier $tier): ?array
    {
        $sites = $this->callSites->of($project, $tier);
        $location = $this->checkedLocation($sites);
        $cli = $location instanceof CliCallLocation ? $this->cliOf($project, $tier) : null;

        if (!$location instanceof CliCallLocation || null === $cli) {
            return null;
        }

        $callers = array_filter($sites, static fn (CliCallSite $site): bool => $location === $site->location);

        return ['project' => $project, 'tier' => $tier, 'cli' => $cli, 'location' => $location, 'callers' => array_values(array_map(static fn (CliCallSite $site): string => $site->caller, $callers))];
    }

    // Intakt's own process first, because a tier with a caller there needs its CLI in this container whatever its reviewers use; a tier only review jobs call needs it in the review image instead (#5119), and a refused caller runs nowhere.
    /**
     * @param list<CliCallSite> $sites
     */
    private function checkedLocation(array $sites): ?CliCallLocation
    {
        $locations = array_map(static fn (CliCallSite $site): CliCallLocation => $site->location, $sites);

        return match (true) {
            in_array(CliCallLocation::InProcess, $locations, true) => CliCallLocation::InProcess,
            in_array(CliCallLocation::ReviewJob, $locations, true) => CliCallLocation::ReviewJob,
            default => null,
        };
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
     * @param list<CliNeed> $needs
     *
     * @return list<string>
     */
    private function clisAt(array $needs, CliCallLocation $location): array
    {
        $clis = array_column(array_filter($needs, static fn (array $need): bool => $location === $need['location']), 'cli');

        return array_values(array_unique($clis));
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

    /**
     * @param list<string> $clis
     *
     * @return array<string, ?string>
     */
    private function inReviewImage(array $clis): array
    {
        return array_combine($clis, array_map($this->whyTheReviewImageLacks(...), $clis));
    }

    private function whyTheReviewImageLacks(string $cli): ?string
    {
        try {
            return $this->reviewImage->includes($cli) ? null : self::NOT_PROVIDED;
        } catch (ReviewImageClisUnknown $unknown) {
            return $unknown->getMessage();
        }
    }

    /**
     * @param CliNeed $need
     */
    private function found(array $need): string
    {
        $where = CliCallLocation::ReviewJob === $need['location'] ? 'is in the build manifest of the review image' : 'runs in Intakt\'s container';

        return sprintf('Project "%s", tier "%s": the %s CLI %s.', $need['project'], $need['tier']->value, $need['cli'], $where);
    }

    // An unusable manifest or lock says nothing about whether the CLI is there, so the operator is sent to repair the files, not to add a package.
    /**
     * @param CliNeed $need
     */
    private function missing(array $need, string $reason): string
    {
        $template = match (true) {
            CliCallLocation::InProcess === $need['location'] => 'Project "%s", tier "%s": the %s CLI cannot run in Intakt\'s container (%s); its callers in Intakt\'s own process: %s. Install %s in the container, or map the tier to another provider.',
            self::NOT_PROVIDED === $reason => 'Project "%s", tier "%s": the %s CLI is not in the build manifest of the review image (%s); its callers in review jobs: %s. Add a package that provides %s to the review image\'s CLIs (docker/job/cli/package.json) and regenerate its package-lock.json, or map the tier to another provider.',
            default => 'Project "%s", tier "%s": whether the review image has the %s CLI is unknown (%s); its callers in review jobs: %s. Repair docker/job/cli/package.json and its package-lock.json so the review image\'s CLIs can be read, then check %s again.',
        };

        return sprintf($template, $need['project'], $need['tier']->value, $need['cli'], $reason, implode(', ', $need['callers']), $need['cli']);
    }
}
