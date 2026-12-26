<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMovedMains;

use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\HandBack\Contract\CheckJobNotRecorded;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\HandBack\UseCase\CheckMainHead\CheckMainHead;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckedHead;
use Intakt\Plugin\Gate\Contract\Gate;
use Intakt\Plugin\Gate\Contract\GatesCacheStep;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Psr\Log\LoggerInterface;

final readonly class MovedMainCheck
{
    public function __construct(
        private Gate $gate,
        private ConfiguredRepositories $repositories,
        private BuildCheckout $checkout,
        private CheckMainHead $mains,
        private RepositoryGit $git,
        private GatesCaches $caches,
        private LoggerInterface $logger,
    ) {
    }

    public function run(string $project, string $image): void
    {
        $step = $this->gate->gatesCacheStep(null);
        $repository = $this->repositories->nameOf($project);

        // Before the fetch, because without a cache to save, or a remote to ask, there is nothing to keep current.
        if (!$step instanceof GatesCacheStep || null === $repository) {
            return;
        }

        $this->checkout->updateMirror($project, 'https://github.com/'.$repository);
        $main = $this->mains->headOf($this->checkout->mirrorOf($project), $image, null);

        if ($this->canLeaveACache($main, $step) && !$this->caches->areCurrentWith($main->repository, $main->commit)) {
            $outcome = $this->checked($main);
            $this->logger->info('Checked the head of main of project "{project}" for the gates cache: {verdict}', ['project' => $project, 'head' => $main->commit, 'verdict' => $outcome->verdict->value]);
        }
    }

    // No check for a tree without the lock file, because no cache is ever kept for one.
    private function canLeaveACache(CheckedHead $main, GatesCacheStep $step): bool
    {
        return $this->git->succeeds($main->repository, ['cat-file', '-e', $main->commit.':'.$step->lockFile]);
    }

    // Marked by the end of the job and never by its verdict, because a red main must not stop the cache; a job that never ran leaves no mark, so the next look tries the head again.
    private function checked(CheckedHead $main): CheckJobOutcome
    {
        $this->caches->startCheckOf($main->repository);

        try {
            $outcome = $this->mains->check($main);
        } catch (CheckJobNotRecorded $failure) {
            // Marked too, because the job ran in full and only the ledger's line about its end is missing.
            $this->caches->endCheckOf($main->repository, $main->commit);

            throw $failure;
        }

        $this->caches->endCheckOf($main->repository, $main->commit);

        return $outcome;
    }
}
