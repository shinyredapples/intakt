<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Domain\DeveloperPrompt;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

// The accepted head measured by the script the builder measures its checkout with, so both count alike; in the mirror, never in the build's clone, whose files and configuration the build wrote.
final readonly class BuildChangeSize
{
    // Two diffs of one head, so a minute is ample and a stuck git cannot hold the run.
    private const int SECONDS = 60;

    // Only the numbers are read, because the line is the trusted script's own text about an untrusted change.
    private const string ABOVE = '/^review size: (\d+) characters against main \(code \d+, prose \d+\), above the target of (\d+)\n$/D';

    private const string WITHIN = '/^review size: (\d+) characters against main \(code \d+, prose \d+\), at or below the target of (\d+)\n$/D';

    public function __construct(
        private HardenedGit $git,
        #[Autowire('%kernel.project_dir%/docker/job/precheck.sh')]
        private string $script,
    ) {
    }

    // Null for a head at or below the target; a failed check above it; the failure's text when it could not be measured, because an unmeasured head is never published.
    /**
     * @throws ExceptionInterface
     * @throws RepositoryAttributesRefused
     */
    public function checkedSize(string $mirror, string $head): EndedStep|string|null
    {
        $measure = $this->measureOf($mirror, $head);
        $measure->run();
        $output = $measure->getOutput();

        $target = (string) DeveloperPrompt::TARGET_CHARACTERS;

        // The total and the target are checked against this build's own target, so a line that contradicts its exit status or names another target is no measurement.
        if (0 === $measure->getExitCode() && 1 === preg_match(self::WITHIN, $output, $within) && $within[2] === $target && (int) $within[1] <= DeveloperPrompt::TARGET_CHARACTERS) {
            return null;
        }

        if (1 === $measure->getExitCode() && 1 === preg_match(self::ABOVE, $output, $size) && $size[2] === $target && (int) $size[1] > DeveloperPrompt::TARGET_CHARACTERS) {
            return EndedStep::ofFailedChecks(BuildStep::HandBackCheck, sprintf('the change is %s characters of diff against main, above the build size target of %d, so nothing is pushed', $size[1], DeveloperPrompt::TARGET_CHARACTERS));
        }

        return 'the size of the change could not be measured, so nothing is pushed';
    }

    /**
     * @throws RepositoryAttributesRefused
     */
    private function measureOf(string $mirror, string $head): Process
    {
        // Only the call's environment and folder, because the script runs git itself; GIT_DIR names the mirror for it, and the mirror's HEAD names main.
        $call = $this->git->callInBareRepository($mirror);

        return new Process(
            ['/bin/sh', $this->script, 'size', (string) DeveloperPrompt::TARGET_CHARACTERS, $head],
            $call->directory,
            [...$call->environment, 'GIT_DIR' => $call->directory, 'INTAKT_BUILD_MAIN' => 'HEAD'],
            null,
            self::SECONDS,
        );
    }
}
