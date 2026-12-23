<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Closure;
use DateTimeInterface;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Job\Contract\JobInput;
use SplFileInfo;
use SplFileObject;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Exception\AccessDeniedException;
use Symfony\Component\Finder\Finder;

// The login a build job holds, as a read-only input file, because a command line is shown in process lists and messages and a job takes no environment from the orchestrator.
final readonly class BuildLoginFile
{
    private const string PREFIX = 'build-login-';

    private const int LEFT_BEHIND_AFTER_SECONDS = RunBuildJob::SECONDS + 60;

    public function __construct(
        private Filesystem $filesystem,
        private ClockInterface $clock,
        // Beside the prompts, because the engine mounts host paths and this folder is one it can.
        #[Autowire('%kernel.project_dir%/var/prompts')]
        private string $folder,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(JobInput...): T $run
     *
     * @return T
     *
     * @throws IOException
     */
    public function whileMounted(?AccountLogin $login, Closure $run): mixed
    {
        if (!$login instanceof AccountLogin) {
            return $run();
        }

        $this->removeLeftBehind();
        $held = $this->written($login);

        try {
            return $run(new JobInput($held->getPathname(), RunBuildJob::LOGIN));
        } finally {
            $this->removeQuietly($held->getPathname());
        }
    }

    // Because a killed worker never reaches the finally that removes its login; past the job's time limit and only once its lock is free, so no login a job still needs is removed.
    private function removeLeftBehind(): void
    {
        // A folder that cannot be listed is left as it is, because Finder would fail the build for a cleanup that only has to happen some time.
        if (!is_dir($this->folder) || !is_readable($this->folder)) {
            return;
        }

        try {
            $leftBehind = new Finder()->files()->in($this->folder)->depth('== 0')->name(self::PREFIX.'*')->filter($this->isFree(...))->date('before '.$this->clock->now()->modify(sprintf('-%d seconds', self::LEFT_BEHIND_AFTER_SECONDS))->format(DateTimeInterface::ATOM));
            $this->filesystem->remove($leftBehind);
        } catch (IOException|AccessDeniedException) {
            // Ignored, because another worker may be removing the same file, and a file that stays is tried again before the next build.
        }
    }

    // A file that cannot be opened counts as in use, because only a lock that was got proves that its owner is gone, so @ hides no reason that matters.
    private function isFree(SplFileInfo $file): bool
    {
        $handle = @fopen($file->getPathname(), 'r');

        if (false === $handle) {
            return false;
        }

        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return $free;
    }

    // Locked until the returned file is let go, because a lock dies with its process and so tells a login in use from one a killed worker left.
    private function written(AccountLogin $login): SplFileObject
    {
        $this->filesystem->mkdir($this->folder, 0o700);
        $file = $this->filesystem->tempnam($this->folder, self::PREFIX);
        $held = new SplFileObject($file);

        if (!$held->flock(LOCK_EX)) {
            throw $this->notWritten($file, 'The login file of the build job cannot be locked.');
        }

        // A failed write throws a new exception without the write's own, because a trace of that one holds the login.
        try {
            $this->filesystem->appendToFile($file, $login->token());
        } catch (IOException $failed) {
            throw $this->notWritten($file, $failed->getMessage());
        }

        return $held;
    }

    private function notWritten(string $file, string $reason): IOException
    {
        $this->removeQuietly($file);

        return new IOException($reason, path: $file);
    }

    // A failed removal is dropped, because it must hide neither the job's outcome nor its failure, and removeLeftBehind() tries the file again.
    private function removeQuietly(string $file): void
    {
        try {
            $this->filesystem->remove($file);
        } catch (IOException) {
        }
    }
}
