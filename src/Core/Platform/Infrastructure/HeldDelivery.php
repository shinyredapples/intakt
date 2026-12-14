<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

// The lock of one delivery and its dated marker, carried on its envelope until the consumer settles it; never sent, because a lock belongs to the process that took it.
final readonly class HeldDelivery implements NonSendableStampInterface
{
    // The text form of the queue table's delivered_at, in UTC, so a recovery compares the marker's date with the row's column as written.
    private const string DATE_FORMAT = 'Y-m-d H:i:s';

    // Longer than any date, so a file that holds more than one is read far enough to be refused.
    private const int DATE_READ = 64;

    /**
     * @param resource $lock
     * @param resource $dating
     */
    public function __construct(
        private string $lockFile,
        private mixed $lock,
        private string $marker,
        private mixed $dating,
    ) {
    }

    public function writeDate(DateTimeImmutable $at): void
    {
        $this->overwrite($at->setTimezone(new DateTimeZone('UTC'))->format(self::DATE_FORMAT));
    }

    // Left empty when no date can be trusted, because an undated marker never counts as proof that its delivery was abandoned.
    public function clearDate(): void
    {
        $this->overwrite('');
    }

    // Null for any text that is not exactly one calendar date in the written form (a NUL byte, a day the calendar lacks, a partial write), so doubt never passes for a date.
    public function writtenDate(): ?DateTimeImmutable
    {
        $text = rewind($this->dating) ? @stream_get_contents($this->dating, self::DATE_READ) : false;

        return is_string($text) ? self::dateIn($text) : null;
    }

    // Shared with the recovery's read of delivered_at, so the marker and the column are parsed by one rule, at whole seconds in UTC.
    public static function dateIn(string $text): ?DateTimeImmutable
    {
        // The shape first, because createFromFormat() throws on a NUL byte instead of failing.
        if (1 !== preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $text)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!'.self::DATE_FORMAT, $text, new DateTimeZone('UTC'));

        return false !== $date && $date->format(self::DATE_FORMAT) === $text ? $date : null;
    }

    // Both files are removed while the lock is still held, so a consumer that opens the lock name next gets a file nobody else can lock any more, and never reads this delivery's date.
    public function release(): void
    {
        @unlink($this->marker);
        fclose($this->dating);
        @unlink($this->lockFile);
        flock($this->lock, LOCK_UN);
        fclose($this->lock);
    }

    // Only the operating-system lock is given up, so a recovery that failed to settle the row keeps the proof for its next run.
    public function leaveFiles(): void
    {
        fclose($this->dating);
        flock($this->lock, LOCK_UN);
        fclose($this->lock);
    }

    private function overwrite(string $text): void
    {
        if (!@ftruncate($this->dating, 0) || !@rewind($this->dating) || strlen($text) !== @fwrite($this->dating, $text) || !@fflush($this->dating)) {
            throw DeliveryLockFailed::unreachable($this->marker);
        }
    }
}
