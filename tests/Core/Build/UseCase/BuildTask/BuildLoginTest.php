<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Build\Contract\AutomatedBuilds;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Build\UseCase\BuildTask\BuildLogin;
use Intakt\Core\Build\UseCase\BuildTask\BuildLoginUnprotected;
use Intakt\Tests\Core\Build\OneLogin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(BuildLogin::class)]
#[CoversClass(BuildLoginUnprotected::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(OneLogin::class)]
final class BuildLoginTest extends TestCase
{
    public function testNoAccountIsPickedWhileALoginWouldBeUnprotected(): void
    {
        $logins = $this->createMock(AccountLogins::class);
        $logins->expects(self::never())->method('claudeCode');

        $this->expectException(BuildLoginUnprotected::class);

        new BuildLogin($logins, AutomatedBuilds::Refused)->pick();
    }

    public function testATestInstallGetsTheAccountsLogin(): void
    {
        self::assertSame(OneLogin::TOKEN, new BuildLogin(new OneLogin(), AutomatedBuilds::WithADummyLogin)->pick()->token());
    }

    // Read from the file and not from the container, because the tests' own services allow the dummy login.
    public function testAnInstallShipsWithAutomatedBuildsRefused(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 5).'/config/services.yaml', Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS);

        self::assertIsArray($config);
        self::assertIsArray($config['parameters']);
        self::assertSame(AutomatedBuilds::Refused, $config['parameters'][BuildServices::AUTOMATED_BUILDS]);
    }
}
