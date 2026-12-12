<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateInterval;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\BootState;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\BootRecord;
use Symfony\Component\Clock\ClockInterface;

// One conditional update, because the worker that stored main's pass holds the claim from its insert: while its canary runs, a head changes no row, so main's canary runs once.
final readonly class MainCanaryClaims
{
    // Above the install limit (600 seconds) plus the probe limit (240 seconds), because a claim this old belongs to a worker that stopped.
    public const string HOLD = 'PT20M';

    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
    ) {
    }

    // Never inserts, because a claim needs main's stored pass.
    public function claim(BootKey $key): bool
    {
        $now = $this->clock->now();
        $sql = 'UPDATE '.BootRecord::TABLE.' SET '.BootRecord::CANARY_CLAIMED_AT.' = ? WHERE project = ? AND main_commit = ? AND tool_fingerprint = ? AND state = ? AND ('.BootRecord::CANARY_CLAIMED_AT.' IS NULL OR '.BootRecord::CANARY_CLAIMED_AT.' < ?)';

        return 1 === $this->entities->getConnection()->executeStatement(
            $sql,
            [$now, $key->project, $key->main->hash, $key->toolFingerprint, BootState::Booted->value, $now->sub(new DateInterval(self::HOLD))],
            [BootRecord::DATE_TYPE, Types::STRING, Types::STRING, Types::STRING, Types::STRING, BootRecord::DATE_TYPE],
        );
    }
}
