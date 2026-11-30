<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowTeam;

use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowUse;

// A measured window without its reset time, because a reset time shows only behind the owner session; the reading's age shows instead, because a kept reading must say how old it is, and an age is no reset time.
final readonly class AccountWindow
{
    private const int MINUTE = 60;

    private const int HOUR = 3600;

    private const int DAY = 86400;

    public function __construct(
        public UsageWindow $window,
        public int $usedPercent,
        public int $ageInSeconds,
    ) {
    }

    public static function of(UsageWindow $window, WindowUse $use): self
    {
        return new self($window, (int) round($use->usage->usedPercent), $use->ageInSeconds);
    }

    public function inWords(): string
    {
        return match ($this->window) {
            UsageWindow::FiveHour => 'Five-hour window',
            UsageWindow::Weekly => 'Weekly window',
        };
    }

    public function readingInWords(): string
    {
        return sprintf('%d%% used, measured %s', $this->usedPercent, $this->ageInWords());
    }

    private function ageInWords(): string
    {
        return match (true) {
            $this->ageInSeconds < self::MINUTE => 'just now',
            $this->ageInSeconds < self::HOUR => intdiv($this->ageInSeconds, self::MINUTE).' min ago',
            $this->ageInSeconds < self::DAY => intdiv($this->ageInSeconds, self::HOUR).' h ago',
            default => intdiv($this->ageInSeconds, self::DAY).' d ago',
        };
    }
}
