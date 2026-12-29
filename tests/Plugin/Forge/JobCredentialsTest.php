<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge;

use Intakt\Plugin\Forge\Contract\JobCredentials;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobCredentials::class)]
final class JobCredentialsTest extends TestCase
{
    public function testADumpOfTheCredentialsNeverShowsAValue(): void
    {
        $credentials = new JobCredentials('PLANT-first', 'PLANT-second');

        ob_start();
        var_dump($credentials);
        print_r($credentials);
        $output = ob_get_clean().var_export($credentials, true);

        self::assertStringContainsString('JobCredentials', $output);
        self::assertStringNotContainsString('PLANT', $output);
    }

    public function testTheCredentialsStillGiveEachValueInOrder(): void
    {
        self::assertSame(['PLANT-first', 'PLANT-second'], [...new JobCredentials('PLANT-first', 'PLANT-second')]);
        self::assertSame([], [...new JobCredentials()]);
    }

    public function testAnEmptyValueIsRefused(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('A credential has a value.'));

        new JobCredentials('PLANT-first', '');
    }
}
