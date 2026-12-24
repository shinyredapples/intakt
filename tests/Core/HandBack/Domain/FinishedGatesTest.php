<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\Domain;

use Intakt\Core\HandBack\Domain\FinishedGates;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(FinishedGates::class)]
final class FinishedGatesTest extends TestCase
{
    private const string LISTING = '{"static":["cs","rector"],"order":["cs","phpstan","rector","tests"]}';

    public function testEveryStaticGateHasFinishedOnceEachHasALineInAnyOrder(): void
    {
        self::assertTrue(FinishedGates::in("{\"gate\":\"rector\",\"ok\":true}\n[rector] a warning\n{\"gate\":\"cs\",\"ok\":true}\n")->holdEveryStaticGateOf(self::LISTING));
    }

    public function testAFailedGateCountsAsFinished(): void
    {
        self::assertTrue(FinishedGates::in("{\"gate\":\"cs\",\"ok\":false,\"findings\":[\"a.php\"]}\n{\"gate\":\"rector\",\"ok\":true}\n")->holdEveryStaticGateOf(self::LISTING));
    }

    // Because a stop can fall between a line's last byte and its line break.
    public function testAWholeGateLineWithoutItsLineBreakCountsAsFinished(): void
    {
        self::assertTrue(FinishedGates::in("{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":true}")->holdEveryStaticGateOf(self::LISTING));
    }

    #[TestWith(["{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\",\"ok\":tr"])]
    #[TestWith(["{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"rector\"}\n"])]
    #[TestWith(["{\"gate\":\"cs\",\"ok\":true}\n[tests] {\"gate\":\"rector\",\"ok\":true}\n"])]
    #[TestWith(["{\"gate\":\"cs\",\"ok\":true}\n{\"gate\":\"tests\",\"ok\":true}\n"])]
    #[TestWith([''])]
    public function testAStaticGateWithoutAWholeLineOfItsOwnHasNotFinished(string $output): void
    {
        self::assertFalse(FinishedGates::in($output)->holdEveryStaticGateOf(self::LISTING));
    }

    #[TestWith([''])]
    #[TestWith(['{"static":["cs"'])]
    #[TestWith(['{"static":[],"order":["cs"]}'])]
    #[TestWith(['{"static":{"0":"cs"}}'])]
    #[TestWith(['{"static":[1]}'])]
    #[TestWith(['{"error":"unknown argument --static-gates"}'])]
    #[TestWith(['["cs"]'])]
    public function testAListingOfAnotherShapeProvesNothing(string $listing): void
    {
        self::assertFalse(FinishedGates::in("{\"gate\":\"cs\",\"ok\":true}\n")->holdEveryStaticGateOf($listing));
    }
}
