<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Plugin\Forge\Contract\JobCredentials;
use LogicException;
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
    public function check(BuildTaskRequest $request, BuildJobOutcome $built, Closure $check): mixed
    {
        try {
            return $this->checkedIn($request, $built, $check);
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
    private function checkedIn(BuildTaskRequest $request, BuildJobOutcome $built, Closure $check): mixed
    {
        // Never null, because the checks run only after a build job that built, and such a job always hands back a bundle.
        $bundle = $built->bundle ?? throw new LogicException('the checks run only after a build job that handed back a bundle');
        $this->filesystem->mkdir($this->bundleFolder, 0o700);
        $file = $this->filesystem->tempnam($this->bundleFolder, 'handback-', '.bundle');

        try {
            // Inside the try, because tempnam already made the file, and a write that fails must not leave it behind.
            $this->filesystem->dumpFile($file, $bundle);

            // A merge of main only for the rework a move of main released, because no other build is asked for one.
            return $check(new HandBack($this->checkout->mirrorOf($request->project), $request->branch, $file, $request->mergeMain, $this->credentialsOf($built)));
        } finally {
            $this->filesystem->remove($file);
        }
    }

    // Here for both checks, because the pre-push check strips the original bundle again and with other credentials it would test another head than the one that is pushed.
    private function credentialsOf(BuildJobOutcome $built): JobCredentials
    {
        return $built->login instanceof AccountLogin ? new JobCredentials($built->login->token()) : new JobCredentials();
    }
}
