<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;

// Keeps the microseconds, because a kept publication tells its own status time from a whole-second rewrite by the release before only by them (KeptPublication::ownerFindings()). Reading needs no override: the parent parses a fraction it does not expect with the full parser.
final class MicrosecondDateTimeImmutableType extends DateTimeImmutableType
{
    // Public, because a schema column holds only its type's name (WidenMicrosecondColumns finds the columns by it); config/packages/doctrine.yaml registers the type under it.
    public const string NAME = 'microsecond_datetime_immutable';

    // Without a fraction on a whole second, so the text stays the one the plain type writes, which the releases before compare as written.
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value instanceof DateTimeImmutable && '000000' !== $value->format('u')) {
            return $value->format($platform->getDateTimeFormatString().'.u');
        }

        return parent::convertToDatabaseValue($value, $platform);
    }

    // Kept apart from getSQLDeclaration(), which stays the parent's: DBAL reads no fractional digits back from a schema, so a declaration with them would never match the stored column (WidenMicrosecondColumns sets this one as the column definition, which DBAL leaves out of the comparison). Null on SQLite, which keeps the text as written.
    /**
     * @return non-empty-string|null
     */
    public function fractionalDeclaration(AbstractPlatform $platform): ?string
    {
        return match (true) {
            $platform instanceof PostgreSQLPlatform => 'TIMESTAMP(6) WITHOUT TIME ZONE',
            $platform instanceof AbstractMySQLPlatform => 'DATETIME(6)',
            default => null,
        };
    }
}
