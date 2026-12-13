<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

// The lock of one delivery, carried on its envelope until the consumer settles it; never sent, because a lock belongs to the process that took it.
final readonly class HeldDelivery implements NonSendableStampInterface
{
    // The text form of the queue table's delivered_at, in UTC, so a recovery compares the marker's date with the row's column as written.
    private const string DATE_FORMAT = 'Y-m-d H:i:s';

    // Longer than any date, so a file that holds more than one is read far enough to be refused.
    private const int DATE_READ = 64;

    /**
     * @param resource $handle
     */
    public function __construct(private string $marker, private mixed $handle)
    {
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
        $text = rewind($this->handle) ? @stream_get_contents($this->handle, self::DATE_READ) : false;

        // The shape first, because createFromFormat() throws on a NUL byte instead of failing.
        if (!is_string($text) || 1 !== preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $text)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!'.self::DATE_FORMAT, $text, new DateTimeZone('UTC'));

        return false !== $date && $date->format(self::DATE_FORMAT) === $text ? $date : null;
    }

    // Removed while still locked, so a consumer that opens the name next gets a file nobody else can lock any more.
    public function release(): void
    {
        @unlink($this->marker);
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }

    private function overwrite(string $text): void
    {
        if (!@ftruncate($this->handle, 0) || !@rewind($this->handle) || strlen($text) !== @fwrite($this->handle, $text) || !@fflush($this->handle)) {
            throw DeliveryLockFailed::unreachable($this->marker);
        }
    }
}
