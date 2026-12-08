<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\ResumeInterruptedSteps;

use DateTimeImmutable;
use Intakt\Core\Budget\UseCase\NoticeLongDrain\NoticeLongDrain;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeInterruptedSteps;
use Intakt\Core\Watcher\UseCase\ResumeInterruptedSteps\ResumeSchedule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

#[CoversClass(ResumeSchedule::class)]
#[UsesClass(ResumeInterruptedSteps::class)]
#[UsesClass(NoticeLongDrain::class)]
final class ResumeScheduleTest extends TestCase
{
    public function testTheScheduleSendsOneResumePollEveryFiveSeconds(): void
    {
        $messages = new ResumeSchedule()->getSchedule()->getRecurringMessages();
        $start = new DateTimeImmutable('2026-12-06T10:00:00Z');

        self::assertCount(2, $messages);
        self::assertInstanceOf(ResumeInterruptedSteps::class, array_first([...$messages[0]->getMessages(new MessageContext('resume', 'id', $messages[0]->getTrigger(), $start))]));
        self::assertEquals($start->modify('+5 seconds'), $messages[0]->getTrigger()->getNextRunDate($start));
    }

    public function testTheScheduleChecksForALongDrainEveryMinute(): void
    {
        $messages = new ResumeSchedule()->getSchedule()->getRecurringMessages();
        $start = new DateTimeImmutable('2026-12-06T10:00:00Z');

        self::assertInstanceOf(NoticeLongDrain::class, array_first([...$messages[1]->getMessages(new MessageContext('resume', 'id', $messages[1]->getTrigger(), $start))]));
        self::assertEquals($start->modify('+1 minute'), $messages[1]->getTrigger()->getNextRunDate($start));
    }
}
