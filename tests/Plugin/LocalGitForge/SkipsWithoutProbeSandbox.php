<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Symfony\Component\Process\Process;

// A host that refuses unprivileged namespaces can run no probe at all, so a test that needs a probe to run is skipped there instead of reading a broken path as its failure.
trait SkipsWithoutProbeSandbox
{
    private static function skipWithoutProbeSandbox(): void
    {
        $sandbox = new Process(['unshare', '--map-root-user', '--mount', '--pid', '--fork', '--kill-child', '--mount-proc', '--net', 'true']);
        $sandbox->run();

        if (!$sandbox->isSuccessful()) {
            self::markTestSkipped('This host refuses the namespaces of the probe sandbox: '.trim($sandbox->getErrorOutput()));
        }
    }
}
