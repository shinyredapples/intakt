<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\UseCase\BuildJobImage;

use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobRefused;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\UseCase\BuildJobImage\JobImageNotBuilt;
use Intakt\Core\Job\UseCase\BuildJobImage\PhpInImage;
use Intakt\Core\Job\UseCase\BuildJobImage\PhpProfile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(PhpInImage::class)]
#[UsesClass(JobImageNotBuilt::class)]
#[UsesClass(PhpProfile::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(JobResult::class)]
#[UsesClass(JobSpec::class)]
final class PhpInImageTest extends TestCase
{
    private const string IMAGE = 'sha256:2d2f1c0b5f6e4a3b9c8d7e6f5a4b3c2d1e0f9a8b7c6d5e4f3a2b1c0d9e8f7a6b';
    private const string COMPOSER_JSON = '{"require": {"php": ">=8.5.12", "ext-intl": "*", "ext-pdo_sqlite": "*"}}';

    public function testAnImageWithTheRightPhpAndEveryExtensionPassesWithItsVersion(): void
    {
        $version = $this->verify('{"version": "8.5.12", "extensions": ["core", "intl", "pdo_sqlite"], "reduced": ""}');

        self::assertSame('8.5.12', $version);
    }

    public function testTheProbeRunsInTheBuiltImageIdWithoutNetwork(): void
    {
        $runner = $this->createMock(JobRunner::class);
        $runner->expects($this->once())->method('run')
            ->with(self::callback(static fn (JobSpec $spec): bool => self::IMAGE === $spec->image && $spec->egress->isNone() && [] === $spec->inputs && 'php' === [...$spec->command][0]))
            ->willReturn($this->resultWith('{"version": "8.5.12", "extensions": ["intl", "pdo_sqlite"], "reduced": ""}'));

        new PhpInImage($runner)->verify('intakt-job/demo:main', self::IMAGE, PhpProfile::fromComposerJson(self::COMPOSER_JSON));
    }

    public function testTwoProbesOfOneImageThatOverlapRunUnderTheirOwnJobIds(): void
    {
        $profile = PhpProfile::fromComposerJson(self::COMPOSER_JSON);
        $result = $this->resultWith('{"version": "8.5.12", "extensions": ["intl", "pdo_sqlite"], "reduced": ""}');
        $runner = self::createStub(JobRunner::class);
        $images = new PhpInImage($runner);
        $running = [];
        $runner->method('run')->willReturnCallback(static function (JobSpec $spec) use (&$running, $images, $profile, $result): JobResult {
            if (in_array($spec->id->value, $running, true)) {
                throw JobRefused::alreadyRunning($spec->id);
            }

            $running[] = $spec->id->value;

            if (1 === count($running)) {
                $images->verify('intakt-job/other:main', self::IMAGE, $profile);
            }

            return $result;
        });

        self::assertSame('8.5.12', $images->verify('intakt-job/demo:main', self::IMAGE, $profile));
    }

    public function testAnotherPhpIsRefusedWithBothVersions(): void
    {
        $this->expectExceptionObject(JobImageNotBuilt::anotherPhp('intakt-job/demo:main', '8.4.19', '>=8.5.12'));

        $this->verify('{"version": "8.4.19", "extensions": ["intl", "pdo_sqlite"], "reduced": ""}');
    }

    public function testAMissingExtensionIsRefusedWithItsName(): void
    {
        $this->expectExceptionObject(JobImageNotBuilt::missingExtensions('intakt-job/demo:main', ['pdo_sqlite']));

        $this->verify('{"version": "8.5.12", "extensions": ["intl"], "reduced": ""}');
    }

    public function testAProbeThatFailsIsRefusedWithItsEnd(): void
    {
        $runner = self::createStub(JobRunner::class);
        $end = new JobEnd(JobCause::Exited, 127);
        $runner->method('run')->willReturn(new JobResult($end, new JobOutput()));

        $this->expectExceptionObject(JobImageNotBuilt::probeFailed('intakt-job/demo:main', $end));

        new PhpInImage($runner)->verify('intakt-job/demo:main', self::IMAGE, PhpProfile::fromComposerJson(self::COMPOSER_JSON));
    }

    public function testAProbeThatRanInReducedModeIsRefusedWithTheFailedChecks(): void
    {
        $this->expectExceptionObject(JobImageNotBuilt::reducedMode('intakt-job/demo:main', 'output work'));

        $this->verify('{"version": "8.5.12", "extensions": ["intl", "pdo_sqlite"], "reduced": "output work"}');
    }

    public function testAProbeAnswerWithoutTheReducedModeIsRefused(): void
    {
        $this->expectExceptionObject(JobImageNotBuilt::probeUnreadable('intakt-job/demo:main'));

        $this->verify('{"version": "8.5.12", "extensions": ["intl", "pdo_sqlite"]}');
    }

    // Runs the probe's own code, because only it reads the variable docker/job/start-check.sh exports before it runs the job's command.
    public function testTheProbeRecordsTheReducedModeTheStartCheckExported(): void
    {
        $runner = $this->createMock(JobRunner::class);
        $command = [];
        $runner->expects($this->once())->method('run')->willReturnCallback(function (JobSpec $spec) use (&$command): JobResult {
            $command = [...$spec->command];

            return $this->resultWith('{"version": "8.5.12", "extensions": ["intl", "pdo_sqlite"], "reduced": ""}');
        });
        new PhpInImage($runner)->verify('intakt-job/demo:main', self::IMAGE, PhpProfile::fromComposerJson(self::COMPOSER_JSON));
        $output = sys_get_temp_dir().'/intakt-php-probe-'.bin2hex(random_bytes(8));
        mkdir($output);

        try {
            $probe = new Process([PHP_BINARY, $command[1], str_replace('"'.JobSpec::OUTPUT_DIRECTORY.'/', '"'.$output.'/', $command[2])], env: ['INTAKT_REDUCED_MODE' => 'work']);
            $probe->mustRun();
            $answer = json_decode((string) file_get_contents($output.'/php.json'), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            new Filesystem()->remove($output);
        }

        self::assertIsArray($answer);
        self::assertSame('work', $answer['reduced']);
    }

    public function testAProbeAnswerWithoutAVersionIsRefused(): void
    {
        $this->expectExceptionObject(JobImageNotBuilt::probeUnreadable('intakt-job/demo:main'));

        $this->verify('{"version": "eight", "extensions": ["intl"], "reduced": ""}');
    }

    public function testAProbeAnswerWithAnExtensionThatIsNoTextIsRefused(): void
    {
        $this->expectExceptionObject(JobImageNotBuilt::probeUnreadable('intakt-job/demo:main'));

        $this->verify('{"version": "8.5.12", "extensions": ["intl", 7], "reduced": ""}');
    }

    private function verify(string $answer): string
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturn($this->resultWith($answer));

        return new PhpInImage($runner)->verify('intakt-job/demo:main', self::IMAGE, PhpProfile::fromComposerJson(self::COMPOSER_JSON));
    }

    private function resultWith(string $answer): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 0), new JobOutput(new JobOutputFile('php.json', $answer)));
    }
}
