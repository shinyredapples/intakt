<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\ProbeFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProbeFile::class)]
final class ProbeFileTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function namesBinProbeAccepts(): iterable
    {
        yield 'a script' => ['Canary.php'];
        yield 'a test with dots, dashes and digits' => ['Cart_2.discount-Test.php'];
        yield 'one character before the extension' => ['a.php'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesBinProbeRefuses(): iterable
    {
        yield 'a path out of the folder' => ['../Canary.php'];
        yield 'a sub folder' => ['sub/Canary.php'];
        yield 'a hidden file' => ['.Canary.php'];
        yield 'another extension' => ['Canary.txt'];
        yield 'a line end after the name' => ["Canary.php\n"];
        yield 'the extension alone' => ['.php'];
    }

    #[DataProvider('namesBinProbeAccepts')]
    public function testANameBinProbeAcceptsLiesInTheProbeFolder(string $name): void
    {
        self::assertSame('tests/Probe/'.$name, new ProbeFile($name, "<?php\n")->path());
    }

    #[DataProvider('namesBinProbeRefuses')]
    public function testANameBinProbeRefusesIsRefusedBeforeAnyRun(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ProbeFile($name, "<?php\n");
    }
}
