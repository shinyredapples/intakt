<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMainHead;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\HandBack\Contract\CheckJobNotRecorded;
use Intakt\Core\HandBack\Contract\CheckJobOutcome;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\UseCase\CheckHandBack\RepositoryGit;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckedHead;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckHeadInJob;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobEventNotRecorded;
use Intakt\Core\Job\Contract\JobRefused;
use NoDiscard;

final readonly class CheckMainHead
{
    // In the place of a bundle's path, which is always absolute, so docker/job/check.sh never takes one for the other.
    private const string MAIN = '--main';

    public function __construct(
        private RepositoryGit $git,
        private CheckHeadInJob $heads,
    ) {
    }

    /**
     * @throws MainNotChecked
     * @throws RepositoryAttributesRefused
     * @throws JobRefused
     * @throws DockerEngineFailed
     * @throws JobEventNotRecorded
     * @throws CheckJobNotRecorded
     */
    #[NoDiscard]
    public function run(string $repository, string $image, ?string $configuredCommand): CheckJobOutcome
    {
        $folder = $this->folderOf($repository);
        $main = $this->headOf($folder);

        try {
            return $this->heads->run(new CheckedHead($folder, $main, $image, $configuredCommand, [self::MAIN, $main]));
        } catch (HandBackNotChecked $failure) {
            // Named anew, because the lock file reader shared with the pre-push check speaks of a hand-back, which main has none of.
            throw MainNotChecked::in($folder, 'git could not read the lock files of its head', $failure);
        }
    }

    private function folderOf(string $repository): string
    {
        // An empty path is refused, because realpath() resolves it to the working folder.
        $folder = '' === $repository ? false : realpath($repository);

        if (false === $folder || !is_dir($folder)) {
            throw MainNotChecked::in($repository, 'there is no such folder');
        }

        return $folder;
    }

    // Read once here and given to the job by its id, so the job checks the commit its result is stored under, also when main moves meanwhile.
    private function headOf(string $folder): string
    {
        $main = $this->git->answer($folder, ['rev-parse', '--verify', '--quiet', 'HEAD^{commit}']) ?? '';

        if ('' === $main) {
            throw MainNotChecked::in($folder, 'it is no bare repository whose HEAD names a commit');
        }

        return $main;
    }
}
