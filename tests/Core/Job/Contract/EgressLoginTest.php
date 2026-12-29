<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\Contract;

use Intakt\Core\Job\Contract\EgressLogin;
use Intakt\Core\Job\Contract\JobRefused;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(EgressLogin::class)]
#[CoversClass(JobRefused::class)]
final class EgressLoginTest extends TestCase
{
    #[TestWith([''], 'empty')]
    #[TestWith([" \n"], 'only whitespace')]
    #[TestWith(["PLANT-login\nX-Other: 1"], 'two lines')]
    #[TestWith(["PLANT-\x01login"], 'a control character')]
    #[TestWith(['PLANT-lögin'], 'a letter outside ASCII')]
    public function testALoginNoHeaderCanHoldIsRefusedWithoutQuotingIt(string $token): void
    {
        $refused = null;
        $arguments = ini_set('zend.exception_ignore_args', '0');

        try {
            new EgressLogin('api.vendor.example', $token);
        } catch (JobRefused $refused) {
        } finally {
            ini_set('zend.exception_ignore_args', (string) $arguments);
        }

        self::assertSame('A login of a job is one line of printable text; the one given is empty or is not.', $refused?->getMessage());
        self::assertStringNotContainsString('PLANT-', print_r($refused->getTrace()[0], true));
    }

    #[TestWith(['x', 'x'], 'one character')]
    #[TestWith([" dummy login\n", 'dummy login'], 'with the whitespace of a file around it')]
    public function testAUsableLoginIsKeptWithoutTheWhitespaceAroundIt(string $given, string $kept): void
    {
        self::assertSame($kept, new EgressLogin('api.vendor.example', $given)->token());
    }

    #[TestWith([''], 'empty')]
    #[TestWith(["account\nX-Other: 1"], 'two lines')]
    public function testAChatGptAccountNoHeaderCanHoldIsRefused(string $account): void
    {
        $this->expectExceptionObject(JobRefused::forLogin());

        new EgressLogin('api.vendor.example', 'dummy login', $account);
    }

    public function testEachJobGetsAPassOfItsOwnAndADumpShowsNoLogin(): void
    {
        $login = new EgressLogin('api.vendor.example', 'PLANT-login');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $login->pass);
        self::assertNotSame($login->pass, new EgressLogin('api.vendor.example', 'PLANT-login')->pass);
        self::assertStringNotContainsString('PLANT-', print_r($login, true));
    }

    public function testTheGatewayAddressNamesTheProxyAndItsPort(): void
    {
        self::assertSame('http://egress-proxy:3129', EgressLogin::GATEWAY);
    }
}
