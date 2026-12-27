<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\HardenedGit;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Plugin\Forge\Contract\BinaryFiles;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\UuidV7;

// From the project's mirror, because the landing pushed from it, so it holds main before and after, while the round's own checkout is gone and held the head as reviewed.
final readonly class LandedChanges
{
    private const int GIT_SECONDS = 60;

    // As LocalGitForge writes a change's diff, so the reviewer reads the merged change in the form it reads every other.
    private const array DIFF = ['-c', 'core.quotePath=true', 'diff', '--full-index', '--src-prefix=a/', '--dst-prefix=b/', '--no-color', '--no-ext-diff', '--no-textconv', '--text', '--no-renames', '--ignore-submodules=none'];

    public function __construct(
        private BuildCheckout $mirrors,
        private HeadClones $clones,
        private LoggerInterface $logger,
        private HardenedGit $hardened = new HardenedGit(),
        private BinaryFiles $binaryFiles = new BinaryFiles(),
    ) {
    }

    /**
     * @template T
     *
     * @param Closure(LandedChange): T $review
     *
     * @return T
     *
     * @throws BuildCheckoutFailed
     * @throws ExceptionInterface
     * @throws ForgeReadFailed
     * @throws RepositoryAttributesRefused
     */
    public function checkedOut(CatchUpDue $due, UuidV7 $run, Closure $review): mixed
    {
        $commits = new CommitRange(new CommitId($due->main), new CommitId($due->landed));
        $mirror = $this->mirrors->mirrorOf($due->project);
        // Between the landing's own two commits and never against today's main, because main moves on and would show what others changed.
        $diff = $this->binaryFiles->named(
            $this->read($mirror, ...self::DIFF, ...[$commits->base->hash, $commits->head->hash, '--']),
            fn (string $blob): string => $this->read($mirror, 'cat-file', 'blob', $blob),
        );
        $clone = $this->clones->cloneForRun($run, $mirror, $commits->head);

        try {
            return $review(new LandedChange($run, $commits, new Checkout($clone), $diff));
        } finally {
            $this->removeKeepingTheResult($clone);
        }
    }

    /**
     * @throws ExceptionInterface
     * @throws RepositoryAttributesRefused
     */
    private function read(string $mirror, string ...$arguments): string
    {
        $call = $this->hardened->callInBareRepository($mirror, ...$arguments);

        return new Process([...$call->command], $call->directory, [...$call->environment], null, self::GIT_SECONDS)->mustRun()->getOutput();
    }

    // Caught, because an exception thrown in finally would replace the verdict, and the review would be paid for again.
    private function removeKeepingTheResult(string $clone): void
    {
        try {
            $this->clones->remove($clone);
        } catch (IOException $left) {
            $this->logger->warning('The checkout of a catch-up review was left behind: {reason}', ['reason' => $left->getMessage()]);
        }
    }
}
