<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\ProtectedClass;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Intakt\Core\Review\Infrastructure\AnswerForm;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict;
use Intakt\Core\Review\Infrastructure\VerdictInText;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SensitiveParameter;
use Symfony\AI\Platform\Exception\RuntimeException;
use Throwable;

// Only its decoded form shows a login the JSON escapes, so whatever cannot be decoded and written again is refused.
#[CoversClass(VerdictInText::class)]
#[CoversClass(ReviewJobRequest::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(Verdict::class)]
final class VerdictInTextTest extends TestCase
{
    public const string TOKEN = 'PLANT-login-token';

    public const string ESCAPED_TOKEN = '\u0050LANT-login-token';

    public const string PROPOSAL_ONLY = '{"verdict":"changes","findings":[{"id":"F1","severity":"P1","file":"docs/user/README.md","line":1,"symbol":null,"text":"Split the chapter.","fixable_by":"developer","repeat":false,"requirement":"Proposal: user guide structure","evidence":null,"regression":false,"title":"Split the long chapter","kind":"other"}],"resolved":[],"follow_ups":[]}';

    #[DataProvider('verdictsQuotingTheLoginEscaped')]
    public function testALoginEscapedInTheVerdictsOwnJsonReachesNoVerdictAndNoExceptionOfItsChain(string $json, ?string $text): void
    {
        $read = null;
        $shown = [];
        try {
            $verdict = $this->read($json);
            $read = $verdict->findings[0]->text;
            $shown[] = print_r($verdict, true);
        } catch (RuntimeException $failure) {
            for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                $shown[] = $cause->getMessage();
            }
        }

        self::assertSame($text, $read);
        self::assertStringNotContainsString('LANT-login-token', implode("\n", $shown));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function verdictsQuotingTheLoginEscaped(): iterable
    {
        $quoted = str_replace('Split the chapter.', self::ESCAPED_TOKEN, self::PROPOSAL_ONLY);
        $read = Redaction::MARKER;
        yield 'a finding' => [$quoted, $read];
        yield 'a follow-up' => [str_replace('"follow_ups":[]', '"follow_ups":["'.self::ESCAPED_TOKEN.'"]', $quoted), $read];
        yield 'a key given twice, the first hidden by the second' => [str_replace('"text":', '"text":"'.self::ESCAPED_TOKEN.'","text":', $quoted), $read];
        yield 'a hidden number that cannot be written again' => [str_replace('"line":1', '"line":1e999,"line":1', $quoted), $read];
        yield 'a number that cannot be written again' => [str_replace('"line":1', '"line":1e999', $quoted), null];
        yield 'an integer that loses precision' => [str_replace('"line":1', '"line":12345678901234567890123', $quoted), null];
        yield 'a key' => [str_replace('"resolved"', '"'.self::ESCAPED_TOKEN.'":1,"resolved"', $quoted), null];
        yield 'a nested list' => [str_replace('"resolved":[]', '"resolved":[["'.self::ESCAPED_TOKEN.'"]]', $quoted), null];
        yield 'too deep a nesting' => [str_replace('"resolved":[]', '"resolved":['.str_repeat('[', 600).str_repeat(']', 600).']', $quoted), null];
        yield 'half a surrogate pair' => [str_replace('"symbol":null', '"symbol":"\ud800"', $quoted), null];
    }

    public function testARefusedVerdictKeepsItsRawTextOutOfEveryTraceOfTheChain(): void
    {
        $extra = str_replace('"resolved"', '"'.self::ESCAPED_TOKEN.'":1,"resolved"', self::PROPOSAL_ONLY);
        $tooLarge = str_replace('"resolved"', '"'.self::ESCAPED_TOKEN.'":1e999,"resolved"', self::PROPOSAL_ONLY);
        $answers = [
            [AnswerForm::ProseAroundBlock, $this->fenced($extra)],
            [AnswerForm::ProseAroundBlock, "~~~\n".self::TOKEN."\n~~~\n".$this->fenced($tooLarge)],
            [AnswerForm::ProseAroundBlock, '```'.self::TOKEN."\n".$this->fenced($extra)],
            [AnswerForm::ProseAroundBlock, $this->fenced($extra).$this->fenced($extra)],
            [AnswerForm::Json, $extra],
            [AnswerForm::Json, $tooLarge],
        ];
        $request = $this->request();
        foreach ($answers as $number => [$form, $answer]) {
            $shown = $this->shownByAFailureOf(static fn (): Verdict => new VerdictInText(StoredSerializerFactory::create(), $form)->verdictOf($answer, $request->withoutLogin(...)));

            self::assertStringStartsWith('told:', $shown, (string) $number);
            self::assertStringNotContainsString('LANT-login-token', $shown, (string) $number);
        }
    }

    // Asked of the redactor, because the strict mapping refuses such JSON whatever the redactor was given.
    #[DataProvider('jsonThatCannotBeWrittenAgain')]
    public function testJsonThatCannotBeWrittenAgainIsNeverReadWithItsEscapes(string $json): void
    {
        $given = null;
        try {
            $_ = $this->reader()->verdictOf($this->fenced($json), static function (string $text) use (&$given): string {
                return $given = $text;
            });
        } catch (RuntimeException) {
        }

        self::assertSame('', $given);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function jsonThatCannotBeWrittenAgain(): iterable
    {
        yield 'a number too large' => [str_replace('"resolved"', '"'.self::ESCAPED_TOKEN.'":1e999,"resolved"', self::PROPOSAL_ONLY)];
        yield 'a byte that is no UTF-8' => [str_replace('Split the chapter.', self::ESCAPED_TOKEN."\xff", self::PROPOSAL_ONLY)];
        yield 'too deep a nesting' => [str_replace('"resolved":[]', '"resolved":["'.self::ESCAPED_TOKEN.'",'.str_repeat('[', 600).str_repeat(']', 600).']', self::PROPOSAL_ONLY)];
    }

    public function testAVerdictWithoutARedactorIsReadAsItIs(): void
    {
        self::assertSame('Split the chapter.', $this->reader()->verdictOf($this->fenced(self::PROPOSAL_ONLY))->findings[0]->text);
    }

    public function testAFindingAReviewerMarksFixableByTheDeveloperIsRead(): void
    {
        self::assertSame(FixableBy::Developer, $this->reader()->verdictOf($this->fenced(self::PROPOSAL_ONLY))->findings[0]->fixable_by);
    }

    // An invalid class counts as loosening, which a refused answer would hide as a failed review.
    #[TestWith(['["loosens"]'])]
    #[TestWith(['{"class":"loosens"}'])]
    #[TestWith(['true'])]
    #[TestWith(['7'])]
    #[TestWith(['"weakens"'])]
    public function testAClassOrAReasonOfAnyInvalidKindIsReadAsNoneInBothAnswerForms(string $invalid): void
    {
        $answer = '{"verdict":"approve","findings":[],"resolved":[],"follow_ups":[],"protected":'.$invalid.',"protected_reason":'.('"weakens"' === $invalid ? 'null' : $invalid);

        $plain = $this->reader()->verdictOf($this->fenced($answer.'}'))->toVerdict();
        $citing = $this->reader()->citingVerdictOf($this->fenced($answer.',"cited":[]}'))->withoutCitations()->toVerdict();

        self::assertSame([null, null, null, null], [$plain->protected, $plain->protected_reason, $citing->protected, $citing->protected_reason]);
    }

    public function testAnInvalidClassExcusesNoOtherInvalidField(): void
    {
        $this->expectException(RuntimeException::class);

        $_ = $this->reader()->verdictOf($this->fenced('{"verdict":"approve","findings":[],"resolved":[1],"follow_ups":[],"protected":["loosens"],"protected_reason":null}'));
    }

    public function testAValidClassIsReadWithItsReasonInBothAnswerForms(): void
    {
        $answer = '{"verdict":"approve","findings":[],"resolved":[],"follow_ups":[],"protected":"loosens","protected_reason":"It drops a check."';

        $plain = $this->reader()->verdictOf($this->fenced($answer.'}'))->toVerdict();
        $citing = $this->reader()->citingVerdictOf($this->fenced($answer.',"cited":[]}'))->withoutCitations()->toVerdict();

        self::assertSame([ProtectedClass::Loosens, 'It drops a check.'], [$plain->protected, $plain->protected_reason]);
        self::assertSame([ProtectedClass::Loosens, 'It drops a check.'], [$citing->protected, $citing->protected_reason]);
    }

    private function read(string $json): Verdict
    {
        return $this->reader()->verdictOf($this->fenced($json), $this->request()->withoutLogin(...));
    }

    private function reader(): VerdictInText
    {
        return new VerdictInText(StoredSerializerFactory::create(), AnswerForm::ProseAroundBlock);
    }

    private function fenced(string $json): string
    {
        return "```json\n".$json."\n```";
    }

    private function request(): ReviewJobRequest
    {
        return new ReviewJobRequest('alpha', '/checkout', str_repeat('a', 40), 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'prompt', new AccountLogin(new Account(Provider::ClaudeCode, 'team'), self::TOKEN));
    }

    // Without the test runner's own frames, because they hold every other test; the closure is sensitive, because it holds the planted text itself.
    private function shownByAFailureOf(#[SensitiveParameter] Closure $call): string
    {
        $shown = '';
        $arguments = ini_set('zend.exception_ignore_args', '0');
        try {
            $call();
        } catch (RuntimeException $failure) {
            for ($cause = $failure; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                $shown .= 'told:'.$cause->getMessage().print_r(array_filter($cause->getTrace(), static fn (array $frame): bool => !str_starts_with($frame['class'] ?? '', 'PHPUnit')), true);
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $arguments);
        }

        return $shown;
    }
}
