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

// A head takes over main's canary with one conditional update of main's stored boot pass, keyed like main's canary outcome, because the worker that stored the pass holds the claim from its insert: while that worker's canary runs, a head whose canary failed changes no row, so main's canary runs once and raises one alert.
final readonly class MainCanaryClaims
{
    // Above the probe step's install limit (600 seconds) plus its probe limit (240 seconds) and the export around them, so a claim this old belongs to a worker that stopped before it stored main's canary outcome, and another worker may take it over.
    public const string HOLD = 'PT20M';

    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
    ) {
    }

    // False when no booted row is stored for the key, or another worker holds a claim younger than HOLD; a row stored before claims existed holds none. A row is never inserted here, because a claim needs main's stored pass.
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
