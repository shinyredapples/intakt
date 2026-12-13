<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(WatcherLineSubject::class)]
final class WatcherLineSubjectTest extends TestCase
{
    public function testTheSubjectNamesTheProjectByItsLengthBeforeThePullRequest(): void
    {
        self::assertSame('watch:6:widget:7', WatcherLineSubject::of('widget', '7'));
    }

    public function testAProjectNameHoldingTheSeparatorCannotMeetAnotherPullRequest(): void
    {
        self::assertNotSame(WatcherLineSubject::of('a:1', '2'), WatcherLineSubject::of('a', '1:2'));
    }
}
