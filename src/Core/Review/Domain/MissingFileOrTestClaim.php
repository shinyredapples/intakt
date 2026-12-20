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
    // No `test file`, because a declared test class says nothing about the file the reviewer names. The kind nouns come from ClaimedTestKind, so a wording change there reaches the parser.
    private const array GENERIC_TEST_NOUNS = ['test', 'tests', 'test case'];
    private const string ABSENT = 'does not exist|doesn\'t exist|is missing|is absent|is not present|cannot be found|is not found|is nowhere to be found';
    private const string END = '(?:\s+(?:in|from)\s+(?:the\s+)?(?:head|checkout|codebase|repository|branch|project))?\s*[.!]?\s*$';

    public function __construct(
        public SearchTargetKind $kind,
        public string $target,
        public ClaimedTestKind $testKind = ClaimedTestKind::Either,
    ) {
    }

    // Null for anything but the bare statement, so the whole text must be the claim: a finding that adds a cause, a consequence, a quoted diagnostic or a second allegation ("the test is missing, so the guard is untested") may be true although the target exists, and an existing file or test disproves only that it is absent. The parser may only fail closed.
    public static function of(Finding $finding): ?self
    {
        $target = $finding->search_target;

        if (!$target instanceof SearchTarget || SearchTargetKind::Name === $target->kind) {
            return null;
        }

        $nouns = SearchTargetKind::File === $target->kind ? self::FILE_NOUNS : self::testNouns();
        $spelled = '`?(?-i:'.preg_quote($target->value, '/').')`?';
        $absent = '/^\s*(?:the\s+|a\s+|an\s+)?(?:(?<before>'.$nouns.')\s+)?'.$spelled.'(?:\s+(?<after>'.$nouns.'))?\s+(?:'.self::ABSENT.')'.self::END.'/i';
        $none = '/^\s*(?:there\s+is\s+)?no\s+(?<before>'.$nouns.')\s+(?:named\s+|called\s+)?'.$spelled.self::END.'/i';

        if (1 !== preg_match($absent, $finding->text, $match) && 1 !== preg_match($none, $finding->text, $match)) {
            return null;
        }

        $named = array_values(array_filter(
            array_map(static fn (string $noun): ?ClaimedTestKind => ClaimedTestKind::tryFrom(strtolower($noun)), [$match['before'] ?? '', $match['after'] ?? '']),
            static fn (?ClaimedTestKind $named): bool => $named instanceof ClaimedTestKind && ClaimedTestKind::Either !== $named,
        ));

        // Null for both kinds at once, because no one declaration is both a class and a method.
        return in_array(ClaimedTestKind::TestClass, $named, true) && in_array(ClaimedTestKind::TestMethod, $named, true) ? null : new self($target->kind, $target->value, $named[0] ?? ClaimedTestKind::Either);
    }

    private static function testNouns(): string
    {
        $kinds = array_filter(array_map(static fn (ClaimedTestKind $kind): string => $kind->value, ClaimedTestKind::cases()), static fn (string $noun): bool => '' !== $noun);

        return implode('|', array_map(static fn (string $noun): string => preg_quote($noun, '/'), [...self::GENERIC_TEST_NOUNS, ...$kinds]));
    }
}
