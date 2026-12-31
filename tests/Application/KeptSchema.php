<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

interface KeptSchema
{
    // Each mapped table with all that defines it, read from the server, because a test may have altered a table, added a trigger or left a table behind, and only a rebuild undoes that.
    /**
     * @return array<string, string>
     */
    public function definitions(): array;

    /**
     * @param array<string, string> $definitions
     */
    public function fingerprint(array $definitions): string;

    /**
     * @param array<string, string> $definitions
     */
    public function isTheOneLastBuilt(array $definitions): bool;

    public function remember(): void;

    /**
     * @param array<string, string> $definitions
     */
    public function emptyTables(array $definitions): void;
}
