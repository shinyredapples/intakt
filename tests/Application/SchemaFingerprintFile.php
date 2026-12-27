<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// A file and not a table, because an account may have rights on its test database only and a table there would show up in every comparison of the schema with the mapping.
final readonly class SchemaFingerprintFile
{
    private string $path;

    // Named by the server and the database, because two engines can share one temporary directory.
    /**
     * @param array<mixed>|false $database
     */
    public function __construct(array|false $database)
    {
        $this->path = sprintf('%s/intakt-kept-schema-%s', sys_get_temp_dir(), hash('sha256', json_encode($database, JSON_THROW_ON_ERROR)));
    }

    // A file that is missing, unreadable or left by another server only costs a rebuild, because it is compared with what the server holds now.
    public function holds(string $fingerprint): bool
    {
        try {
            return new Filesystem()->readFile($this->path) === $fingerprint;
        } catch (IOException) {
            return false;
        }
    }

    public function write(string $fingerprint): void
    {
        try {
            new Filesystem()->dumpFile($this->path, $fingerprint);
        } catch (IOException) {
            // Not a failed test, because a fingerprint that was not written only makes the next reset rebuild.
        }
    }
}
