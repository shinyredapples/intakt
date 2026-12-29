<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use Intakt\Core\Dashboard\Domain\CheckDurations;
use Intakt\Core\Review\Contract\ChangeAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CheckDurations::class)]
#[UsesClass(ChangeAddress::class)]
final class CheckDurationsTest extends TestCase
{
    private const string SEVEN = 'https://github.com/acme/widget/pull/7';

    public function testNoRecordedCheckGivesNoGroup(): void
    {
        self::assertSame([], new CheckDurations()->groups());
    }

    public function testDurationsReadAsMinutesAndSecondsAndShortOnesAsSecondsAlone(): void
    {
        $durations = new CheckDurations(['alpha' => [$this->check(1, 1199), $this->check(2, 60), $this->check(3, 59), $this->check(4, 0)]]);

        self::assertSame(['19m 59s', '1m 00s', '59s', '0s'], $durations->groups()[0]['durations']);
    }

    public function testProjectsComeByNameWithMainBeforeTheirPullRequests(): void
    {
        $durations = new CheckDurations(
            ['beta' => [$this->check(1, 600)], 'alpha' => [$this->check(2, 700)]],
            ['alpha' => [['change' => self::SEVEN, 'checks' => [$this->check(3, 800)]]], 'gamma' => [['change' => 'feat/x', 'checks' => [$this->check(4, 900)]]]],
        );

        self::assertSame(
            [['alpha', 'main', ['11m 40s']], ['alpha', '#7', ['13m 20s']], ['beta', 'main', ['10m 00s']], ['gamma', 'feat/x', ['15m 00s']]],
            array_map(static fn (array $group): array => [$group['project'], $group['scope'], $group['durations']], $durations->groups()),
        );
    }

    public function testAProjectNamedByDigitsKeepsItsName(): void
    {
        self::assertSame('42', new CheckDurations(['42' => [$this->check(1, 30)]])->groups()[0]['project']);
    }

    /**
     * @return array{run: int, attempt: int, completed_at: string, seconds: int}
     */
    private function check(int $run, int $seconds): array
    {
        return ['run' => $run, 'attempt' => 1, 'completed_at' => '2026-10-28T09:00:00+00:00', 'seconds' => $seconds];
    }
}
