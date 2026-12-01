<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Plugin\GitHubForge\Contract\IssueCommentReads;
use Intakt\Plugin\GitHubForge\Contract\MilestoneItem;
use Intakt\Plugin\GitHubForge\Contract\MilestoneReads;
use Intakt\Plugin\GitHubForge\Contract\OpenMilestone;
use Intakt\Plugin\GitHubForge\Contract\WrittenComment;
use UnexpectedValueException;

// Answers the comment and milestone reads of intakt:maintainer:flow-report from the recording BUILD_RECORDING names, so the report runs on an install without GitHub: an item's `recorded_comments` are its comments (a person's own unless `by_this_app` marks one as posted by this App), and each `milestone` an item carries is an open milestone holding the items that carry it, and an item's `recorded_milestones` are open milestones that may hold no item.
final readonly class RecordedFlowAnswers implements IssueCommentReads, MilestoneReads
{
    public function writtenOn(string $project, int $number): array
    {
        $item = array_find($this->recordedItems(), static fn (array $item): bool => $number === $item['number']) ?? [];

        return array_map(static fn (array $comment): WrittenComment => new WrittenComment($comment['user']['login'], !($comment['by_this_app'] ?? false), $comment['by_this_app'] ?? false, $comment['body']), $item['recorded_comments'] ?? []);
    }

    public function openOf(string $project): array
    {
        $milestones = [];
        foreach ($this->recordedItems() as $item) {
            foreach ($item['recorded_milestones'] ?? [] as $empty) {
                $milestones[$empty['number']] ??= new OpenMilestone($empty['number'], $empty['title'], $this->moment($empty['due_on']), []);
            }

            $milestone = $item['milestone'] ?? null;
            if (null === $milestone) {
                continue;
            }

            $due = null === $milestone['due_on'] ? null : $this->moment($milestone['due_on']);
            $before = $milestones[$milestone['number']]->openItems ?? [];
            $milestones[$milestone['number']] = new OpenMilestone($milestone['number'], $milestone['title'], $due, [...$before, new MilestoneItem($item['number'])]);
        }

        return array_values($milestones);
    }

    // In GitHub's spelling of a due date, so the recording reads as the forge answers.
    private function moment(string $due): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $due, new DateTimeZone('UTC'));
        if (false === $moment) {
            throw new UnexpectedValueException(sprintf('The recording names the due date "%s" outside GitHub\'s spelling.', $due));
        }

        return $moment;
    }

    /**
     * @return list<array{number: int, milestone?: array{number: int, title: string, due_on: string|null}|null, recorded_comments?: list<array{user: array{login: string}, body: string, by_this_app?: bool}>, recorded_milestones?: list<array{number: int, title: string, due_on: string}>}>
     */
    private function recordedItems(): array
    {
        $file = $_SERVER['BUILD_RECORDING'] ?? $_ENV['BUILD_RECORDING'] ?? null;
        if (!is_string($file) || !is_file($file)) {
            return [];
        }

        /** @var list<array{number: int, milestone?: array{number: int, title: string, due_on: string|null}|null, recorded_comments?: list<array{user: array{login: string}, body: string, by_this_app?: bool}>, recorded_milestones?: list<array{number: int, title: string, due_on: string}>}> $items */
        $items = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        return $items;
    }
}
