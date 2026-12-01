<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class SymfonyMinorTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    private const string MINOR = '8.2';

    private const string TAKEN_RELEASE = 'v8.2.0';

    public function testEverySymfonyComponentInTheLockIsAtTheTakenReleaseOrLater(): void
    {
        self::assertNotSame([], $this->lockedComponents());
        self::assertSame([], $this->behind($this->lockedComponents()));
    }

    public function testAComponentIsBehindOnAPreReleaseOfTheTakenRelease(): void
    {
        self::assertSame(['symfony/clock v8.2.0-BETA1', 'symfony/framework-bundle v8.2.0-RC1'], $this->behind(['symfony/clock' => 'v8.2.0-BETA1', 'symfony/framework-bundle' => 'v8.2.0-RC1']));
    }

    public function testAComponentAtTheTakenReleaseOrAPatchOfItIsNotBehind(): void
    {
        self::assertSame([], $this->behind(['symfony/clock' => 'v8.2.0', 'symfony/process' => 'v8.2.1']));
    }

    public function testAComponentIsBehindOnAnEarlierMinorOrTheDevelopmentBranch(): void
    {
        self::assertSame(['symfony/asset v8.1.9', 'symfony/clock v8.2.0-dev'], $this->behind(['symfony/asset' => 'v8.1.9', 'symfony/clock' => 'v8.2.0-dev']));
    }

    public function testEveryRangedSymfonyRequirementAsksForEightTwo(): void
    {
        $manifest = $this->json('composer.json');
        $wrong = [];
        foreach (['require', 'require-dev'] as $section) {
            self::assertIsArray($manifest[$section]);
            foreach ($manifest[$section] as $name => $constraint) {
                if (is_string($name) && str_starts_with($name, 'symfony/') && is_string($constraint) && str_starts_with($constraint, '^8.') && '^'.self::MINOR !== $constraint) {
                    $wrong[] = $name.' '.$constraint;
                }
            }
        }

        self::assertSame([], $wrong);
        self::assertIsArray($manifest['extra']);
        self::assertIsArray($manifest['extra']['symfony']);
        self::assertSame('^'.self::MINOR, $manifest['extra']['symfony']['require']);
    }

    /**
     * @return array<string, string>
     */
    private function lockedComponents(): array
    {
        $lock = $this->json('composer.lock');
        self::assertIsArray($lock['packages']);
        self::assertIsArray($lock['packages-dev']);

        $components = [];
        foreach ([...$lock['packages'], ...$lock['packages-dev']] as $package) {
            self::assertIsArray($package);
            self::assertIsString($package['name']);
            self::assertIsString($package['version']);
            if (str_starts_with($package['name'], 'symfony/') && str_starts_with($package['version'], 'v8.')) {
                $components[$package['name']] = $package['version'];
            }
        }

        return $components;
    }

    /**
     * @param array<string, string> $components
     *
     * @return list<string>
     */
    private function behind(array $components): array
    {
        $behind = [];
        foreach ($components as $name => $version) {
            if (!str_starts_with($version, 'v'.self::MINOR.'.') || Comparator::lessThan($this->normalized($version), $this->normalized(self::TAKEN_RELEASE))) {
                $behind[] = $name.' '.$version;
            }
        }

        return $behind;
    }

    private function normalized(string $version): string
    {
        return new VersionParser()->normalize($version);
    }

    /**
     * @return array<mixed>
     */
    private function json(string $file): array
    {
        $decoded = json_decode((string) file_get_contents(self::ROOT.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
