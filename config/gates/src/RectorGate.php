<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Override;

final readonly class RectorGate extends PhpFilesToolGate
{
    public function name(): string
    {
        return 'rector';
    }

    protected function tool(): string
    {
        return 'rector';
    }

    protected function arguments(Workspace $workspace, array $files): array
    {
        return [
            'process', '--dry-run', '--no-progress-bar', '--output-format=json',
            '--config='.$workspace->config('rector.php'),
        ];
    }

    #[Override]
    protected function checked(Workspace $workspace, PhpFileSelection $selection): GateResult
    {
        $batches = RectorPathBatches::of($workspace->root, $selection->files);
        // Because a class of another batch must stay known to Rector's type resolution, as it is when one run takes every file; a caller's own value never reaches a single run.
        $everyFile = count($batches) > 1 ? RectorPathsFile::written($selection->files) : false;
        $findings = [];

        foreach ($batches as $index => $paths) {
            // Because a list that cannot be written fails only its own batch, the findings of the other batches stay in the report.
            try {
                $pathsFile = RectorPathsFile::written($paths);
            } catch (ScopeFailure $failure) {
                $findings[] = self::TOOL_FAILED.$failure->getMessage();

                continue;
            }

            $findings = [...$findings, ...$this->findingsWith([
                RectorPathsFile::VARIABLE => $pathsFile,
                RectorPathsFile::EVERY_FILE_VARIABLE => $everyFile,
                RectorPathBatches::VARIABLE => (string) ($index + 1),
            ], $workspace, $selection)];
        }

        return GateResult::withFindings($this->name(), $this->merged($findings));
    }

    protected function findings(ProcessResult $result): array
    {
        $report = JsonNode::parse($result->output);

        if (!$report instanceof JsonNode) {
            return [];
        }

        // Because an error that names no file, such as a worker that crashed, is a failure of the tool, not a finding in a file
        $findings = array_map(static fn (JsonNode $error): string => '' === $error->get('file')->text() ? self::TOOL_FAILED.$error->get('message')->text() : $error->get('file')->text().' '.$error->get('message')->text(), $report->get('errors')->items());

        foreach ($report->get('file_diffs')->items() as $diff) {
            $findings[] = $diff->get('file')->text().' would be changed by '.implode(', ', $this->rectorNames($diff));
        }

        return $findings;
    }

    // Because the workers report in no fixed order, and a batch whose tool failed must not disappear behind the findings the report cuts off.
    /**
     * @param list<string> $findings
     *
     * @return list<string>
     */
    private function merged(array $findings): array
    {
        $findings = array_unique($findings);
        sort($findings, SORT_STRING);
        $failures = array_filter($findings, static fn (string $finding): bool => str_starts_with($finding, self::TOOL_FAILED));

        return [...array_values($failures), ...array_values(array_diff($findings, $failures))];
    }

    /**
     * @return list<string>
     */
    private function rectorNames(JsonNode $diff): array
    {
        return array_map(
            static fn (JsonNode $rector): string => basename(str_replace('\\', '/', $rector->text())),
            $diff->get('applied_rectors')->items(),
        );
    }
}
