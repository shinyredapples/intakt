<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure\Repository;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\PathNotInCheckout;
use Intakt\Core\Review\Contract\PathOutsideCheckout;
use Intakt\Core\Review\Infrastructure\Repository\ReadFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReadFile::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(PathNotInCheckout::class)]
#[UsesClass(PathOutsideCheckout::class)]
final class ReadFileWholeAnswerTest extends TestCase
{
    private ReviewCheckout $fixture;

    public function testAFileOfExactlyTheAnswerCeilingIsAnsweredWhole(): void
    {
        $this->fixture->write('src/a.php', str_repeat('x', 100_000));

        self::assertTrue($this->reader()->answersWhole('src/a.php'));
        self::assertStringEndsNotWith('[truncated]', $this->reader()->__invoke('src/a.php'));
    }

    public function testAFileOneByteOverTheAnswerCeilingIsNotAnsweredWhole(): void
    {
        $this->fixture->write('src/a.php', str_repeat('x', 100_001));

        self::assertFalse($this->reader()->answersWhole('src/a.php'));
        self::assertStringEndsWith('[truncated]', $this->reader()->__invoke('src/a.php'));
    }

    public function testABinaryFileOverTheAnswerCeilingIsAnsweredWholeByItsSize(): void
    {
        $this->fixture->write('logo.png', str_repeat('x', 150_000)."\0");

        self::assertTrue($this->reader()->answersWhole('logo.png'));
    }

    public function testAMissingFileIsNotAnsweredWhole(): void
    {
        self::assertFalse($this->reader()->answersWhole('src/gone.php'));
    }

    public function testADirectoryIsNotAnsweredWhole(): void
    {
        self::assertFalse($this->reader()->answersWhole('src'));
    }

    public function testAPathOutsideTheCheckoutIsNotAnsweredWhole(): void
    {
        self::assertFalse($this->reader()->answersWhole('escape/secret.txt'));
    }

    protected function setUp(): void
    {
        $this->fixture = new ReviewCheckout();
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    private function reader(): ReadFile
    {
        return new ReadFile($this->fixture->checkout);
    }
}
