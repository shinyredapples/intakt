<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Git\Contract\GitStream;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

// Where a build starts, read from its clone, because the job gets the clone read-only and the branch on the remote can move meanwhile.
final readonly class CloneHead
{
    private const string ID = '/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D';

    public function __construct(
        private HardenedGit $hardened,
    ) {
    }

    // Null for a clone git cannot read, because the job itself then says what is wrong with it.
    public function of(string $clone): ?string
    {
        try {
            $call = $this->hardened->call($clone, 'rev-parse', '--verify', '--end-of-options', 'HEAD^{commit}');
            $process = new Process([...$call->command], $call->directory, [...$call->environment], null, GitStream::SECONDS);
            $process->run();
        } catch (ExceptionInterface|RepositoryAttributesRefused) {
            return null;
        }

        $head = trim($process->getOutput());

        return $process->isSuccessful() && 1 === preg_match(self::ID, $head) ? $head : null;
    }
}
