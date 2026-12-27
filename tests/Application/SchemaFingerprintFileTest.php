<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(SchemaFingerprintFile::class)]
final class SchemaFingerprintFileTest extends TestCase
{
    private SchemaFingerprintFile $file;

    public function testItHoldsTheFingerprintThatWasWritten(): void
    {
        self::assertFalse($this->file->holds('tables'));

        $this->file->write('tables');

        self::assertTrue($this->file->holds('tables'));
        self::assertFalse($this->file->holds('other tables'));
    }

    // Because the mapping can change between two runs, and no reset compares it.
    public function testAnotherRunDoesNotTakeTheSchemaForItsOwn(): void
    {
        $this->file->write('tables');
        $run = getenv(SchemaRebuildTime::FILE_VARIABLE);
        self::assertIsString($run);

        try {
            putenv(SchemaRebuildTime::FILE_VARIABLE.'='.$run.'-next');
            self::assertFalse($this->file->holds('tables'));
        } finally {
            putenv(SchemaRebuildTime::FILE_VARIABLE.'='.$run);
        }
    }

    // A database of its own, because two test runs on one machine share the temporary directory.
    protected function setUp(): void
    {
        $this->file = new SchemaFingerprintFile(['intakt fingerprint test', bin2hex(random_bytes(8))]);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->file->path);
    }
}
