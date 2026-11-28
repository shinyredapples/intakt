<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\SymfonyAiPinsGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(SymfonyAiPinsGate::class)]
final class SymfonyAiPinsGateTest extends SandboxTestCase
{
    private const string HOW_TO_COMPLY = 'not an exact version; require one release, such as "1.2.3" or "1.0.0-BETA1" (rule: Symfony AI packages are pinned at exact versions)';

    /**
     * @return iterable<string, array{string}>
     */
    public static function ranges(): iterable
    {
        yield 'caret' => ['^1.0'];
        yield 'tilde' => ['~1.0.0'];
        yield 'wildcard' => ['*'];
        yield 'partial wildcard' => ['1.0.*'];
        yield 'comparison range' => ['>=1.0 <2.0'];
        yield 'hyphen range' => ['1.0.0 - 1.1.0'];
        yield 'alternatives' => ['1.0.0 || 1.1.0'];
        yield 'exclusion' => ['!=1.0.0'];
        yield 'branch' => ['dev-main'];
        yield 'branch alias' => ['1.0.x-dev'];
        yield 'development version' => ['1.0.0-dev'];
        yield 'inline alias' => ['1.0.0 as 1.1.0'];
        yield 'no version at all' => ['latest'];
        yield 'empty' => [''];
    }

    #[DataProvider('ranges')]
    public function testASymfonyAiPackageRequiredAtARangeFailsTheGate(string $constraint): void
    {
        $run = $this->sandboxRequiring(['require' => ['symfony/ai-agent' => $constraint]])->check('--only=ai-pins');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertStringContainsString('composer.json: require "symfony/ai-agent" is '.json_encode($constraint).', '.self::HOW_TO_COMPLY, $run->findingsOf('ai-pins'));
    }

    public function testASymfonyAiDevelopmentPackageRequiredAtARangeFailsTheGate(): void
    {
        $run = $this->sandboxRequiring(['require-dev' => ['Symfony/AI-Mate' => '^1.0']])->check('--only=ai-pins');

        self::assertTrue($run->failed('ai-pins'), $run->output());
        self::assertStringContainsString('composer.json: require-dev "Symfony/AI-Mate" is "^1.0", '.self::HOW_TO_COMPLY, $run->findingsOf('ai-pins'));
    }

    public function testAConstraintThatIsNoStringFailsTheGate(): void
    {
        $run = $this->sandboxRequiring(['require' => ['symfony/ai-platform' => 1]])->check('--only=ai-pins');

        self::assertTrue($run->failed('ai-pins'), $run->output());
        self::assertStringContainsString('composer.json: require "symfony/ai-platform" is 1, '.self::HOW_TO_COMPLY, $run->findingsOf('ai-pins'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exactVersions(): iterable
    {
        yield 'release' => ['1.2.3'];
        yield 'beta' => ['1.0.0-BETA1'];
        yield 'release candidate with a dot' => ['2.0.0-rc.2'];
        yield 'alpha without a number' => ['0.4.0-alpha'];
        yield 'two parts' => ['1.0'];
        yield 'equals sign' => ['=1.0.0'];
        yield 'leading v' => ['v1.0.0'];
        yield 'four parts' => ['1.0.0.0'];
        yield 'stability flag on one release' => ['1.0.0@beta'];
        yield 'surrounding space' => [' 1.0.0 '];
    }

    #[DataProvider('exactVersions')]
    public function testASymfonyAiPackageRequiredAtAnExactVersionPassesTheGate(string $version): void
    {
        $run = $this->sandboxRequiring(['require' => ['symfony/ai-agent' => $version], 'require-dev' => ['symfony/ai-mate' => $version]])->check('--only=ai-pins');

        self::assertSame(0, $run->exitCode(), $run->output());
        self::assertTrue($run->passed('ai-pins'), $run->output());
    }

    public function testOtherPackagesRequiredAtARangePassTheGate(): void
    {
        $run = $this->sandboxRequiring(['require' => ['symfony/mcp-bundle' => '^0.6', 'symfony/ai' => '^1.0', 'mcp/sdk' => '*', 'symfony/yaml' => '^8.2']])->check('--only=ai-pins');

        self::assertTrue($run->passed('ai-pins'), $run->output());
    }

    public function testThisRepositorysComposerJsonPassesTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('composer.json', (string) file_get_contents(dirname(__DIR__, 2).'/composer.json'));

        $run = $sandbox->check('--only=ai-pins');

        self::assertTrue($run->passed('ai-pins'), $run->output());
    }

    public function testATreeWithoutComposerJsonFailsTheGate(): void
    {
        $run = $this->emptySandbox()->check('--only=ai-pins');

        self::assertTrue($run->failed('ai-pins'), $run->output());
        self::assertStringContainsString('composer.json not found or not readable', $run->findingsOf('ai-pins'));
    }

    public function testAnUnreadableComposerJsonFailsTheGate(): void
    {
        $this->skipWhenPermissionsAreIgnored();
        $sandbox = $this->sandboxRequiring(['require' => ['symfony/ai-agent' => '^1.0']]);
        chmod($sandbox->root.'/composer.json', 0o000);

        $run = $sandbox->check('--only=ai-pins');

        self::assertTrue($run->failed('ai-pins'), $run->output());
        self::assertStringContainsString('composer.json not found or not readable', $run->findingsOf('ai-pins'));
    }

    public function testAComposerJsonThatIsNoJsonFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('composer.json', '{"require": ');

        $run = $sandbox->check('--only=ai-pins');

        self::assertTrue($run->failed('ai-pins'), $run->output());
        self::assertStringContainsString('composer.json is not valid JSON', $run->findingsOf('ai-pins'));
    }

    public function testARequireSectionThatIsNoObjectFailsTheGate(): void
    {
        $run = $this->sandboxRequiring(['require' => 'symfony/ai-agent'])->check('--only=ai-pins');

        self::assertTrue($run->failed('ai-pins'), $run->output());
        self::assertStringContainsString('composer.json: "require" is not an object', $run->findingsOf('ai-pins'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sectionsThatAreNoObject(): iterable
    {
        yield 'require that is null' => ['{"require": null}', 'composer.json: "require" is not an object'];
        yield 'require that is a list' => ['{"require": ["symfony/ai-agent"]}', 'composer.json: "require" is not an object'];
        yield 'require-dev that is an empty list' => ['{"require-dev": []}', 'composer.json: "require-dev" is not an object'];
        yield 'manifest that is a list' => ['[{"require": {"symfony/ai-agent": "^1.0"}}]', 'composer.json holds no JSON object'];
    }

    #[DataProvider('sectionsThatAreNoObject')]
    public function testAManifestOrSectionThatIsAJsonListOrNullFailsTheGate(string $json, string $finding): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('composer.json', $json);

        $run = $sandbox->check('--only=ai-pins');

        self::assertTrue($run->failed('ai-pins'), $run->output());
        self::assertStringContainsString($finding, $run->findingsOf('ai-pins'));
    }

    public function testAManifestWithEmptySectionObjectsPassesTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('composer.json', '{"require": {}, "require-dev": {}}');

        self::assertTrue($sandbox->check('--only=ai-pins')->passed('ai-pins'));
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function sandboxRequiring(array $manifest): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('composer.json', json_encode(['name' => 'intakt/fixture', ...$manifest], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $sandbox;
    }
}
