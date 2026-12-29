<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use Intakt\Core\Platform\Contract\FigureKind;
use Intakt\Core\Platform\Contract\Figures;

final readonly class TokenReading
{
    private const int MILLION = 1_000_000;

    public function measured(int $tokens): string
    {
        return new Figures()->marked($this->short($tokens), FigureKind::Measured);
    }

    public function estimated(int $tokens): string
    {
        return new Figures()->marked($this->short($tokens), FigureKind::Estimated);
    }

    private function short(int $tokens): string
    {
        if ($tokens < self::MILLION) {
            return (string) $tokens;
        }

        $millions = $tokens / self::MILLION;

        return ($millions >= 100 ? (string) round($millions) : number_format($millions, 2, '.', '')).'M';
    }
}
