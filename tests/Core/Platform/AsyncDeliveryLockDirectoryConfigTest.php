<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Intakt\Core\Platform\Contract\PlatformServices;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

// Read from the files, because the test environment moves the directory into each worker's cache, so the container of a test never shows the install's value. Covers no class, because the value lives in config/services.yaml.
#[CoversNothing]
final class AsyncDeliveryLockDirectoryConfigTest extends TestCase
{
    private const string PROJECT = '%kernel.project_dir%/';

    public function testTheDeliveryLocksLieOnTheVolumeThatHoldsTheImagesQueue(): void
    {
        $root = dirname(__DIR__, 3);
        $services = Yaml::parseFile($root.'/config/services.yaml', Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS);
        preg_match('/DATABASE_URL="sqlite:\/\/\/(%kernel\.project_dir%\/[^"]+)"/', (string) file_get_contents($root.'/Dockerfile'), $database);
        $parameters = is_array($services) && is_array($services['parameters'] ?? null) ? $services['parameters'] : [];
        $volume = 'var/data/';

        self::assertStringStartsWith(self::PROJECT.$volume, $database[1] ?? '');
        self::assertSame(self::PROJECT.$volume.'locks/async-deliveries', $parameters[PlatformServices::ASYNC_DELIVERY_LOCKS] ?? null);
    }
}
