<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\RunCheckJob;

use Intakt\Core\HandBack\Domain\FinishedGates;
use Intakt\Core\HandBack\Domain\GatesCacheKey;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use Intakt\Core\HandBack\Infrastructure\GatesCacheLease;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobKeptFolder;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Plugin\Gate\Contract\CachedGate;
use Intakt\Plugin\Gate\Contract\DependencyStep;
use Intakt\Plugin\Gate\Contract\Gate;
use Intakt\Plugin\Gate\Contract\GatesCacheStep;
use NoDiscard;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;
use UnexpectedValueException;

// Every check may start from a cache of main, and main's checks alone leave one, because PHPStan's is PHP that a later check runs, so a change nobody approved must never write one. A failure here is logged and never thrown, because the check's verdict must not depend on it.
final readonly class CheckGatesCache
{
    // Must stay the name of the empty file docker/job/check.sh leaves once a step got the folder.
    public const string USED = 'gates-cache-used';

    private const string RUN_LOCK = 'intakt-gates-cache-run-';

    private const string WITHOUT = 'A check runs without a gates cache.';

    public function __construct(
        private Gate $gate,
        private RepositoryGit $git,
        private DependencyJobs $jobs,
        private GatesCaches $caches,
        private Filesystem $filesystem,
        private LockFactory $locks,
        private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%/var/gates-cache-runs')]
        private string $runs,
    ) {
    }

    // Main's check is only there to fill the cache, so it runs the gates that keep results over every file and no other, also when it gets no folder for them.
    public function isOnlyFilledBy(CheckedHead $head): bool
    {
        return $head->isMain() && $this->gate->gatesCacheStep($head->configuredCommand) instanceof GatesCacheStep;
    }

    /**
     * @return list<string>
     */
    public function stepsOf(CheckedHead $head): array
    {
        $steps = [...$this->gate->checkSteps($head->configuredCommand)];
        $cache = $this->gate->gatesCacheStep($head->configuredCommand);

        return $cache instanceof GatesCacheStep ? array_map(fn (string $step): string => $cache->gateStep === $step ? $this->gateStepOf($head, $cache) : $step, $steps) : $steps;
    }

    #[NoDiscard('the run holds a folder, a lock and a lease that must be discarded')]
    public function runFor(CheckedHead $head, ?CheckSnapshot $dependencies): ?GatesCacheRun
    {
        // Before anything that can end without a folder, because a check that gets none must still remove what a killed one left.
        $this->removeAbandonedFolders($head);
        $step = $this->gate->gatesCacheStep($head->configuredCommand);

        if (!$step instanceof GatesCacheStep) {
            return null;
        }

        $key = $this->keyOf($head, $step, $dependencies);

        return $key instanceof GatesCacheKey ? $this->started($head, $step, $key) : null;
    }

    // Also for a check without a run, because its log must say that the analysers started from nothing.
    /**
     * @return list<string>
     */
    public function scriptArguments(CheckedHead $head, ?GatesCacheRun $run): array
    {
        if ($run instanceof GatesCacheRun) {
            return $run->scriptArguments();
        }

        return $this->gate->gatesCacheStep($head->configuredCommand) instanceof GatesCacheStep ? ['--no-gates-cache'] : [];
    }

    // Saved by what finished and not by the verdict, because a cache kept only by a passing check stops moving while a gate of main is red.
    public function save(GatesCacheRun $run, ?JobResult $result, ?string $lastStep): void
    {
        // Never without the script's mark, because the folder can then hold half a copy the gates never saw.
        if (null === $result?->output->contents(self::USED) || !$this->everyGateEndedIn($lastStep ?? '', $run->step)) {
            return;
        }

        try {
            if ($this->holdsAResult($run)) {
                $this->caches->save($run->folder->hostPath, $run->origin);
            }
        } catch (IOException|DirectoryNotFoundException|UnexpectedValueException|ExceptionInterface $failure) {
            // Also the exceptions of a folder that is gone or cannot be listed, because the job chose the modes of what it wrote.
            $this->warn('Saving the gates cache of a check of main failed.', $run->origin->commit, $failure);
        }
    }

    public function warnRefused(GatesCacheRun $run, DockerEngineFailed $refusal): void
    {
        // Worded as a guess, because the engine also refuses a container for reasons the cache has no part in, such as a missing image.
        $this->warn('The container engine refused a check. Its gates cache may be the cause, so the check runs again without one.', $run->origin->commit, $refusal);
    }

    public function discard(GatesCacheRun $run): void
    {
        try {
            $this->filesystem->remove($run->folder->hostPath);
        } catch (IOException $failure) {
            $this->warn('The gates cache folder of a check could not be removed.', $run->origin->commit, $failure);
        }

        // Each on its own, so a folder that cannot be removed never keeps the entry pinned or the commit locked.
        $this->releaseTheLease($run);
        $this->release($run->lock, $run->origin->commit);
    }

    private function gateStepOf(CheckedHead $head, GatesCacheStep $step): string
    {
        return $head->isMain() ? $step->fillStep : $step->gateStep;
    }

    private function everyGateEndedIn(string $output, GatesCacheStep $step): bool
    {
        return FinishedGates::in($output)->holdEach(array_map(static fn (CachedGate $gate): string => $gate->name, $step->gates));
    }

    // Looked for by name, because a gate also leaves files that are no result, and an entry of those alone would push a real cache out of the store and count as current.
    private function holdsAResult(GatesCacheRun $run): bool
    {
        $patterns = array_map(static fn (CachedGate $gate): string => $gate->resultPattern, $run->step->gates);

        return new Finder()->files()->in($run->folder->hostPath)->path($patterns)->hasResults();
    }

    // Not the checked commit's own folder, because its check empties that one itself.
    private function removeAbandonedFolders(CheckedHead $head): void
    {
        foreach (array_diff($this->commitsWithAFolder($head), [$head->commit]) as $commit) {
            $this->removeUnlessRunning($commit);
        }
    }

    /**
     * @return list<string>
     */
    private function commitsWithAFolder(CheckedHead $head): array
    {
        if (!is_dir($this->runs)) {
            return [];
        }

        $commits = [];

        try {
            // Only names this class gives, because the folder can be a mount of its own that holds more, such as lost+found.
            foreach (new Finder()->directories()->in($this->runs)->depth(0)->name('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/D') as $folder) {
                $commits[] = $folder->getFilename();
            }
        } catch (UnexpectedValueException $failure) {
            $this->warn('The gates cache folders of earlier checks could not be listed.', $head->commit, $failure);
        }

        return $commits;
    }

    // Judged by the lock and not by age, because a file lock ends with its process, so a free one means that no living worker runs the check. Removed while it is held, because a check of that commit could otherwise start in between and lose its folder.
    private function removeUnlessRunning(string $commit): void
    {
        $lock = $this->runLockOf($commit);

        try {
            if (!$lock->acquire()) {
                return;
            }

            $this->filesystem->remove($this->runs.'/'.$commit);
        } catch (IOException|ExceptionInterface $failure) {
            $this->warn('A check could not remove the gates cache folder of another commit.', $commit, $failure);
        }

        $this->release($lock, $commit);
    }

    // Never released by the lock's destructor, because a release that fails there would throw past the check's verdict.
    private function runLockOf(string $commit): LockInterface
    {
        return $this->locks->createLock(
            self::RUN_LOCK.$commit,
            ttl: null,
            autoRelease: false,
        );
    }

    private function keyOf(CheckedHead $head, GatesCacheStep $step, ?CheckSnapshot $dependencies): ?GatesCacheKey
    {
        $listing = $this->listingOf($head, $step);

        if (null === $listing) {
            $this->warnWithout($head, 'git could not list the lock file and the files of the gates');

            return null;
        }

        // No cache without a lock file, because the analysers' results then depend on packages no key can name.
        if (1 !== preg_match('/(?:\A|\0)100(?:644|755) blob [0-9a-f]{40,64}\t'.preg_quote($step->lockFile, '/').'(?:\0|\z)/D', $listing)) {
            return null;
        }

        $platform = $dependencies instanceof CheckSnapshot ? $dependencies->platform : $this->platformOf($head);

        return null === $platform ? null : GatesCacheKey::of($listing, $platform);
    }

    // Main's files for a head that left them as they were where it branched off, because the job checks its merge with main, which then holds main's.
    private function listingOf(CheckedHead $head, GatesCacheStep $step): ?string
    {
        $listing = $this->listingAt($head->commit, $head, $step);

        if (null === $listing || $head->isMain()) {
            return $listing;
        }

        $base = $this->git->answer($head->repository, ['merge-base', 'HEAD', $head->commit]);

        return null !== $base && $listing === $this->listingAt($base, $head, $step) ? $this->listingAt('HEAD', $head, $step) : $listing;
    }

    private function listingAt(string $commit, CheckedHead $head, GatesCacheStep $step): ?string
    {
        return $this->git->answer($head->repository, ['ls-tree', '-r', '-z', '--full-tree', $commit, '--', $step->lockFile, $step->gatesFolder]);
    }

    private function warnWithout(CheckedHead $head, string $reason): void
    {
        $this->logger->warning(self::WITHOUT, ['head' => $head->commit, 'reason' => $reason]);
    }

    // A failed probe costs only the cache, because the check itself may still run; an engine that is down fails the check's own job next.
    private function platformOf(CheckedHead $head): ?string
    {
        $step = $this->gate->dependencyStep($head->configuredCommand);

        if (!$step instanceof DependencyStep) {
            return null;
        }

        try {
            $platform = $this->jobs->platformIn($head->image, $step, $head->commit);
        } catch (DockerEngineFailed|JobEventNotRecorded $failure) {
            $this->warn(self::WITHOUT, $head->commit, $failure);

            return null;
        }

        if (null === $platform) {
            $this->warnWithout($head, 'the probe job named no usable platform');
        }

        return $platform;
    }

    // Locked from the folder's first touch to its removal, because a second check of the same commit would otherwise empty the folder the running one fills.
    private function started(CheckedHead $head, GatesCacheStep $step, GatesCacheKey $key): ?GatesCacheRun
    {
        $lock = $this->runLockOf($head->commit);
        $folder = new JobKeptFolder($this->runs.'/'.$head->commit);

        try {
            if (!$lock->acquire()) {
                return null;
            }

            // Emptied first, because a crashed run of the same commit can have left half a cache.
            $this->filesystem->remove($folder->hostPath);
            $this->filesystem->mkdir($folder->hostPath, 0o700);
        } catch (IOException|ExceptionInterface $failure) {
            $this->warn(self::WITHOUT, $head->commit, $failure);
            $this->release($lock, $head->commit);

            return null;
        }

        return new GatesCacheRun($step, $this->gateStepOf($head, $step), new GatesCacheOrigin($head->repository, $head->commit, $key), $folder, $lock, $this->leaseFor($head, $key));
    }

    private function warn(string $message, string $commit, Throwable $failure): void
    {
        $this->logger->warning($message, ['head' => $commit, 'exception' => $failure]);
    }

    private function releaseTheLease(GatesCacheRun $run): void
    {
        try {
            $run->lease?->release();
        } catch (ExceptionInterface $failure) {
            $this->warn('The gates cache a check started from could not be released.', $run->origin->commit, $failure);
        }
    }

    private function release(LockInterface $lock, string $commit): void
    {
        try {
            $lock->release();
        } catch (ExceptionInterface $failure) {
            $this->warn('The gates cache lock of a check could not be released.', $commit, $failure);
        }
    }

    // Main starts from its own key only, as in CI, because what it saves under that key must not carry another key's results along.
    private function leaseFor(CheckedHead $head, GatesCacheKey $key): ?GatesCacheLease
    {
        try {
            return $head->isMain() ? $this->caches->leaseOfTheKey($head->repository, $key) : $this->caches->leaseOfTheKeyOrTheNewest($head->repository, $key);
        } catch (IOException|UnexpectedValueException|ExceptionInterface $failure) {
            $this->warn('A check starts from an empty gates cache, because the saved one could not be read.', $head->commit, $failure);

            return null;
        }
    }
}
