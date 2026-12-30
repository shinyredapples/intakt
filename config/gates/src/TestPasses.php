<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class TestPasses
{
    private const string SKIPPED_GATES_PASS = 'gates pass skipped, the change leaves the gate code, the gate tests and their inputs unchanged';
    private const string GATES_PASS_LEFT = 'gates pass left to a run with --tests=gates';

    /**
     * @param array<string, string> $configurations
     */
    private function __construct(
        public array $configurations,
        public ?string $note,
    ) {
    }

    // Because unchanged gate code with an unchanged lock file gives the same result, a change that leaves both skips the gates pass; every push to main runs both passes.
    /**
     * @throws ScopeFailure
     */
    public static function of(Workspace $workspace, ?TestsPass $only): self
    {
        $gatesAreDue = $workspace->changesGateTests();
        $configurations = [];

        foreach ($gatesAreDue ? TestsPass::cases() : [TestsPass::Sqlite] as $pass) {
            if (in_array($only, [null, $pass], true)) {
                $configurations[$pass->value] = $pass->configuration();
            }
        }

        return new self($configurations, match (true) {
            !$gatesAreDue => self::SKIPPED_GATES_PASS,
            isset($configurations[TestsPass::Gates->value]) => null,
            default => self::GATES_PASS_LEFT,
        });
    }

    public function noteOn(GateResult $result): GateResult
    {
        return null === $this->note ? $result : $result->noted($this->note);
    }
}
