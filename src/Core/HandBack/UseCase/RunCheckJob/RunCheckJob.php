<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\RunCheckJob;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\HandBack\Contract\CheckJob;
use Intakt\Core\HandBack\Contract\CheckJobNotRecorded;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\CheckJobs;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HandBackBranchRefused;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\Contract\RefusedHandBack;
use Intakt\Core\HandBack\UseCase\CheckHandBack\CheckHandBack;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobRefused;
use NoDiscard;
use Override;

final readonly class RunCheckJob implements CheckJobs
{
    public const string MIRROR = CheckHeadInJob::MIRROR;

    public const string BUNDLE = '/input/handback.bundle';

    public const string RESULT = CheckHeadInJob::RESULT;

    public const string LOG = CheckHeadInJob::LOG;

    public function __construct(
        private CheckHandBack $handBacks,
        private LostContentCheck $lostContent,
        private CheckHeadInJob $heads,
    ) {
    }

    /**
     * @throws HandBackBranchRefused
     * @throws HandBackNotChecked
     * @throws RepositoryAttributesRefused
     * @throws JobRefused
     * @throws DockerEngineFailed
     * @throws JobEventNotRecorded
     * @throws CheckJobNotRecorded
     */
    #[Override]
    #[NoDiscard]
    public function run(CheckJob $job): CheckJobOutcome|RefusedHandBack
    {
        $accepted = $this->handBacks->check($job->handBack);

        if ($accepted instanceof RefusedHandBack) {
            return $accepted;
        }

        $repository = $this->absolute($job->handBack->repository);
        $lost = $this->lostContent->of($repository, $accepted->head, [...$job->namedByThePlan]);

        if ([] !== $lost) {
            return new CheckJobOutcome(CheckVerdict::LostContent, lostContent: $lost);
        }

        return $this->heads->run(new CheckedHead(
            $repository,
            $accepted->head,
            $job->image,
            $job->configuredCommand,
            [self::BUNDLE, $job->handBack->branch],
            [new JobInput($this->absolute($job->handBack->bundle), self::BUNDLE)],
        ));
    }

    private function absolute(string $path): string
    {
        // The hand-back check found both, so a path that no longer resolves was removed under it.
        $absolute = realpath($path);

        if (false === $absolute) {
            throw HandBackNotChecked::in($path, 'it is gone');
        }

        return $absolute;
    }
}
