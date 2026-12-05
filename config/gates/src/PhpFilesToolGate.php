<?php

declare(strict_types=1);

namespace Intakt\Gates;

abstract readonly class PhpFilesToolGate extends PhpFilesGate
{
    protected const string TOOL_FAILED = 'tool failed: ';

    abstract protected function tool(): string;

    /**
     * @param list<string> $files
     *
     * @return list<string>
     */
    abstract protected function arguments(Workspace $workspace, array $files): array;

    /**
     * @return list<string>
     */
    abstract protected function findings(ProcessResult $result): array;

    final protected function check(Workspace $workspace, PhpFileSelection $selection): GateResult
    {
        if (!$workspace->hasTool($this->tool())) {
            return GateResult::failedBecause($this->name(), 'missing tool '.$this->tool());
        }

        try {
            return $this->checked($workspace, $selection);
        } catch (ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }
    }

    protected function checked(Workspace $workspace, PhpFileSelection $selection): GateResult
    {
        return GateResult::withFindings($this->name(), $this->findingsWith([], $workspace, $selection));
    }

    /**
     * @param array<string, string|false> $environment
     *
     * @return list<string>
     */
    final protected function findingsWith(array $environment, Workspace $workspace, PhpFileSelection $selection): array
    {
        $result = $workspace->command([$workspace->tool($this->tool()), ...$this->arguments($workspace, $selection->files)], $environment);

        if ($result->succeeded()) {
            return [];
        }

        $findings = array_map(static fn (string $finding): string => str_replace($workspace->root.'/', '', $finding), $this->findings($result));

        return [] === $findings ? [self::TOOL_FAILED.$result->firstErrorLine()] : $findings;
    }
}
