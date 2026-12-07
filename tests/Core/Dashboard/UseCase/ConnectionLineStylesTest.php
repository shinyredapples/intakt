<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

// The sheet is read as text, as ChartLabelStylesTest does, because whether a rule hides an element needs no page to be seen.
#[CoversNothing]
final class ConnectionLineStylesTest extends TestCase
{
    // Try now is a .btn, whose display: inline-flex beats the browser's own rule for hidden, so the mismatch words would keep a button that does nothing.
    public function testAHiddenPartOfTheReconnectingLineSuchAsTryNowIsNotDrawn(): void
    {
        $sheet = file_get_contents(__DIR__.'/../../../../assets/styles/components.css');
        self::assertIsString($sheet);

        self::assertMatchesRegularExpression('/^[^{}\n]*\.conn \[hidden\][^{}]*\{ display: none; \}/m', $sheet);
    }
}
