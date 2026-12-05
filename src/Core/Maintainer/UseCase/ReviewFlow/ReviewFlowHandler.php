<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\ReviewFlow;

use Intakt\Core\Maintainer\Contract\FlowReviewAnswer;
use Intakt\Core\Maintainer\Contract\FlowReviewRequest;
use Intakt\Core\Maintainer\Contract\MaintainerServices;
use Intakt\Core\Maintainer\Domain\FlowReport;
use Intakt\Core\Maintainer\Domain\FlowReportText;
use Intakt\Core\Maintainer\Infrastructure\FlowReports;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Vendor\Contract\FlowReviewVendor;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Plain code writes the report and one session reads it; the answer's text is kept nowhere, because it is model output that is filed only after redaction and a secret scan: docs/design/05-architecture/09-maintainer-agent.md
#[AsCommandHandler]
final readonly class ReviewFlowHandler
{
    public const string WITHHELD = 'Intakt withheld this week\'s flow report, because its secret scan found a credential in it or could not complete. Give no finding.';

    public function __construct(
        private FlowReports $reports,
        private FlowReportText $text,
        private FlowReviewVendor $vendor,
        private Redactor $redactor,
        private LoggerInterface $logger,
        #[Autowire(param: MaintainerServices::URGENT_SHARE)]
        private float $urgentShare,
    ) {
    }

    public function __invoke(ReviewFlow $review): void
    {
        $report = $this->reports->of($review->project);
        if (!$report instanceof FlowReport) {
            $this->logger->warning('The open work of project {project} could not be read in full, so no weekly flow review ran.', ['project' => $review->project]);

            return;
        }

        $answer = $this->vendor->review(new FlowReviewRequest($review->project, $this->reportText($review->project, $report)));

        $this->record($review->project, $answer);
    }

    // Withheld whole when the redaction finds anything (a held credential or a secret shape) or cannot complete, because the titles in the report are text anyone can write and the scan fails closed: docs/design/05-architecture/14-threat-model.md
    private function reportText(string $project, FlowReport $report): string
    {
        $text = implode("\n", $this->text->lines($project, $report, $this->urgentShare));
        if ($this->redactor->redact($text) === $text) {
            return $text;
        }

        $this->logger->error('The flow report of project {project} held a credential or could not be scanned, so the weekly review session got only the note that it was withheld.', ['project' => $project]);

        return self::WITHHELD;
    }

    private function record(string $project, ?FlowReviewAnswer $answer): void
    {
        if (!$answer instanceof FlowReviewAnswer) {
            $this->logger->error('The weekly flow review of project {project} returned no valid answer, so the session failed.', ['project' => $project]);

            return;
        }

        $this->logger->info('The weekly flow review of project {project} returned {findings} findings.', ['project' => $project, 'findings' => count($answer->findings)]);
    }
}
