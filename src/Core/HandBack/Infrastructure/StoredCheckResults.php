<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\HandBack\Contract\CheckResults;
use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\HandBack\Contract\PassedGates;
use Override;
use Psr\Log\LoggerInterface;

final readonly class StoredCheckResults implements CheckResults
{
    private const string TABLE = 'handback_check_result';

    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    // Logged and not thrown, because the result only informs a later review and the check's own outcome must reach the build unchanged.
    public function record(string $head, HeadCheckResult $result): void
    {
        try {
            $this->replace($head, $result);
        } catch (Exception $notRecorded) {
            $this->logger->warning('The check result of a head was not recorded.', ['head' => $head, 'exception' => $notRecorded]);
        }
    }

    // A read the database refuses is none, because a missing result must never hold up a review.
    #[Override]
    public function ofHead(string $head): ?HeadCheckResult
    {
        try {
            return $this->stored($head);
        } catch (Exception $notRead) {
            $this->logger->warning('The check result of a head could not be read.', ['head' => $head, 'exception' => $notRead]);

            return null;
        }
    }

    // Logged and not thrown, because a result that is not carried only leaves the review without it and the push must go on.
    #[Override]
    public function carryToSigned(string $checked, string $signed): void
    {
        if ($checked === $signed) {
            return;
        }

        try {
            $this->carry($checked, $signed);
        } catch (Exception $notCarried) {
            $this->logger->warning('The check result of a head was not carried to its signed commit.', ['head' => $checked, 'signed' => $signed, 'exception' => $notCarried]);
        }
    }

    // One statement and never a delete, because a check recorded for the signed head itself says more than a copy from the commit before signing, also when it commits while the carry runs: the copy then fails on the key and that check stays.
    /**
     * @throws Exception
     */
    private function carry(string $checked, string $signed): void
    {
        $this->connection->executeStatement(
            'INSERT INTO '.self::TABLE.' (head, verdict, duration_ms, passed_gates, test_count)'
            .' SELECT ?, verdict, duration_ms, passed_gates, test_count FROM '.self::TABLE.' WHERE head = ?'
            .' AND NOT EXISTS (SELECT 1 FROM '.self::TABLE.' WHERE head = ?)',
            [$signed, $checked, $signed],
        );
    }

    // Update, insert, and update again when the insert meets the key, each statement on its own and never a delete, because a carry that copies the commit before signing may claim the row between any two of them and the direct check must still be what stays. Plain statements, because MySQL and MariaDB refuse an upsert written as ON CONFLICT.
    /**
     * @throws Exception
     */
    private function replace(string $head, HeadCheckResult $result): void
    {
        $values = [
            'verdict' => $result->verdict->value,
            'duration_ms' => $result->milliseconds,
            'passed_gates' => $result->passedGates instanceof PassedGates ? iterator_to_array($result->passedGates, false) : null,
            'test_count' => $result->testCount,
        ];
        $types = ['passed_gates' => Types::JSON, 'duration_ms' => Types::INTEGER, 'test_count' => Types::INTEGER];

        if (0 < (int) $this->connection->update(self::TABLE, $values, ['head' => $head], $types)) {
            return;
        }

        try {
            $this->connection->insert(self::TABLE, ['head' => $head] + $values, $types);
        } catch (UniqueConstraintViolationException) {
            $this->connection->update(self::TABLE, $values, ['head' => $head], $types);
        }
    }

    /**
     * @throws Exception
     */
    private function stored(string $head): ?HeadCheckResult
    {
        $row = $this->connection->fetchAssociative(
            'SELECT verdict, duration_ms, passed_gates, test_count FROM '.self::TABLE.' WHERE head = ?',
            [$head],
        );

        if (false === $row) {
            return null;
        }

        $verdict = is_string($row['verdict']) ? CheckVerdict::tryFrom($row['verdict']) : null;

        // None for a row of another shape, because a result nobody can read must not stand in for a check.
        if (null === $verdict || !is_numeric($row['duration_ms'])) {
            return null;
        }

        return new HeadCheckResult($verdict, (int) $row['duration_ms'], $this->gatesOf($row['passed_gates']), $this->countOf($row['test_count']));
    }

    /**
     * @throws Exception
     */
    private function gatesOf(mixed $stored): ?PassedGates
    {
        $gates = $this->connection->convertToPHPValue($stored, Types::JSON);

        if (!is_array($gates)) {
            return null;
        }

        return new PassedGates(...array_values(array_filter($gates, is_string(...))));
    }

    private function countOf(mixed $stored): ?int
    {
        return is_numeric($stored) ? (int) $stored : null;
    }
}
