<?php

declare(strict_types=1);

namespace Intakt\Gates;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Process\Exception\ExceptionInterface;

final readonly class PassedTree
{
    // Because git tracks nothing in its own folder and the gates are handed nothing from there, no file of the project can stand at this name in it, and the record changes nothing the check judges.
    public const string RECORD = 'intakt-passed-check.json';

    private function __construct(private TreeFingerprint $fingerprint, private ?string $taken, private int $startedAt, private string $day, private ClockInterface $clock)
    {
    }

    // Because the fingerprint is taken before any gate starts, a tree edited while the gates run never records a pass for what they did not see.
    public static function before(TreeFingerprint $fingerprint, ClockInterface $clock = new NativeClock()): self
    {
        $now = $clock->now();

        return new self($fingerprint, $fingerprint->taken(), $now->getTimestamp(), self::dayOf($now), $clock);
    }

    // Because the record is a file the checked code can write too, it only spares a run its caller asked to spare, never one that gates a change.
    public function hasPassed(): bool
    {
        $record = null === $this->taken ? null : $this->file();

        if (null === $this->taken || null === $record || !is_file($record)) {
            return false;
        }

        $expected = $this->contents($this->taken);

        // Because a record of any size would otherwise be read whole into memory, one byte past the expected length is enough to tell a longer one apart.
        if (@file_get_contents($record, length: strlen($expected) + 1) !== $expected) {
            return false;
        }

        // Because the tree may change between taking the fingerprint and finding its record, the pass stands only for a tree that still gives the same fingerprint once the record is found; because the lookup may cross midnight UTC, only while its day is still today.
        return $this->fingerprint->taken() === $this->taken && self::dayOf($this->clock->now()) === $this->day;
    }

    // Because only the latest pass is kept, one small file replaced whole never grows, and a temporary name renamed over it never leaves half a record.
    public function recordPass(): bool
    {
        // Because a file changed and changed back while the gates ran shows in its times, unless both changes fell in the second the fingerprint was taken, which the settled test refuses.
        if (null === $this->taken || $this->fingerprint->taken($this->startedAt) !== $this->taken) {
            return false;
        }

        $record = $this->file();
        $temporary = $record.'-'.bin2hex(random_bytes(8)).'.tmp';
        $handle = null === $record ? false : @fopen($temporary, 'x');

        if (null === $record || false === $handle) {
            return false;
        }

        $contents = $this->contents($this->taken);
        $written = @fwrite($handle, $contents);

        if (!@fclose($handle) || strlen($contents) !== $written || !@rename($temporary, $record)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    private function file(): ?string
    {
        $folder = $this->gitFolder();

        return null === $folder ? null : $folder.'/'.self::RECORD;
    }

    // Because a .git that leads to the checked folder itself or to another folder in it would put the record among the project's files, such a tree has no folder for it; a linked worktree has its own, outside the tree.
    private function gitFolder(): ?string
    {
        try {
            $located = new ProcessRunner()->git(['rev-parse', '--absolute-git-dir'], $this->fingerprint->root);
        } catch (RuntimeException|ExceptionInterface) {
            return null;
        }

        // Because git ends its answer with one newline and a folder's name may hold more, a name with one is refused, or the path might lead to another folder.
        $folder = $located->succeeded() && 1 === preg_match('~\A[^\n]+(?=\n\z)~', $located->output, $named) ? realpath($named[0]) : false;
        $root = realpath($this->fingerprint->root);

        if (false === $folder || false === $root) {
            return null;
        }

        return $folder === $root.'/.git' || !str_starts_with($folder.'/', rtrim($root, '/').'/') ? $folder : null;
    }

    // Because a gate may judge a date against today's (the reproductions gate does), a pass stands only for the UTC day its run started on.
    private function contents(string $fingerprint): string
    {
        return '{"fingerprint":"'.$fingerprint.'","day":"'.$this->day.'"}'."\n";
    }

    private static function dayOf(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
    }
}
