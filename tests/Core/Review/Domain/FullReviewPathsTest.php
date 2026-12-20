<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Domain\FullReviewPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(FullReviewPaths::class)]
final class FullReviewPathsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function generatedVendoredOrLockPaths(): iterable
    {
        yield 'a vendored package' => ['vendor/acme/cart/src/Cart.php'];
        yield 'a nested node module' => ['assets/node_modules/left-pad/index.js'];
        yield 'the Composer lock' => ['composer.lock'];
        yield 'a nested lock file' => ['tools/php-cs-fixer/composer.lock'];
        yield 'the Symfony Flex lock' => ['symfony.lock'];
        yield 'the npm lock' => ['package-lock.json'];
        yield 'the npm shrinkwrap' => ['npm-shrinkwrap.json'];
        yield 'the pnpm lock' => ['pnpm-lock.yaml'];
        yield 'a generated folder' => ['src/generated/Api.php'];
        yield 'a generated file name' => ['src/Api.generated.php'];
        yield 'a minified script' => ['public/app.min.js'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordinaryPaths(): iterable
    {
        yield 'a source file' => ['src/Cart.php'];
        yield 'a file named like the folder' => ['src/Vendor/Plugin.php'];
        yield 'a page about locks' => ['docs/architecture/locking.md'];
        yield 'a lock class' => ['src/Lock.php'];
        yield 'a page about generated code' => ['docs/generated-code.md'];
    }

    #[DataProvider('generatedVendoredOrLockPaths')]
    public function testAGeneratedVendoredOrLockPathAsksForTheWholeDiff(string $path): void
    {
        self::assertTrue(new FullReviewPaths()->anyIn(['src/Cart.php', $path]));
    }

    #[DataProvider('ordinaryPaths')]
    public function testAnOrdinaryPathKeepsTheDelta(string $path): void
    {
        self::assertFalse(new FullReviewPaths()->anyIn([$path]));
    }

    public function testNoPathsKeepTheDelta(): void
    {
        self::assertFalse(new FullReviewPaths()->anyIn([]));
    }
}
