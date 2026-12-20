<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The reviewer's plain statement that a file or a test is absent, kept with the target it names; excluded, because it is built per finding, not by the container.
#[Exclude]
final readonly class MissingFileOrTestClaim
{
    private const string FILE_NOUNS = 'file|path';
    // No `test file`, because a declared test class says nothing about the file the reviewer names.
    private const string TEST_NOUNS = 'test|tests|test class|test method|test case';
    private const string ABSENT = 'does not exist|doesn\'t exist|is missing|is absent|is not present|cannot be found|is not found|is nowhere to be found';
    private const string END = '(?:\s+(?:in|from)\s+(?:the\s+)?(?:head|checkout|codebase|repository|branch|project))?\s*[.!]?\s*$';

    public function __construct(
        public SearchTargetKind $kind,
        public string $target,
    ) {
    }

    // Null for anything but the bare statement, so the whole text must be the claim: a finding that adds a cause, a consequence, a quoted diagnostic or a second allegation ("the test is missing, so the guard is untested") may be true although the target exists, and an existing file or test disproves only that it is absent. The parser may only fail closed.
    public static function of(Finding $finding): ?self
    {
        $target = $finding->search_target;

        if (!$target instanceof SearchTarget || SearchTargetKind::Name === $target->kind) {
            return null;
        }

        $nouns = SearchTargetKind::File === $target->kind ? self::FILE_NOUNS : self::TEST_NOUNS;
        $spelled = '`?(?-i:'.preg_quote($target->value, '/').')`?';
        $absent = '/^\s*(?:the\s+|a\s+|an\s+)?(?:(?:'.$nouns.')\s+)?'.$spelled.'(?:\s+(?:'.$nouns.'))?\s+(?:'.self::ABSENT.')'.self::END.'/i';
        $none = '/^\s*(?:there\s+is\s+)?no\s+(?:'.$nouns.')\s+(?:named\s+|called\s+)?'.$spelled.self::END.'/i';

        return 1 === preg_match($absent, $finding->text) || 1 === preg_match($none, $finding->text) ? new self($target->kind, $target->value) : null;
    }
}
