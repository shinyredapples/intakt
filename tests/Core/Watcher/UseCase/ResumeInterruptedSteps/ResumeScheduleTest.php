<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use DateTimeImmutable;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedSteps;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeSchedule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

#[CoversClass(ResumeSchedule::class)]
#[UsesClass(ResumeInterruptedSteps::class)]
final class ResumeScheduleTest extends TestCase
{
    public function testTheScheduleSendsOneResumePollEveryFiveSeconds(): void
    {
        $messages = new ResumeSchedule()->getSchedule()->getRecurringMessages();
        $start = new DateTimeImmutable('2026-12-06T10:00:00Z');

        self::assertCount(1, $messages);
        self::assertInstanceOf(ResumeInterruptedSteps::class, array_first([...$messages[0]->getMessages(new MessageContext('resume', 'id', $messages[0]->getTrigger(), $start))]));
        self::assertEquals($start->modify('+5 seconds'), $messages[0]->getTrigger()->getNextRunDate($start));
    }
}
