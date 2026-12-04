<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\DemoProviderBusy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DemoProviderBusy::class)]
final class DemoProviderBusyTest extends TestCase
{
    public function testARateLimitedLabIsNotOfferedAsTheWayAroundItsOwnLimit(): void
    {
        $message = DemoProviderBusy::for('correctness reviewer', Provider::Anthropic, 60)->getMessage();

        self::assertStringContainsString('review with a key of another AI lab (OPENAI_API_KEY, see', $message);
        self::assertStringNotContainsString('ANTHROPIC_API_KEY', $message);
    }

    public function testARateLimitedRouterOffersBothLabs(): void
    {
        $message = DemoProviderBusy::for('correctness reviewer', Provider::OpenAiCompatible, 60)->getMessage();

        self::assertStringContainsString('review with a key of another AI lab (ANTHROPIC_API_KEY or OPENAI_API_KEY, see', $message);
    }
}
