<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Domain\MissingNameClaim;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MissingNameClaim::class)]
#[UsesClass(Finding::class)]
#[UsesClass(SearchTarget::class)]
final class MissingNameClaimTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function claimsThatTheNameIsAbsent(): iterable
    {
        yield 'not declared, with the kind after the name' => ['The `Thing` class is not declared.', 'Thing', 'class'];
        yield 'missing from the head' => ['The class `Thing` is missing from the head.', 'Thing', 'class'];
        yield 'named as missing' => ['The handler calls a missing class `Thing`.', 'Thing', 'class'];
        yield 'no class named' => ['There is no class named Thing.', 'Thing', 'class'];
        yield 'a lowercase class name spelled as code' => ['The class `map` is missing.', 'map', 'class'];
        yield 'an interface' => ['The interface `Thing` is missing.', 'Thing', 'interface'];
        yield 'the qualified owner named before the last part' => ['The call to `Shop\Cart` uses a missing method `save`.', 'Shop\Cart::save()', 'method'];
        yield 'instantiating a missing type means a class' => ['The handler instantiates a missing type `Thing`.', 'Thing', 'class'];
        yield 'instantiating a missing name means a class' => ['The handler instantiates a missing `Thing`.', 'Thing', 'class'];
        yield 'instantiating a missing class' => ['The handler instantiates a missing class `Thing`.', 'Thing', 'class'];
        yield 'a call marker the text drops beside a method word' => ['The method `Cart::save` does not exist.', 'Cart::save()', 'method'];
        yield 'a member as the target' => ['`Thing::save()` does not exist.', 'Thing::save()', ''];
        yield 'a member with its kind' => ['The method `Thing::total` is missing.', 'Thing::total', 'method'];
        yield 'the owner named before the last part' => ['The call to `Cart` uses a missing method `save`.', 'Cart::save()', 'method'];
        yield 'the owner named in plain words before the last part' => ['The call to Cart uses a missing method `save`.', 'Cart::save()', 'method'];
        yield 'a code name as the subject' => ['`Checkout` calls a missing class `Thing`.', 'Thing', 'class'];
        yield 'a qualified code name starting with an underscore as the subject' => ['`Shop\_Checkout` calls a missing class `Thing`.', 'Thing', 'class'];
        yield 'a code name with digits after its first letter as the subject' => ['`Http2Client` calls a missing class `Thing`.', 'Thing', 'class'];
        yield 'a controller as the subject' => ['The controller references an undefined class `Cart`.', 'Cart', 'class'];
        yield 'the caller as the subject' => ['The caller uses a missing class `Cart`.', 'Cart', 'class'];
        yield 'a code name as the receiver of the call' => ['The call to `Checkout` uses a missing class `Cart`.', 'Cart', 'class'];
        yield 'a call marker the target carries' => ['`helper()` does not exist.', 'helper()', ''];
        yield 'the head as subject' => ['The head has no class named `Thing`.', 'Thing', 'class'];
        yield 'a missing class the handler references' => ['The handler references an undefined class `Thing`.', 'Thing', 'class'];
        yield 'capitalized kind and absence words' => ['The Class `Thing` Does Not Exist in the repository.', 'Thing', 'class'];
        yield 'a member called with the marker the target carries' => ['The handler calls a missing `Cart::save()`.', 'Cart::save()', ''];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wordingsThatAreNoAbsenceClaim(): iterable
    {
        yield 'a namespace named as the receiver of a class' => ['The call to `Cart` uses a missing class `Thing`.', 'Cart\\Thing'];
        yield 'a bypass in the named class' => ['The `Thing` class skips the authorization check, so any user may save.', 'Thing'];
        yield 'missing inside the named class' => ['The authorization check in `Thing` is missing.', 'Thing'];
        yield 'missing something else' => ['`Thing` is missing an authorization check.', 'Thing'];
        yield 'missing from a path' => ['The class `Thing` is missing from the authorization path.', 'Thing'];
        yield 'missing from the project configuration' => ['The class `Thing` is missing from the project configuration.', 'Thing'];
        yield 'a hypothetical failure path' => ['If the loader encounters a missing class `Thing`, it skips authorization.', 'Thing'];
        yield 'a condition after the claim' => ['The loader skips authorization for a missing class `Thing`, if the fallback is enabled.', 'Thing'];
        yield 'a single-quoted error' => ['The loader fails with \'missing interface `Thing`.\' The namespace it passes is wrong.', 'Thing'];
        yield 'another owner of the name' => ['`Other\Thing` does not exist.', 'Thing'];
        yield 'a bypass in the named method' => ['Authorization bypass in `Thing::save()`: any user may save another user\'s order.', 'Thing::save()'];
        yield 'the member\'s last part as a plain word' => ['`Thing::save()` skips the ownership check and returns before the missing save.', 'Thing::save()'];
        yield 'the member\'s last part opening a clause' => ['`Thing::save()` writes before it checks the owner; save is missing.', 'Thing::save()'];
        yield 'an error quoted by the finding' => ['The loader fails with "missing interface `Thing`." The namespace it passes is wrong.', 'Thing'];
        yield 'a diagnostic the finding reports' => ['The factory reports a missing class `Thing`, but the factory is using the wrong namespace.', 'Thing'];
        yield 'a name the finding says exists' => ['The handler calls a missing class `Thing`, though `Thing` exists in another namespace.', 'Thing'];
        yield 'a name called not implemented' => ['The `Thing` class is not implemented: it holds no method.', 'Thing'];
        yield 'a name missing its implementation' => ['`Thing::save()` is missing, its implementation was dropped.', 'Thing::save()'];
        yield 'missing from the diff' => ['`Cart::total()` is missing from the diff.', 'Cart::total()'];
        yield 'not declared in the change' => ['`Cart::total()` is not declared in the change.', 'Cart::total()'];
        yield 'a tool failure' => ['PHPStan fails on an undefined method `Cart::save()`.', 'Cart::save()'];
        yield 'a diagnostic named after the match' => ["`Thing` is undefined, according to the analyzer's diagnostic.", 'Thing'];
        yield 'a plain word in another letter case' => ['The order does not exist.', 'Order'];
        yield 'a negated missing name' => ['There is no missing class `Thing`.', 'Thing'];
        yield 'a negation before a qualified name in the clause' => ['The handler does not call `App\Other::run()` or a missing class `Thing`.', 'Thing'];
        yield 'not a missing name' => ['The handler does not call a missing class `Thing`.', 'Thing'];
        yield 'an independent allegation in another sentence' => ['`Thing` is undefined. The handler also skips authorization.', 'Thing'];
        yield 'an independent allegation in the same sentence' => ['`Thing` is undefined, and the handler skips authorization.', 'Thing'];
        yield 'a consequence in the same sentence' => ['The class `Thing` is missing from the head, so the call fails.', 'Thing'];
        yield 'another owner after the last part' => ['The handler invokes a missing method `save`, on `OtherCart`.', 'Cart::save()'];
        yield 'an independent allegation before the claim' => ['The handler does not guard the call. `Thing` is not declared.', 'Thing'];
        yield 'a bare lowercase word without a kind' => ['The order does not exist.', 'order'];
        yield 'a bare function name after a using verb' => ['The handler calls a missing `helper`.', 'helper'];
        yield 'a bare capitalized function name after calls' => ['The handler calls a missing `Helper`.', 'Helper'];
        yield 'a member called without its marker' => ['The handler calls a missing `Cart::save`.', 'Cart::save'];
        yield 'a call marker the target lacks' => ['`helper()` does not exist.', 'helper'];
        yield 'another owner before the last part' => ['The call to `OtherCart` uses a missing method `save`.', 'Cart::save()'];
        yield 'another owner in plain code before the last part' => ['The call to OtherCart uses a missing method `save`.', 'Cart::save()'];
        yield 'another owner in camel case before the last part' => ['The call to otherCart uses a missing method `save`.', 'Cart::save()'];
        yield 'another allegation joined by a participle' => ['The handler skips authorization by calling a missing class `Thing`.', 'Thing'];
        yield 'another allegation joined before the claim' => ['The handler skips authorization and calls a missing class `Thing`.', 'Thing'];
        yield 'a quoted qualifier after the claim' => ['`Thing` is undefined, "in the generated client".', 'Thing'];
        yield 'a curly-quoted qualifier after the claim' => ['`Thing` is undefined, ‘in the generated client’.', 'Thing'];
        yield 'a place that is no whole head' => ['`Thing` is not declared anywhere.', 'Thing'];
        yield 'no class in a release artifact' => ['The release artifact has no class named `Thing`.', 'Thing'];
        yield 'a missing class a test simulates' => ['The test only simulates a missing class `Thing`.', 'Thing'];
        yield 'a check for a missing class' => ['The handler checks for a missing class `Thing`.', 'Thing'];
        yield 'a missing class a test asserts' => ['The test asserts a missing class `Thing`.', 'Thing'];
        yield 'another owner opening the clause before the last part' => ['OtherCart uses a missing method `save`.', 'Cart::save()'];
        yield 'a member\'s last part without its owner' => ['The handler calls a missing method `save`.', 'Thing::save()'];
        yield 'another allegation in a relative clause of the subject' => ['The handler that skips authorization calls a missing class `Thing`.', 'Thing'];
        yield 'a subject of several words before the verb' => ['The handler for guests calls a missing class `Thing`.', 'Thing'];
        yield 'a test calling a missing method' => ['The test calls a missing method `Cart::save()`.', 'Cart::save()'];
        yield 'a fixture class calling a missing class' => ['`CartFixture` uses a missing class `Thing`.', 'Thing'];
        yield 'a mock subject in plain words' => ['The mock references an undefined class `Thing`.', 'Thing'];
        yield 'a test method named in lower camel case' => ['`testHandlesUnavailableMethod` calls a missing method `Cart::save()`.', 'Cart::save()'];
        yield 'a test function named in snake case' => ['`cart_test` uses a missing class `Thing`.', 'Thing'];
        yield 'the owner as the caller of the last part' => ['`Cart` calls a missing method `save`.', 'Cart::save()'];
        yield 'the owner in plain words as the caller of the last part' => ['Cart calls a missing method `save`.', 'Cart::save()'];
        yield 'the owner in another letter case as the receiver' => ['The call to cart uses a missing method `save`.', 'Cart::save()'];
        yield 'a case word before the name, as for a missing match arm' => ['The case `Status::Closed` is missing.', 'Status::Closed'];
        yield 'a case word before the name with a declaration wording' => ['The case `Status::Closed` is not declared.', 'Status::Closed'];
        yield 'a case word before the name that cannot be found' => ['The case `Status::Closed` cannot be found.', 'Status::Closed'];
        yield 'a case word after the name that does not exist' => ['The `Status::Closed` case does not exist.', 'Status::Closed'];
        yield 'no case named after the head as subject, as for a missing match arm' => ['There is no case `Status::Closed`.', 'Status::Closed'];
        yield 'a missing case before the name' => ['The handler uses a missing case `Status::Closed`.', 'Status::Closed'];
        yield 'a case word after the name, as for a missing match arm' => ['The `Status::Closed` case is missing.', 'Status::Closed'];
        yield 'a case word after the last part' => ['The call to `Status` uses a missing `Closed` case.', 'Status::Closed'];
        yield 'an error as the subject' => ['The error references an undefined class `Thing`.', 'Thing'];
        yield 'nothing as the subject' => ['Nothing calls a missing class `Thing`.', 'Thing'];
        yield 'a condition spelled as code that is no PHP name as the subject' => ['`if ($guest)` calls a missing class `Thing`.', 'Thing'];
        yield 'a conditional word as the subject' => ['`when()` calls a missing class `Thing`.', 'Thing'];
        yield 'an HTML class attribute as the subject' => ['`class="Cart"` references an undefined class `Cart`.', 'Cart'];
        yield 'a status code spelled as code as the subject' => ['`404` references an undefined class `Cart`.', 'Cart'];
        yield 'a status code as the subject' => ['404 references an undefined class `Cart`.', 'Cart'];
        yield 'a status code spelled as code as the receiver' => ['The call to `404` uses a missing class `Cart`.', 'Cart'];
        yield 'a status code as the receiver' => ['The call to 404 uses a missing class `Cart`.', 'Cart'];
        yield 'a code name part that starts with a digit as the subject' => ['`Shop\4xx` references an undefined class `Cart`.', 'Cart'];
        yield 'a stylesheet as the subject' => ['The stylesheet references an undefined class `Cart`.', 'Cart'];
        yield 'a template as the subject' => ['The template uses an undefined class `Cart`.', 'Cart'];
        yield 'JS as the subject' => ['The JS references an undefined class `Cart`.', 'Cart'];
        yield 'a script as the subject' => ['The script uses an undefined class `Cart`.', 'Cart'];
        yield 'a view as the subject' => ['The view references an undefined class `Cart`.', 'Cart'];
        yield 'a page as the subject' => ['The page uses an undefined class `Cart`.', 'Cart'];
        yield 'a plain word that is no call before the receiver' => ['The JS to Cart uses a missing class `Thing`.', 'Thing'];
        yield 'an instantiated member' => ['The handler instantiates a missing `Thing::create()`.', 'Thing::create()'];
        yield 'a missing parent constructor call' => ['`parent::__construct()` is missing.', 'parent::__construct()'];
        yield 'a missing method call' => ['`Cart::authorize()` is missing.', 'Cart::authorize()'];
        yield 'an absent name without a kind' => ['`Thing` is absent.', 'Thing'];
        yield 'a fully qualified target the text names without its leading separator' => ['`Cart::save()` does not exist.', '\Cart::save()'];
        yield 'a fully qualified target in the text without its leading separator' => ['`App\Thing` is undefined.', '\App\Thing'];
        yield 'a short owner the target qualifies' => ['The call to `Cart` uses a missing method `save`.', 'Shop\Cart::save()'];
        yield 'a short owner in plain words the target qualifies' => ['The call to Cart uses a missing method `save`.', 'Shop\Cart::save()'];
        yield 'a bare capitalized word without a kind' => ['Order does not exist.', 'Order'];
        yield 'a bare capitalized word with a call marker' => ['Helper() does not exist.', 'Helper()'];
        yield 'a code name without a kind word, as for a function or constant' => ['`Thing` does not exist.', 'Thing'];
        yield 'a qualified name without a kind word' => ['App\Thing does not exist.', 'App\Thing'];
        yield 'a fully qualified code name without a kind word' => ['`\App\Thing` is undefined.', '\App\Thing'];
        yield 'an uppercase constant name without a kind word' => ['`DEBUG` is undefined.', 'DEBUG'];
        yield 'an instantiated interface' => ['The handler instantiates a missing interface `Thing`.', 'Thing'];
        yield 'an instantiated trait' => ['The handler instantiates a missing trait `Thing`.', 'Thing'];
        yield 'an instantiated enum' => ['The handler instantiates a missing enum `Thing`.', 'Thing'];
        yield 'a call marker only the target carries' => ['`Cart::STATUS` is undefined.', 'Cart::STATUS()'];
        yield 'a call marker only the target carries, beside a constant word' => ['The constant `Cart::STATUS` is undefined.', 'Cart::STATUS()'];
        yield 'a lowercase plain word after a kind word, as in a class map' => ['The class map is missing.', 'map'];
        yield 'a question after the claim' => ['The `Cart` class is missing...?', 'Cart'];
        yield 'a question mark ending the claim' => ['The `Cart` class is missing?', 'Cart'];
    }

    /**
     * @return iterable<string, array{SearchTargetKind}>
     */
    public static function targetsThatAreNoName(): iterable
    {
        yield 'a file' => [SearchTargetKind::File];
        yield 'a test' => [SearchTargetKind::Test];
    }

    #[DataProvider('claimsThatTheNameIsAbsent')]
    public function testAFindingSayingTheNameIsAbsentClaimsItWithTheStatedKind(string $text, string $target, string $kind): void
    {
        $claim = MissingNameClaim::of($this->finding($text, new SearchTarget(SearchTargetKind::Name, $target)));

        self::assertEquals(new MissingNameClaim($target, $kind), $claim);
    }

    #[DataProvider('wordingsThatAreNoAbsenceClaim')]
    public function testAWordingThatDoesNotSayTheNameIsAbsentYieldsNoClaim(string $text, string $target): void
    {
        self::assertNull(MissingNameClaim::of($this->finding($text, new SearchTarget(SearchTargetKind::Name, $target))));
    }

    #[DataProvider('targetsThatAreNoName')]
    public function testASearchTargetOtherThanANameYieldsNoClaim(SearchTargetKind $kind): void
    {
        self::assertNull(MissingNameClaim::of($this->finding('`Thing` does not exist.', new SearchTarget($kind, 'Thing'))));
    }

    public function testAFindingWithoutASearchTargetYieldsNoClaim(): void
    {
        self::assertNull(MissingNameClaim::of($this->finding('`Thing` does not exist.', null)));
    }

    private function finding(string $text, ?SearchTarget $target): Finding
    {
        return new Finding('A', Severity::P1, 'src/Thing.php', 1, null, $text, FixableBy::Builder, false, null, null, search_target: $target);
    }
}
