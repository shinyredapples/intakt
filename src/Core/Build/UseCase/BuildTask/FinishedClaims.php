<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use DateInterval;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\Contract\BuildServices;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

// The claims whose build ran to its end, passed or not, so a copy of the message handed out after the run builds nothing. A worker that died marks nothing, so the copy handed out after it builds the task once.
final readonly class FinishedClaims
{
    // A week, because the transport hands a copy out again within hours, so no copy outlives the mark.
    private const string KEPT_FOR = 'P7D';

    public function __construct(
        #[Autowire(service: BuildServices::FINISHED_CLAIMS)]
        private CacheItemPoolInterface $pool,
        private LoggerInterface $logger,
    ) {
    }

    public function finished(BuildClaimedTask $claimed): bool
    {
        return $this->pool->getItem($this->keyOf($claimed))->isHit();
    }

    public function markFinished(BuildClaimedTask $claimed): void
    {
        try {
            $saved = $this->pool->save($this->pool->getItem($this->keyOf($claimed))->set(true)->expiresAfter(new DateInterval(self::KEPT_FOR)));
        }
        // Boundary: the build already ran and its steps are in the ledger, so a pool that cannot be written only lets a late copy build the task again, which the log line explains.
        catch (Throwable $failure) {
            $this->logger->warning('The end of the build of issue {issue} of project "{project}" was not recorded, so a late copy of its message builds it again: {failure}', ['issue' => $claimed->issue, 'project' => $claimed->project, 'failure' => $failure->getMessage()]);

            return;
        }

        if (!$saved) {
            $this->logger->warning('The end of the build of issue {issue} of project "{project}" was not recorded, so a late copy of its message builds it again: the pool refused the write.', ['issue' => $claimed->issue, 'project' => $claimed->project]);
        }
    }

    // One claim: the claim time tells a claim of the task taken again later from the one this copy belongs to. Length-prefixed, so no project name can make the key of another project's claim.
    private function keyOf(BuildClaimedTask $claimed): string
    {
        return hash('sha256', sprintf('%d:%s:%d:%d:%s', strlen($claimed->project), $claimed->project, $claimed->issue, $claimed->slot, $claimed->claimedAt->format('U.u')));
    }
}
