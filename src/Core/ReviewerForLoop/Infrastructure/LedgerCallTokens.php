<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\ReviewerForLoop\Domain\TaskTokens;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenUsageRow;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;

// The model calls outside the build jobs: a task's sizing and the review rounds of its pull requests. In two reads, because only a call's started row names the task or round and only its ending row has the tokens, and the whole kind is most of a busy ledger.
final readonly class LedgerCallTokens
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
    ) {
    }

    /**
     * @param array<string, int> $taskOfChange
     *
     * @return array<int, TaskTokens>
     */
    public function of(string $project, array $taskOfChange, Week $week): array
    {
        $taskOfRound = $this->roundsOf($project, $taskOfChange);
        $taskOfName = array_combine(array_map(strval(...), $taskOfChange), $taskOfChange);

        return $this->spentOn($project, $this->mentionsOf('round', $taskOfRound) + $this->mentionsOf('task', $taskOfName), $week);
    }

    // By a number the caller gives each group of rounds, because the other loop's tasks are named on the forge and not in the ledger.
    /**
     * @param array<string, int> $groupOfRound
     *
     * @return array<int, TaskTokens>
     */
    public function ofRounds(string $project, array $groupOfRound, Week $week): array
    {
        return $this->spentOn($project, $this->mentionsOf('round', $groupOfRound), $week);
    }

    /**
     * @param array<string, int> $taskOfChange
     *
     * @return array<string, int>
     */
    private function roundsOf(string $project, array $taskOfChange): array
    {
        $rounds = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::ReviewStarted) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $round = $fields->text('round');
            $task = $taskOfChange[ChangeAddress::canonical($fields->text('change') ?? '')] ?? null;

            if (null !== $round && null !== $task && $project === $fields->text('project')) {
                $rounds[$round] = $task;
            }
        }

        return $rounds;
    }

    /**
     * @param array<array-key, int> $groupOfName
     *
     * @return array<string, int>
     */
    private function mentionsOf(string $field, array $groupOfName): array
    {
        return array_combine(array_map(fn (int|string $name): string => $this->mentionOf($field, (string) $name), array_keys($groupOfName)), $groupOfName);
    }

    // As a JSON string with its quotes, because a bare id or number would also match a longer one that starts with it.
    private function mentionOf(string $field, string $name): string
    {
        return sprintf('"%s":%s', $field, json_encode($name, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, int> $groupOfMention
     *
     * @return array<int, TaskTokens>
     */
    private function spentOn(string $project, array $groupOfMention, Week $week): array
    {
        $spent = array_fill_keys($groupOfMention, TaskTokens::counted(0));
        $groupOfCall = $this->callsOf($project, $groupOfMention, $week);
        $tokens = $this->tokensOfCalls(array_map(strval(...), array_keys($groupOfCall)), $week);

        // A call without an ending row ran or was cut off, so the count is a minimum.
        foreach ($groupOfCall as $call => $group) {
            $spent[$group] = $spent[$group]->plus($tokens[$call] ?? TaskTokens::atLeast(0));
        }

        return $spent;
    }

    /**
     * @param array<string, int> $groupOfMention
     *
     * @return array<string, int>
     */
    private function callsOf(string $project, array $groupOfMention, Week $week): array
    {
        $calls = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(...array_keys($groupOfMention)), LedgerEventKind::UsageRecorded) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $call = $fields->text('call');
            $group = $groupOfMention[$this->mentionOf('round', $fields->text('round') ?? '')] ?? $groupOfMention[$this->mentionOf('task', $fields->text('task') ?? '')] ?? null;

            if ('started' === $fields->text('phase') && $project === $fields->text('project') && null !== $call && null !== $group && $week->endsAfter($recorded->recordedAt)) {
                $calls[$call] = $group;
            }
        }

        return $calls;
    }

    /**
     * @param list<string> $calls
     *
     * @return array<string, TaskTokens>
     */
    private function tokensOfCalls(array $calls, Week $week): array
    {
        $tokens = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(...array_map(static fn (string $call): string => json_encode($call, JSON_THROW_ON_ERROR), $calls)), LedgerEventKind::UsageRecorded) as $recorded) {
            // Read into this class for an unsettled row too, because both hold the usages and tokensOf() tells them apart by their phase.
            $ended = $this->payloads->of($recorded, UsageSettled::class);

            if ($ended instanceof UsageSettled && in_array($ended->call, $calls, true) && $week->endsAfter($recorded->recordedAt)) {
                $tokens[$ended->call] = ($tokens[$ended->call] ?? TaskTokens::counted(0))->plus($this->tokensOf($ended));
            }
        }

        return $tokens;
    }

    // Complete only when the call settled with a usage, because an unsettled call keeps just the answers that could be read and a vendor may report none.
    private function tokensOf(UsageSettled $ended): TaskTokens
    {
        $spent = TaskTokens::sumOf(...array_map($this->tokensIn(...), $ended->usages));

        return 'settled' === $ended->phase && [] !== $ended->usages ? $spent : TaskTokens::atLeast($spent->count);
    }

    // A minimum without a prompt or completion count, because the row keeps null for a value the vendor did not report.
    private function tokensIn(TokenUsageRow $usage): TaskTokens
    {
        // Added part by part and not read from figures(), because its sums are plain integers and a vendor's counts can be larger than they hold.
        $cache = $usage->cacheBesidePrompt();
        $total = $this->sumOf($usage->prompt ?? 0, $usage->completion ?? 0, $cache->cacheRead, $cache->cacheWrite, $cache->cached);

        return null === $usage->prompt || null === $usage->completion ? TaskTokens::atLeast($total->count) : $total;
    }

    private function sumOf(int ...$counts): TaskTokens
    {
        return TaskTokens::sumOf(...array_map(TaskTokens::counted(...), $counts));
    }
}
