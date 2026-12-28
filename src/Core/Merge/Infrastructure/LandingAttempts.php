<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Merge\Domain\AttemptOpening;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandedBranchDecision;
use Intakt\Core\Merge\Domain\LandingAttempt;
use Intakt\Core\Merge\Domain\LandingIdentity;

// Written by plain statements on the slot's connection, so an attempt commits with the turn that made it.
final readonly class LandingAttempts
{
    private const string UTC_INSTANT = 'utc_datetime_immutable';

    private const string COLUMNS = 'project, change_id, head, main_commit, branch, main_branch, identity, turn, recorded_at, outcome, settled_at, finished_at, task_done_at, branch_decision, sent_by_round, sent_by_round_turn';

    private const string KEY = 'project = ? AND change_id = ? AND head = ? AND main_commit = ?';

    public function __construct(
        private Connection $connection,
    ) {
    }

    // Run inside LandingSlots::inTurnOf. Not started again while an earlier push of the same head onto the same main may still arrive, because its answer then has to be read back before anything counts as a refusal. An attempt whose push cannot arrive anymore (refused, never run, or main moved elsewhere) starts again. The branches are the new push's unless main already holds the head, because either can be renamed between two turns and the read-back and the cleanup use the stored names.
    public function open(LandingAttempt $attempt): AttemptOpening
    {
        $known = $this->of(new ChangeHead($attempt->project, $attempt->change, $attempt->head), $attempt->main);
        if (!$known instanceof LandingAttempt) {
            $this->insert($attempt);

            return AttemptOpening::Started;
        }

        if (MainStanding::Landed === $known->outcome) {
            $this->connection->executeStatement('UPDATE landing_attempt SET turn = ? WHERE '.self::KEY, [$attempt->turn, ...$this->keyOf($attempt)]);

            return AttemptOpening::Known;
        }

        if (!$known->outcome instanceof MainStanding) {
            return $this->openedAgain($known, $attempt);
        }

        $this->connection->executeStatement(
            'UPDATE landing_attempt SET turn = ?, recorded_at = ?, branch = ?, main_branch = ?, sent_by_round = ?, sent_by_round_turn = ?, outcome = NULL, settled_at = NULL WHERE '.self::KEY,
            [$attempt->turn, $attempt->recordedAt, $attempt->branch, $attempt->mainBranch, $attempt->sentByRound, $attempt->sentByRoundTurn, ...$this->keyOf($attempt)],
            [Types::INTEGER, self::UTC_INSTANT],
        );

        return AttemptOpening::Started;
    }

    public function of(ChangeHead $landed, string $main): ?LandingAttempt
    {
        return $this->firstOf($this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM landing_attempt WHERE '.self::KEY, [$landed->project, $landed->change, (string) $landed->head, $main]));
    }

    // The newest, because a turn whose main moved between two deliveries can hold one attempt per main.
    public function ofTurn(string $project, int $turn): ?LandingAttempt
    {
        return $this->firstOf($this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM landing_attempt WHERE project = ? AND turn = ? ORDER BY recorded_at DESC', [$project, $turn], [Types::STRING, Types::INTEGER]));
    }

    /**
     * @return list<LandingAttempt>
     */
    public function landedIn(string $project): array
    {
        return array_map($this->attemptOf(...), $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM landing_attempt WHERE project = ? AND outcome = ?', [$project, MainStanding::Landed->value]));
    }

    // Only once, because the landing job and the job that finishes the landing can both read the same answer.
    public function settle(LandingAttempt $attempt, MainStanding $outcome, DateTimeImmutable $at): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE landing_attempt SET outcome = ?, settled_at = ? WHERE outcome IS NULL AND '.self::KEY,
            [$outcome->value, $at, ...$this->keyOf($attempt)],
            [Types::STRING, self::UTC_INSTANT],
        );
    }

    public function markTaskDone(LandingAttempt $attempt, DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE landing_attempt SET task_done_at = ? WHERE '.self::KEY,
            [$at, ...$this->keyOf($attempt)],
            [self::UTC_INSTANT],
        );
    }

    public function decideBranch(LandingAttempt $attempt, LandedBranchDecision $decision): void
    {
        $this->connection->executeStatement('UPDATE landing_attempt SET branch_decision = ? WHERE '.self::KEY, [$decision->value, ...$this->keyOf($attempt)]);
    }

    public function finish(LandingAttempt $attempt, DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE landing_attempt SET finished_at = ? WHERE '.self::KEY,
            [$at, ...$this->keyOf($attempt)],
            [self::UTC_INSTANT],
        );
    }

    private function insert(LandingAttempt $attempt): void
    {
        $this->connection->insert(
            'landing_attempt',
            [
                'project' => $attempt->project,
                'change_id' => $attempt->change,
                'head' => $attempt->head,
                'main_commit' => $attempt->main,
                'branch' => $attempt->branch,
                'main_branch' => $attempt->mainBranch,
                'identity' => $attempt->identity->value,
                'turn' => $attempt->turn,
                'recorded_at' => $attempt->recordedAt,
                'sent_by_round' => $attempt->sentByRound,
                'sent_by_round_turn' => $attempt->sentByRoundTurn,
            ],
            ['turn' => Types::INTEGER, 'recorded_at' => self::UTC_INSTANT],
        );
    }

    /**
     * @return list<string>
     */
    private function keyOf(LandingAttempt $attempt): array
    {
        return [$attempt->project, $attempt->change, $attempt->head, $attempt->main];
    }

    // Only a new turn counts from now, because it pushes again and its answer gets an hour of its own; the job of one turn opens its attempt on every delivery and would put the end of that hour off forever. A turn no round sent keeps the round of the earlier one, because the push of that turn may be the one that arrives.
    private function openedAgain(LandingAttempt $known, LandingAttempt $attempt): AttemptOpening
    {
        $isNewTurn = $known->turn !== $attempt->turn;
        $this->connection->executeStatement(
            'UPDATE landing_attempt SET turn = ?, recorded_at = ?, branch = ?, main_branch = ?, sent_by_round = ?, sent_by_round_turn = ? WHERE '.self::KEY,
            [$attempt->turn, $isNewTurn ? $attempt->recordedAt : $known->recordedAt, $attempt->branch, $attempt->mainBranch, $attempt->sentByRound ?? $known->sentByRound, $attempt->sentByRoundTurn, ...$this->keyOf($attempt)],
            [Types::INTEGER, self::UTC_INSTANT],
        );

        return $isNewTurn ? AttemptOpening::JoinedByANewTurn : AttemptOpening::Known;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function firstOf(array $rows): ?LandingAttempt
    {
        $row = array_first($rows);

        return null === $row ? null : $this->attemptOf($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function attemptOf(array $row): LandingAttempt
    {
        return new LandingAttempt(
            $this->text($row['project']),
            $this->text($row['change_id']),
            $this->text($row['head']),
            $this->text($row['main_commit']),
            $this->text($row['branch']),
            $this->text($row['main_branch']),
            LandingIdentity::from($this->text($row['identity'])),
            is_numeric($row['turn']) ? (int) $row['turn'] : 0,
            $this->instant($row['recorded_at']) ?? new DateTimeImmutable('@0'),
            null === $row['outcome'] ? null : MainStanding::from($this->text($row['outcome'])),
            $this->instant($row['settled_at']),
            $this->instant($row['finished_at']),
            $this->instant($row['task_done_at']),
            null === $row['branch_decision'] ? null : LandedBranchDecision::from($this->text($row['branch_decision'])),
            $this->roundOfTheTurn($row),
        );
    }

    // Null when the round was stored in another turn, because only the release before moves the turn of an open attempt without it, and that round did not send the push.
    /**
     * @param array<string, mixed> $row
     */
    private function roundOfTheTurn(array $row): ?string
    {
        return null === $row['sent_by_round'] || $row['sent_by_round_turn'] !== $row['turn'] ? null : $this->text($row['sent_by_round']);
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function instant(mixed $value): ?DateTimeImmutable
    {
        $instant = $this->connection->convertToPHPValue($value, self::UTC_INSTANT);

        return $instant instanceof DateTimeImmutable ? $instant : null;
    }
}
