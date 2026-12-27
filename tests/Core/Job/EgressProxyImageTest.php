<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Job\Infrastructure\EgressProxySources;
use Intakt\Core\Job\Infrastructure\EngineAnswer;
use Intakt\Core\Job\Infrastructure\ImageBuild;
use Intakt\Core\Job\Infrastructure\JobInstall;
use PharData;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(EgressProxyImage::class)]
#[CoversClass(EgressProxySources::class)]
#[UsesClass(DockerEngine::class)]
#[UsesClass(DockerEngineFailed::class)]
#[UsesClass(EngineAnswer::class)]
#[UsesClass(ImageBuild::class)]
#[UsesClass(JobInstall::class)]
final class EgressProxyImageTest extends TestCase
{
    private const string BUILT_BY_HAND = 'intakt-egress-proxy';

    private FakeDockerEngine $engine;
    private LockFactory $locks;
    private string $folder;

    public function testTwoInstallsOfOneReleaseUseTheSameImage(): void
    {
        $one = $this->readyFrom($this->release('one'));
        $other = $this->readyFrom($this->release('other'));

        self::assertSame($one, $other);
        self::assertMatchesRegularExpression('/^intakt-egress-proxy:[0-9a-f]{64}$/D', $one);
    }

    #[TestWith(['Dockerfile'])]
    #[TestWith(['entrypoint.sh'])]
    #[TestWith(['login-gateway.mjs'])]
    public function testAReleaseThatChangesASourceUsesAnotherImage(string $source): void
    {
        $before = $this->readyFrom($this->release('before'));
        $changed = $this->release('after');
        new Filesystem()->appendToFile($changed.'/'.$source, "\n");

        self::assertNotSame($before, $this->readyFrom($changed));
    }

    public function testAReleaseThatAddsRenamesOrRemovesASourceUsesAnotherImage(): void
    {
        $images = [$this->readyFrom($this->release('before'))];
        $changed = $this->release('after');

        new Filesystem()->dumpFile($changed.'/conf/.extra', 'x');
        $images[] = $this->readyFrom($changed);
        new Filesystem()->rename($changed.'/conf/.extra', $changed.'/conf/.extrax');
        $images[] = $this->readyFrom($changed);
        new Filesystem()->remove([$changed.'/conf', $changed.'/login-gateway.mjs']);
        $images[] = $this->readyFrom($changed);

        self::assertCount(4, array_unique($images));
    }

    public function testAfterAnUpdateTheImageIsBuiltFromTheReleasesOwnSources(): void
    {
        $before = $this->release('before');
        $earlier = $this->readyFrom($before);
        $this->engine->images->holdOnly(self::BUILT_BY_HAND, $earlier);
        $after = $this->release('after');
        new Filesystem()->appendToFile($after.'/entrypoint.sh', "# changed by the update\n");

        $image = $this->readyFrom($after);

        self::assertNotContains($image, [self::BUILT_BY_HAND, $earlier]);
        self::assertSame([$image], $this->engine->images->asked());
        self::assertSame($this->filesIn($after), $this->filesInLastContext());
        self::assertTrue($this->engine->images->holds($earlier));
    }

    public function testAnImageTheEngineHasIsNotBuiltAgain(): void
    {
        $this->engine->images->holdOnly();
        $release = $this->release('one');

        $first = $this->readyFrom($release);
        $second = $this->readyFrom($release);

        self::assertSame($first, $second);
        self::assertCount(1, $this->engine->images->asked());
    }

    public function testAFailedBuildSaysWhyAndHowToBuildTheImageByHand(): void
    {
        $this->engine->images->holdOnly(self::BUILT_BY_HAND);
        $this->engine->images->failBuildsWith('returned a non-zero code: 100', ...array_map(static fn (int $line): string => sprintf('line %d of the build', $line), range(1, 21)));

        $failure = $this->failureFrom($this->release('one'));

        $image = $this->engine->images->asked()[0];
        self::assertStringContainsString($image.' could not be built', $failure);
        self::assertStringContainsString('docker build -t '.$image.' docker/egress-proxy', $failure);
        self::assertStringContainsString("returned a non-zero code: 100\nline 2 of the build\n", $failure);
        self::assertStringEndsWith('line 21 of the build', $failure);
        self::assertStringNotContainsString("line 1 of the build\n", $failure);
    }

    public function testABuildTheEngineRefusesSaysWhy(): void
    {
        $this->engine->images->holdOnly();
        $this->engine->images->refuseBuildsWith('no space left on device');

        self::assertStringContainsString('The Docker Engine refused build with status 500: no space left on device', $this->failureFrom($this->release('one')));
    }

    // A file in a .phar folder, because PharData refuses to add one and so stands for every archive that cannot be written.
    public function testSourcesThatCannotBePackedSayWhy(): void
    {
        $this->engine->images->holdOnly();
        $release = $this->release('one');
        new Filesystem()->dumpFile($release.'/.phar/stub', 'x');

        self::assertMatchesRegularExpression('/could not be built.*The reason: .*\.phar/s', $this->failureFrom($release));
        self::assertSame([], $this->engine->images->asked());
    }

    public function testALockStoreThatFailsSaysWhy(): void
    {
        $this->engine->images->holdOnly();
        $store = self::createStub(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new LockAcquiringException('the lock store is down'));
        $this->locks = new LockFactory($store);

        self::assertMatchesRegularExpression('/could not be built.*The reason: Failed to acquire the/s', $this->failureFrom($this->release('one')));
        self::assertSame([], $this->engine->images->asked());
    }

    public function testTheNextJobTriesAFailedBuildAgain(): void
    {
        $this->engine->images->holdOnly();
        $this->engine->images->failBuildsWith('no route to host');
        $release = $this->release('one');
        $this->failureFrom($release);
        $this->engine->images->buildAgain();

        self::assertTrue($this->engine->images->holds($this->readyFrom($release)));
    }

    // The clock ends the other build at the first pause, because that forces the order without a second process.
    public function testAJobWaitsForTheBuildOfAnotherProcessAndUsesItsImage(): void
    {
        $release = $this->release('one');
        $image = $this->readyFrom($release);
        $this->engine->images->holdOnly();
        $other = $this->locks->createLock('intakt-image-'.$image, ttl: null);
        self::assertTrue($other->acquire());

        $used = $this->readyFrom($release, $this->clockEndingTheBuildOf($image, $other));

        self::assertSame($image, $used);
        self::assertSame([], $this->engine->images->asked());
    }

    public function testMissingSourcesAreAFailureAndNeverAnotherImage(): void
    {
        self::assertStringContainsString($this->folder.'/absent', $this->failureFrom($this->folder.'/absent'));
        self::assertSame([], $this->engine->images->asked());
    }

    public function testAFolderWithoutSourcesIsAFailureAndNeverAnotherImage(): void
    {
        new Filesystem()->mkdir($this->folder.'/empty');

        self::assertStringContainsString('it holds no files', $this->failureFrom($this->folder.'/empty'));
        self::assertSame([], $this->engine->images->asked());
    }

    public function testAnUnreadableSourceIsAFailureAndNeverAnotherImage(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Root reads a file without any permission.');
        }

        $release = $this->release('one');
        chmod($release.'/entrypoint.sh', 0o000);

        self::assertStringContainsString('entrypoint.sh', $this->failureFrom($release));
        self::assertSame([], $this->engine->images->asked());
    }

    #[TestWith(['login-gateway.mjs', 'secret.txt'])]
    #[TestWith(['conf', 'outside'])]
    #[TestWith(['gone', 'nowhere'])]
    public function testASymbolicLinkAmongTheSourcesIsAFailureAndNeverSentToTheEngine(string $link, string $target): void
    {
        $this->engine->images->holdOnly();
        $release = $this->release('one');
        new Filesystem()->dumpFile($this->folder.'/secret.txt', 'synthetic file outside the sources');
        new Filesystem()->dumpFile($this->folder.'/outside/secret.txt', 'synthetic file outside the sources');
        new Filesystem()->remove($release.'/'.$link);
        new Filesystem()->symlink($this->folder.'/'.$target, $release.'/'.$link);

        self::assertStringContainsString($link.' is a symbolic link', $this->failureFrom($release));
        self::assertSame([], $this->engine->images->asked());
    }

    public function testASourceNamedByANumberIsSentToTheEngine(): void
    {
        $this->engine->images->holdOnly();
        $release = $this->release('one');
        new Filesystem()->dumpFile($release.'/123', 'numbered');

        $this->readyFrom($release);
        $this->filesInLastContext();

        self::assertStringEqualsFile($this->folder.'/sent/123', 'numbered');
    }

    protected function setUp(): void
    {
        $this->engine = new FakeDockerEngine();
        $this->locks = new LockFactory(new InMemoryStore());
        $this->folder = sys_get_temp_dir().'/intakt-egress-image-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function release(string $name): string
    {
        new Filesystem()->mirror(ShippedEgressProxyImage::SOURCES, $this->folder.'/'.$name);

        return $this->folder.'/'.$name;
    }

    private function readyFrom(string $sources, ?ClockInterface $clock = null): string
    {
        $engine = new DockerEngine($this->engine->client(), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));

        return new EgressProxyImage($engine, $this->locks, $clock ?? $this->engine->clock, 'intakt-egress-proxy', $sources)->ready();
    }

    private function failureFrom(string $sources): string
    {
        try {
            $image = $this->readyFrom($sources);
        } catch (DockerEngineFailed $failure) {
            return $failure->getMessage();
        }

        self::fail($image.' was used.');
    }

    private function clockEndingTheBuildOf(string $image, LockInterface $lock): ClockInterface
    {
        $clock = self::createStub(ClockInterface::class);
        $clock->method('sleep')->willReturnCallback(function () use ($image, $lock): void {
            $this->engine->images->holdOnly($image);
            $lock->release();
        });

        return $clock;
    }

    /**
     * @return array<string, string>
     */
    private function filesIn(string $folder): array
    {
        $files = [];

        foreach (['Dockerfile', 'entrypoint.sh', 'login-gateway.mjs'] as $name) {
            $files[$name] = new Filesystem()->readFile($folder.'/'.$name);
        }

        return $files;
    }

    /**
     * @return array<string, string>
     */
    private function filesInLastContext(): array
    {
        $tar = $this->folder.'/sent.tar';
        new Filesystem()->dumpFile($tar, $this->engine->images->lastContext());
        new PharData($tar)->extractTo($this->folder.'/sent');

        return $this->filesIn($this->folder.'/sent');
    }
}
