<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

final readonly class DeliveredRow
{
    public function __construct(public string $id, public string $body, public string $headers, public string $deliveredAt)
    {
    }

    // Null for a row of other column types, because recovery leaves a row it cannot read to redeliver_timeout.
    /**
     * @param array<string, mixed> $row
     */
    public static function from(array $row): ?self
    {
        $id = $row['id'] ?? null;
        $body = $row['body'] ?? null;
        $headers = $row['headers'] ?? null;
        $deliveredAt = $row['delivered_at'] ?? null;

        if (!(is_int($id) || is_string($id)) || !is_string($body) || !is_string($headers) || !is_string($deliveredAt)) {
            return null;
        }

        return new self((string) $id, $body, $headers, $deliveredAt);
    }
}
