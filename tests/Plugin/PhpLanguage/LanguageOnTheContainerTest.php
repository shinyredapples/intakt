<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\PhpLanguage;

use Intakt\Plugin\PhpLanguage\Infrastructure\PhpLanguage;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;

// The plugin as the container wires it, so the owner's rules and the upstream tag reader reach whoever asks for the Language contract.
#[CoversNothing]
final class LanguageOnTheContainerTest extends KernelTestCase
{
    public function testTheLanguageIsThePhpPlugin(): void
    {
        self::assertInstanceOf(PhpLanguage::class, self::getContainer()->get('test.intakt.language'));
    }
}
