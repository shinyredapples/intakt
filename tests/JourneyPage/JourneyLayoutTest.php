<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class JourneyLayoutTest extends TestCase
{
    private const string COLLAPSED = '~\A\n<details markdown="1"><summary>[^<\n]+</summary>\n\n(?:(?!</?details).)+\n\n</details>\n\z~s';

    public function testThePageEndsWithOneCollapsedSectionAboutItsNumbers(): void
    {
        [$title, $text] = explode("\n", array_last(explode("\n## ", $this->page())), 2);

        self::assertSame('About these numbers', $title);
        self::assertMatchesRegularExpression(self::COLLAPSED, $text);
    }

    private function page(): string
    {
        return (string) file_get_contents(__DIR__.'/../../docs/journey.md');
    }
}
