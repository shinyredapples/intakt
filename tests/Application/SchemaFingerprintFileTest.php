<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(SchemaFingerprintFile::class)]
final class SchemaFingerprintFileTest extends TestCase
{
    private const array DATABASE = ['intakt fingerprint test'];

    public function testItHoldsTheFingerprintThatWasWritten(): void
    {
        $file = new SchemaFingerprintFile(self::DATABASE);
        self::assertFalse($file->holds('tables'));

        $file->write('tables');

        self::assertTrue($file->holds('tables'));
        self::assertFalse($file->holds('other tables'));
    }

    // Because the mapping can change between two runs, and no reset compares it.
    public function testAnotherRunDoesNotTakeTheSchemaForItsOwn(): void
    {
        $file = new SchemaFingerprintFile(self::DATABASE);
        $file->write('tables');
        $run = getenv(SchemaRebuildTime::FILE_VARIABLE);
        self::assertIsString($run);

        try {
            putenv(SchemaRebuildTime::FILE_VARIABLE.'='.$run.'-next');
            self::assertFalse($file->holds('tables'));
        } finally {
            putenv(SchemaRebuildTime::FILE_VARIABLE.'='.$run);
        }
    }

    protected function setUp(): void
    {
        $this->forget();
    }

    protected function tearDown(): void
    {
        $this->forget();
    }

    private function forget(): void
    {
        new Filesystem()->remove(sys_get_temp_dir().'/intakt-kept-schema-'.hash('sha256', json_encode(self::DATABASE, JSON_THROW_ON_ERROR)));
    }
}
