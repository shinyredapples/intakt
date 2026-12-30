<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\AlternatingProcessTable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

// The order of listings DeployProcessesOnTheInstallTest relies on, checked on its own because a cleanup can end the same way for another order.
#[CoversNothing]
final class AlternatingProcessTableTest extends TestCase
{
    private string $directory;

    public function testTheListingBeforeTheLaunchIsCompleteAndEveryOtherOneAfterItLeavesOutTheLaterProcesses(): void
    {
        new Filesystem()->mkdir($this->directory.'/proc/4242');
        $beforeTheLaunch = $this->pids();

        new Filesystem()->mkdir($this->directory.'/proc/4243');
        $afterTheLaunch = [$this->pids(), $this->pids(), $this->pids(), $this->pids()];

        self::assertSame(['4242'], $beforeTheLaunch);
        self::assertSame([['4242'], ['4242', '4243'], ['4242'], ['4242', '4243']], $afterTheLaunch);
    }

    public function testAProcessFromBeforeTheLaunchThatEndedIsInNoLaterListing(): void
    {
        new Filesystem()->mkdir($this->directory.'/proc/4242');
        self::assertSame(['4242'], $this->pids());

        new Filesystem()->remove($this->directory.'/proc/4242');

        self::assertSame([[], []], [$this->pids(), $this->pids()]);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-alternating-table-'.bin2hex(random_bytes(6));
        stream_wrapper_register(AlternatingProcessTable::SCHEME, AlternatingProcessTable::class);
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(AlternatingProcessTable::SCHEME);
        new Filesystem()->remove($this->directory);
    }

    /**
     * @return list<string>
     */
    private function pids(): array
    {
        $entries = scandir(AlternatingProcessTable::SCHEME.'://'.$this->directory.'/proc');
        self::assertNotFalse($entries);

        return array_values(array_filter($entries, ctype_digit(...)));
    }
}
