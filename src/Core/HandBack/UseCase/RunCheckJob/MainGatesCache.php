<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\RunCheckJob;

use FilesystemIterator;
use Intakt\Core\HandBack\Domain\FinishedGates;
use Intakt\Core\HandBack\Domain\GatesCacheKey;
use Intakt\Core\HandBack\Domain\GatesCacheOrigin;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobKeptFolder;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Plugin\Gate\Contract\DependencyStep;
use Intakt\Plugin\Gate\Contract\Gate;
use Intakt\Plugin\Gate\Contract\GatesCacheStep;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Throwable;
use UnexpectedValueException;

// Main's checks alone leave a gates cache, because PHPStan's is PHP that a later check runs, so a change nobody approved must never write one. A failure here is logged and never thrown, because the check's verdict must not depend on it.
final readonly class MainGatesCache
{
    // Must stay the file name docker/job/check.sh writes its list of static gates under.
    public const string STATIC_GATES = 'static-gates';

    private const string RUN_LOCK = 'intakt-gates-cache-run-';

    private const string NOT_SAVING = 'A check of main runs without saving its gates cache.';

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

    public function runFor(CheckedHead $head, ?CheckSnapshot $dependencies): ?GatesCacheRun
    {
        $step = $head->isMain() ? $this->gate->gatesCacheStep($head->configuredCommand) : null;

        if (!$step instanceof GatesCacheStep) {
            return null;
        }

        $key = $this->keyOf($head, $step, $dependencies);

        return $key instanceof GatesCacheKey ? $this->started($step, new GatesCacheOrigin($head->repository, $head->commit, $key)) : null;
    }

    // Saved by what finished and not by the verdict, because a cache kept only by a passing check stops moving while main's tests are red.
    public function save(GatesCacheRun $run, ?JobResult $result, ?string $lastStep): void
    {
        $staticGates = $result?->output->contents(self::STATIC_GATES) ?? '';

        if (!FinishedGates::in($lastStep ?? '')->holdEveryStaticGateOf($staticGates)) {
            return;
        }

        try {
            // An empty folder is what a gate that reads no cache variable leaves, and it would push a real cache out of the store.
            if (new FilesystemIterator($run->folder->hostPath)->valid()) {
                $this->caches->save($run->folder->hostPath, $run->origin);
            }
        } catch (IOException|UnexpectedValueException|ExceptionInterface $failure) {
            // Also PHP's own exception for a folder that cannot be listed, because the job chose the modes of what it wrote.
            $this->warn('Saving the gates cache of a check of main failed.', $run->origin->commit, $failure);
        }
    }

    public function discard(GatesCacheRun $run): void
    {
        try {
            $this->filesystem->remove($run->folder->hostPath);
        } catch (IOException $failure) {
            $this->warn('The gates cache folder of a check of main could not be removed.', $run->origin->commit, $failure);
        }

        // On its own, so a folder that cannot be removed never keeps the commit locked.
        $this->release($run);
    }

    private function keyOf(CheckedHead $head, GatesCacheStep $step, ?CheckSnapshot $dependencies): ?GatesCacheKey
    {
        $listing = $this->git->answer($head->repository, ['ls-tree', '-r', '-z', '--full-tree', $head->commit, '--', $step->lockFile, $step->gatesFolder]);

        if (null === $listing) {
            $this->warnNotSaving($head, 'git could not list the lock file and the files of the gates');

            return null;
        }

        // No cache without a lock file, because the analysers' results then depend on packages no key can name.
        if (1 !== preg_match('/(?:\A|\0)100(?:644|755) blob [0-9a-f]{40,64}\t'.preg_quote($step->lockFile, '/').'(?:\0|\z)/D', $listing)) {
            return null;
        }

        $platform = $dependencies instanceof CheckSnapshot ? $dependencies->platform : $this->platformOf($head);

        return null === $platform ? null : GatesCacheKey::of($listing, $platform);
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
            $this->warn(self::NOT_SAVING, $head->commit, $failure);

            return null;
        }

        if (null === $platform) {
            $this->warnNotSaving($head, 'the probe job named no usable platform');
        }

        return $platform;
    }

    // Locked from the folder's first touch to its removal, because a second check of the same commit would otherwise empty the folder the running one fills.
    private function started(GatesCacheStep $step, GatesCacheOrigin $origin): ?GatesCacheRun
    {
        // Never released by the lock's destructor, because a release that fails there would throw past the check's verdict.
        $lock = $this->locks->createLock(
            self::RUN_LOCK.$origin->commit,
            ttl: null,
            autoRelease: false,
        );
        $run = new GatesCacheRun($step, $origin, new JobKeptFolder($this->runs.'/'.$origin->commit), $lock);

        try {
            if (!$lock->acquire()) {
                return null;
            }

            // Emptied first, because a crashed run of the same commit can have left half a cache.
            $this->filesystem->remove($run->folder->hostPath);
            $this->filesystem->mkdir($run->folder->hostPath, 0o700);

            return $run;
        } catch (IOException|ExceptionInterface $failure) {
            $this->warn(self::NOT_SAVING, $origin->commit, $failure);
            $this->release($run);

            return null;
        }
    }

    private function warn(string $message, string $commit, Throwable $failure): void
    {
        $this->logger->warning($message, ['head' => $commit, 'exception' => $failure]);
    }

    private function warnNotSaving(CheckedHead $head, string $reason): void
    {
        $this->logger->warning(self::NOT_SAVING, ['head' => $head->commit, 'reason' => $reason]);
    }

    private function release(GatesCacheRun $run): void
    {
        try {
            $run->lock->release();
        } catch (ExceptionInterface $failure) {
            $this->warn('The gates cache lock of a check of main could not be released.', $run->origin->commit, $failure);
        }
    }
}
