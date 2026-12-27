<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Intakt\Plugin\Forge\Contract\OpenFindingsWrites;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsWrite;
use Override;

final readonly class StoredOpenFindingsWrites implements OpenFindingsWrites
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    // Update, then insert, because a retry of the publication meets its own row; the key can still be taken when the update changed nothing, as MySQL and MariaDB count no row whose values stay the same, and the caller's verdict lock keeps every other writer of the token out.
    public function record(ReviewToken $token, string $before, string $written): void
    {
        $write = OpenFindingsWrite::of($token->value, $before, $written);

        if (0 < (int) $this->connection->update(OpenFindingsWrite::TABLE, $write->values(), $write->key())) {
            return;
        }

        try {
            $this->connection->insert(OpenFindingsWrite::TABLE, $write->key() + $write->values());
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    #[Override]
    public function descriptionBefore(string $token, string $written): ?string
    {
        $before = $this->connection->fetchOne('SELECT description_before FROM '.OpenFindingsWrite::TABLE.' WHERE token = ? AND written_digest = ?', [$token, OpenFindingsWrite::digestOf($written)]);

        return is_string($before) ? $before : null;
    }
}
