<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Intakt\Plugin\Forge\Contract\OpenFindingsStillBeingWritten;
use Intakt\Plugin\Forge\Contract\OpenFindingsWrites;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsWrite;
use Override;

final readonly class StoredOpenFindingsWrites implements OpenFindingsWrites
{
    public function __construct(
        private Connection $connection,
        private VerdictLocks $locks,
    ) {
    }

    public function of(ReviewToken $token): ?OpenFindingsWrite
    {
        $row = $this->connection->fetchNumeric('SELECT description_before, written_digest FROM '.OpenFindingsWrite::TABLE.' WHERE token = ?', [$token->value]);

        return is_array($row) && is_string($row[0]) && is_string($row[1]) ? new OpenFindingsWrite($token->value, $row[0], $row[1]) : null;
    }

    public function record(ReviewToken $token, string $before, string $written): void
    {
        $this->store(OpenFindingsWrite::of($token->value, $before, $written));
    }

    // The earlier record comes back instead of none, because GitHub may still have stored the write of an earlier delivery that it answered with an error.
    public function putBack(ReviewToken $token, ?OpenFindingsWrite $earlier): void
    {
        if ($earlier instanceof OpenFindingsWrite) {
            $this->store($earlier);

            return;
        }

        $this->connection->delete(OpenFindingsWrite::TABLE, ['token' => $token->value]);
    }

    // A match is read again under the verdict lock, because the publication can still take its record back when it finds that a person wrote the same text first. No match needs no lock, because the record always comes before Intakt's own write, so a text without one is an edit.
    #[Override]
    public function descriptionBefore(string $token, string $written): ?string
    {
        if (!$this->isRecorded($token, $written)) {
            return null;
        }

        return $this->locks->betweenPublications(new ReviewToken($token), fn (): string => $this->recordedBefore($token, $written));
    }

    // Under the verdict lock, because a publication still running can put the record back that it found. None recorded needs no lock, because a publication that records from now on writes after this answer.
    #[Override]
    public function forget(string $token): bool
    {
        $recorded = new ReviewToken($token);
        if (!$this->of($recorded) instanceof OpenFindingsWrite) {
            return false;
        }

        $this->locks->betweenPublications($recorded, fn () => $this->putBack($recorded, null));

        return true;
    }

    // Update, then insert, because a retry of the publication meets its own row; the key can still be taken when the update changed nothing, as MySQL and MariaDB count no row whose values stay the same, and the caller's verdict lock keeps every other writer of the token out.
    private function store(OpenFindingsWrite $write): void
    {
        if (0 < (int) $this->connection->update(OpenFindingsWrite::TABLE, $write->values(), $write->key())) {
            return;
        }

        try {
            $this->connection->insert(OpenFindingsWrite::TABLE, $write->key() + $write->values());
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    private function isRecorded(string $token, string $written): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM '.OpenFindingsWrite::TABLE.' WHERE token = ? AND written_digest = ?', [$token, OpenFindingsWrite::digestOf($written)]);
    }

    // A record gone since the first look is a wait too, because its publication ended in between and the next look finds what it left.
    private function recordedBefore(string $token, string $written): string
    {
        $before = $this->connection->fetchOne('SELECT description_before FROM '.OpenFindingsWrite::TABLE.' WHERE token = ? AND written_digest = ?', [$token, OpenFindingsWrite::digestOf($written)]);

        return is_string($before) ? $before : throw new OpenFindingsStillBeingWritten();
    }
}
