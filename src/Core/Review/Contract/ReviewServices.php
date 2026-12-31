<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// The container parameter names of this module, so config and code never spell one twice.
final readonly class ReviewServices
{
    public const string PANELS = 'intakt.review.panels';

    public const string MCP_URL = 'intakt.review.mcp_url';

    public const string JOB_IMAGES = 'intakt.review.job_images';

    public const string BOOT_IMAGE = 'intakt.review.boot_image';

    public const string SIZE_LIMITS = 'intakt.review.size_limits';

    public const string PROJECT_FILE = 'intakt.review.project_file';

    public const string PROBE_BUDGETS = 'intakt.review.probe_budgets';

    public const string UNREAD_HEADS = 'intakt.review.unread_heads';

    public const string CONVERSATION_DAYS = 'intakt.review.conversation_days';

    public const string OWNER_WAIT_CAP = 'intakt.review.owner_wait_cap';

    public const string VERIFIED_CYCLE_LIMITS = 'intakt.review.verified_cycle_limits';
}
