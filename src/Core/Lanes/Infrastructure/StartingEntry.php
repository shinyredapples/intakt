<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Lanes\Domain\PushedHead;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

// Kept in one place because a new column must start the same way when a head is queued fresh and when it replaces an older one.
final readonly class StartingEntry
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';
    private const array TYPES = ['id' => UuidType::NAME, 'project' => Types::STRING, 'change_id' => Types::STRING, 'head' => Types::STRING, 'look_again_at' => self::UTC_INSTANT, 'pending_since' => self::UTC_INSTANT, 'ci_finished_at' => self::UTC_INSTANT, 'looks' => Types::INTEGER, 'ci_mark_look' => Types::INTEGER, 'no_runs_since' => self::UTC_INSTANT, 'ci_read_at' => self::UTC_INSTANT, 'ci_nudged_at' => self::UTC_INSTANT, 'handed_over_at' => self::UTC_INSTANT, 'run_seen_look' => Types::INTEGER, 'blocker' => Types::BOOLEAN, 'boot_failure' => Types::TEXT, 'held_by' => Types::STRING, 'waits_for_main' => Types::BOOLEAN];

    /** @var array<string, mixed> */
    public array $values;

    // A head handed back after a failed boot starts with its reason, because its entry may be missing (a round start takes it) and the Maintainer must never find a parked head without one.
    public function __construct(PushedHead $pushed, DateTimeImmutable $at, ?string $bootFailure = null)
    {
        $this->values = ['id' => Uuid::v7(), 'project' => $pushed->project, 'change_id' => $pushed->change->value, 'head' => $pushed->head->hash, 'look_again_at' => $at, 'pending_since' => null, 'ci_finished_at' => null, 'looks' => 0, 'ci_mark_look' => null, 'no_runs_since' => null, 'ci_read_at' => null, 'ci_nudged_at' => null, 'handed_over_at' => null, 'run_seen_look' => 0, 'blocker' => false, 'boot_failure' => $bootFailure, 'held_by' => null, 'waits_for_main' => false];
    }

    /**
     * @return array<string, string>
     */
    public function types(): array
    {
        return self::TYPES;
    }

    /**
     * @param list<string> $except
     *
     * @return list<string>
     */
    public function columns(array $except = []): array
    {
        return array_values(array_diff(array_keys($this->values), $except));
    }

    /**
     * @param list<string> $except
     *
     * @return array{list<string>, list<mixed>, list<string>}
     */
    public function expressions(array $except = []): array
    {
        $expressions = [];
        $params = [];
        $types = [];
        foreach ($this->columns($except) as $column) {
            // A NULL stays a literal because PostgreSQL cannot type a bound NULL in a SELECT list.
            $value = $this->values[$column];
            $expressions[] = null === $value ? 'NULL' : '?';
            if (null !== $value) {
                $params[] = $value;
                $types[] = self::TYPES[$column];
            }
        }

        return [$expressions, $params, $types];
    }
}
