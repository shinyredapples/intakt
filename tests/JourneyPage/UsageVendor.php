<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

enum UsageVendor: string
{
    case Claude = 'claude';
    case Gpt = 'gpt';
}
