<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SavedVariable::class)]
final class SavedVariableTest extends TestCase
{
    private const string NAME = 'INTAKT_SAVED_VARIABLE_TEST';

    public function testAValueDotenvLoadedWithoutExportingItIsKeptInEnvAndServer(): void
    {
        $_ENV[self::NAME] = $_SERVER[self::NAME] = 'sqlite:///:memory:';
        $saved = SavedVariable::of(self::NAME);
        $this->changed();

        $saved->restore();

        self::assertSame([false, 'sqlite:///:memory:', 'sqlite:///:memory:'], $this->stores());
    }

    public function testAnExportedValueIsPutBackInEveryStoreThatHeldIt(): void
    {
        putenv(self::NAME.'=exported');
        $_SERVER[self::NAME] = 'exported';
        $saved = SavedVariable::of(self::NAME);
        $this->changed();

        $saved->restore();

        self::assertSame(['exported', null, 'exported'], $this->stores());
    }

    public function testANameThatWasNowhereIsRemovedFromEveryStore(): void
    {
        $saved = SavedVariable::of(self::NAME);
        $this->changed();

        $saved->restore();

        self::assertSame([false, null, null], $this->stores());
    }

    protected function tearDown(): void
    {
        putenv(self::NAME);
        unset($_ENV[self::NAME], $_SERVER[self::NAME]);
    }

    private function changed(): void
    {
        putenv(self::NAME.'=changed');
        $_ENV[self::NAME] = $_SERVER[self::NAME] = 'changed';
    }

    /**
     * @return array{string|false, mixed, mixed}
     */
    private function stores(): array
    {
        return [getenv(self::NAME), $_ENV[self::NAME] ?? null, $_SERVER[self::NAME] ?? null];
    }
}
