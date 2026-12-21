<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// Checked against the project's mirror, because the checks need a bare repository whose HEAD names main, and the build clone's HEAD names the task's branch.
final readonly class HandBackFile
{
    public function __construct(
        private BuildCheckout $checkout,
        private Filesystem $filesystem,
        // A file of its own for each check, beside the prompts, because the checks read a bundle from a path.
        #[Autowire('%kernel.project_dir%/var/hand-backs')]
        private string $bundleFolder,
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(HandBack): T $check
     *
     * @return T|string
     */
    public function check(BuildTaskRequest $request, string $bundle, Closure $check): mixed
    {
        try {
            return $this->checkedIn($request, $bundle, $check);
        } catch (IOException|BuildCheckoutFailed $failure) {
            // Also after a passed check, because a file that cannot be removed leaves the untrusted bundle on disk.
            return $failure->getMessage();
        }
    }

    /**
     * @template T
     *
     * @param Closure(HandBack): T $check
     *
     * @return T
     */
    private function checkedIn(BuildTaskRequest $request, string $bundle, Closure $check): mixed
    {
        $this->filesystem->mkdir($this->bundleFolder, 0o700);
        $file = $this->filesystem->tempnam($this->bundleFolder, 'handback-', '.bundle');

        try {
            // Inside the try, because tempnam already made the file, and a write that fails must not leave it behind.
            $this->filesystem->dumpFile($file, $bundle);

            // No credentials, because the build job mounts none yet, so there is nothing to redact; a merge of main only for the rework a move of main released, because no other build is asked for one.
            return $check(new HandBack($this->checkout->mirrorOf($request->project), $request->branch, $file, $request->mergeMain, new JobCredentials()));
        } finally {
            $this->filesystem->remove($file);
        }
    }
}
