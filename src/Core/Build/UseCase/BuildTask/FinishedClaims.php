<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Closure;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Domain\FinishedBuildClaim;
use Symfony\Component\Clock\ClockInterface;

// The claims whose build ran to its end, passed or not, or was given up before its first step, so a copy of the message handed out after the run builds nothing, also after a deploy or a cleared cache. A worker that died marks nothing, so the copy handed out after it builds the task once.
final readonly class FinishedClaims
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    public function finished(BuildClaimedTask $claimed): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM '.FinishedBuildClaim::TABLE.' WHERE claim = ?', [$this->keyOf($claimed)]);
    }

    // Anything but the unique key goes to the caller, because the build already ran and a mark that is not written would let a late copy build it again.
    public function markFinished(BuildClaimedTask $claimed): void
    {
        try {
            $record = new FinishedBuildClaim($this->keyOf($claimed), $this->clock->now()->setTimezone(new DateTimeZone('UTC')));
            $this->connection->insert(FinishedBuildClaim::TABLE, $record->row(), FinishedBuildClaim::rowTypes());
        } catch (UniqueConstraintViolationException) {
            // Nothing to do, because a run of the same claim that ended first marked it already.
            return;
        }
    }

    // One transaction, because the Doctrine transport writes on the same connection, so a worker killed at any point leaves either both or neither: never a queued release whose claim a later delivery can still build.
    /**
     * @param Closure(): void $release
     */
    public function markFinishedWith(BuildClaimedTask $claimed, Closure $release): void
    {
        $this->connection->transactional(function () use ($claimed, $release): void {
            $release();
            $this->markFinished($claimed);
        });
    }

    // One claim: the claim time tells a claim of the task taken again later from the one this copy belongs to. Length-prefixed, so no project name can make the key of another project's claim.
    private function keyOf(BuildClaimedTask $claimed): string
    {
        return hash('sha256', sprintf('%d:%s:%d:%d:%s', strlen($claimed->project), $claimed->project, $claimed->issue, $claimed->slot, $claimed->claimedAt->format('U.u')));
    }
}
