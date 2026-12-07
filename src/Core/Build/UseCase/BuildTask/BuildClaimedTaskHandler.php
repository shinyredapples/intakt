<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

// The same use case intakt:build:task runs, so a build the lane starts records its steps in the ledger exactly as one started by hand.
#[AsCommandHandler(handles: BuildClaimedTask::class)]
final readonly class BuildClaimedTaskHandler
{
    /**
     * @param array<string, string> $images
     */
    public function __construct(
        private BuildTask $buildTask,
        private ConfiguredRepositories $repositories,
        // The review job's image, because it is the project image with the job tools the build job runs too.
        #[Autowire(param: ReviewServices::JOB_IMAGES)]
        private array $images,
        #[Autowire(param: BuildServices::CLONES_DIRECTORY)]
        private string $clones,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    // The queue hands a message out again once it was out longer than the transport's redeliver_timeout, which a long build can pass, so the task's lock is held for the whole run: a copy handed out while the build still runs finds it held and ends. A worker that died frees its lock, so the copy then builds the task again. The outcome is not read here, because every step it names is already in the ledger.
    public function __invoke(BuildClaimedTask $claimed): void
    {
        $request = $this->requestFor($claimed);
        $lock = $this->locks->createLock(
            self::runLockKeyOf($claimed),
            ttl: null,
            autoRelease: true,
        );

        if (!$lock->acquire(blocking: false)) {
            $this->logger->info('The build of issue {issue} of project "{project}" is still running, so its message handed out again ends.', ['issue' => $claimed->issue, 'project' => $claimed->project]);

            return;
        }

        try {
            (void) $this->buildTask->run($request);
        } catch (BuildStepNotRecorded|PushRemoteRefused $failure) {
            throw ClaimedTaskNotBuilt::stopped($claimed, $failure);
        } finally {
            // The clone is the build's scratch copy: the pushed branch and the ledger keep what the build made, so nothing reads the folder after the run.
            new Filesystem()->remove($request->directory);
            $lock->release();
        }
    }

    // Length-prefixed, so no project name can make the key of another project's task.
    public static function runLockKeyOf(BuildClaimedTask $claimed): string
    {
        return 'build-claimed-task-'.hash('sha256', strlen($claimed->project).':'.$claimed->project.':'.$claimed->issue);
    }

    private function requestFor(BuildClaimedTask $claimed): BuildTaskRequest
    {
        $repository = $this->repositories->nameOf($claimed->project) ?? throw ClaimedTaskNotBuilt::withoutRepository($claimed);
        $image = $this->images[$claimed->project] ?? throw ClaimedTaskNotBuilt::withoutImage($claimed);

        return new BuildTaskRequest(
            $claimed->project,
            $claimed->issue,
            'https://github.com/'.$repository,
            $claimed->branch(),
            $this->cloneFolderFor($claimed),
            $image,
        );
    }

    // A fresh folder for every build, because the clone step refuses a folder that exists and an earlier build of the same task or slot leaves its folder behind.
    private function cloneFolderFor(BuildClaimedTask $claimed): string
    {
        return sprintf('%s/slot-%d-issue-%d-%s', $this->clones, $claimed->slot, $claimed->issue, bin2hex(random_bytes(6)));
    }
}
