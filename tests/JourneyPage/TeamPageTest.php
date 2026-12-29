<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use Dom\Element;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Issue #4754: blog posts link the team page, so its file name stays team.html, and every role of the README's team line has one entry.
#[CoversNothing]
final class TeamPageTest extends TestCase
{
    private const string PAGES = __DIR__.'/../../docs/pages';
    private const array STATUS_BY_ROLE = [
        'The octopus conductor' => 'Works today',
        'Tech lead' => 'Joins with M7 Builder half',
        'Developer' => 'Joins with M7 Builder half',
        'Code reviewer' => 'Works today',
        'Judge' => 'Works today',
        'Security engineer' => 'Works today',
        'Designer' => 'Later',
        'AI engineer' => 'Later',
        'Maintainer' => 'Joins with M7 Builder half',
        'Technical writer' => 'Works today',
    ];

    public function testTheTeamPageListsEveryRoleInTheReadmeOrderWithASentence(): void
    {
        $roles = [];
        foreach ($this->page('team.html')->querySelectorAll('ol.team > li.member') as $member) {
            $roles[] = $role = trim((string) $this->element($member, 'h2')->textContent);
            self::assertNotSame('', trim((string) $this->element($member, 'p.does')->textContent), $role);
        }

        self::assertSame(array_keys(self::STATUS_BY_ROLE), $roles);
    }

    public function testEachRoleShowsItsExpectedStatus(): void
    {
        $statuses = [];
        foreach ($this->page('team.html')->querySelectorAll('ol.team > li.member') as $member) {
            $statuses[trim((string) $this->element($member, 'h2')->textContent)] = trim((string) $this->element($member, '.status')->textContent);
        }

        self::assertSame(self::STATUS_BY_ROLE, $statuses);
    }

    public function testTheKeyExplainsExactlyTheStatusesTheRolesShow(): void
    {
        $explained = [];
        foreach ($this->page('team.html')->querySelectorAll('ul.key .status') as $status) {
            $explained[] = trim((string) $status->textContent);
        }

        self::assertSame(array_values(array_unique(self::STATUS_BY_ROLE)), $explained);
    }

    // docs/plan.md numbers two sections T102 and T103: the M7 ones are the build-path self-check and the canary, so a role's milestone is read from where the plan names it, never from a task number.
    public function testEachStatusMatchesWhereThePlanNamesTheRole(): void
    {
        $sections = $this->planSectionsByHeading();
        $planned = static fn (string $role): bool => [] !== array_filter(array_keys($sections), static fn (string $heading): bool => str_starts_with($heading, $role.' (#'));

        foreach ($this->page('team.html')->querySelectorAll('ol.team > li.member') as $member) {
            $role = trim((string) $this->element($member, 'h2')->textContent);
            $status = trim((string) $this->element($member, '.status')->textContent);
            $inM7 = str_contains($sections['M7 Builder half'], $role);
            $inM8 = str_contains($sections['M8 Switch'], $role);

            match ($status) {
                'Joins with M7 Builder half' => self::assertTrue($inM7, $role.' is named in no M7 task'),
                'Joins with M8 Switch' => self::assertTrue($inM8 && !$inM7, $role.' is not an M8-only role'),
                'Later' => self::assertTrue(!$inM7 && !$inM8 && $planned($role), $role.' is in M7 or M8, or has no plan section of its own'),
                'Works today' => self::assertFalse($planned($role), $role.' works today but the plan still lists it as a later role'),
                default => self::fail($role.' shows the unknown status "'.$status.'"'),
            };
        }
    }

    public function testTheReadmeNamesTheRolesInTheTeamPageOrder(): void
    {
        $readme = (string) file_get_contents(__DIR__.'/../../README.md');
        $roles = array_keys(self::STATUS_BY_ROLE);

        self::assertStringContainsString('The octopus conducts: '.implode(', ', array_slice($roles, 1, -1)).' and '.array_last($roles).', in that order.', $readme);
    }

    public function testEveryPictureOnTheTeamPageHasALightAndADarkFileThatExists(): void
    {
        foreach ($this->page('team.html')->querySelectorAll('li.member .art') as $art) {
            $light = $this->element($art, 'img.lt');
            $dark = $this->element($art, 'img.dk');

            self::assertSame($light->getAttribute('alt'), $dark->getAttribute('alt'));
            self::assertNotSame('', (string) $light->getAttribute('alt'));
            foreach ([$light, $dark] as $image) {
                self::assertFileExists(self::PAGES.'/'.$image->getAttribute('src'));
            }
        }
    }

    public function testTheHomePageLinksTheTeamPageNearThePanelAndInTheFooter(): void
    {
        $home = $this->page('index.html');

        self::assertNotNull($home->querySelector('#how-h + .more-team a[href="team.html"]'));
        self::assertNotNull($home->querySelector('footer a[href="team.html"]'));
    }

    public function testTheSkipLinkOfTheTeamPageTargetsItsOnlyMainLandmark(): void
    {
        $page = $this->page('team.html');

        self::assertCount(1, $page->querySelectorAll('main'));
        self::assertSame('#'.$this->element($page, 'main')->id, $this->element($page, 'a.skip')->getAttribute('href'));
    }

    public function testEachPageSetsItsThemeFromTheSharedScriptBeforeTheStylesheet(): void
    {
        foreach (['index.html', 'team.html'] as $name) {
            $page = $this->page($name);
            $head = $this->element($page, 'head');
            $script = $this->element($head, 'script');

            self::assertCount(1, $head->querySelectorAll('script'), $name);
            self::assertSame('assets/theme.js', $script->getAttribute('src'), $name);
            self::assertFalse($script->hasAttribute('defer') || $script->hasAttribute('async'), $name.': a deferred script paints the wrong theme first');
            self::assertSame($script, $this->element($head, 'script, link[rel="stylesheet"]'), $name);
            self::assertCount(0, $page->querySelectorAll('body script'), $name);
        }
    }

    public function testEveryTeamCardStartsItsTextAtTheTopAndNoCardSpansBothColumns(): void
    {
        $css = (string) $this->element($this->page('team.html'), 'style')->textContent;

        self::assertMatchesRegularExpression('/\.member \{[^}]*align-content: start;/', $css);
        self::assertStringNotContainsString('grid-column: 1 / -1', $css);
        self::assertCount(0, $this->page('team.html')->querySelectorAll('.member.lead'));
    }

    /** @param array<string, string> $links */
    #[DataProvider('topBars')]
    public function testEachPageKeepsItsPageLinksInTheTopBarAtEveryWidth(string $name, array $links): void
    {
        $nav = $this->element($this->page($name), 'header.top nav');

        foreach ($links as $label => $href) {
            $link = $this->element($nav, 'a[href="'.$href.'"]');
            self::assertSame($label, trim((string) $link->textContent), $name);
            self::assertFalse($link->hasAttribute('class'), $name.': '.$label.' carries a class a phone rule could hide');
        }
        self::assertNotNull($nav->querySelector('button.theme'), $name);
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function topBars(): iterable
    {
        $github = 'https://github.com/shinyredapples/intakt';

        yield 'home' => ['index.html', ['Team' => 'team.html', 'Journey' => 'journey/', 'GitHub' => $github]];
        yield 'team' => ['team.html', ['Home' => './', 'Journey' => 'journey/', 'GitHub' => $github]];
    }

    // D5 of #5188: at 390 px the logo, three links and the theme button are wider than the bar, so the bar wraps instead of hiding links.
    public function testTheSharedTopBarWrapsOnPhonesInsteadOfHidingALink(): void
    {
        $css = (string) file_get_contents(self::PAGES.'/assets/site.css');

        self::assertMatchesRegularExpression('/\.bar \.top \{[^}]*flex-wrap: wrap;/', $css);
        self::assertMatchesRegularExpression('/\.bar nav \{[^}]*flex-wrap: wrap;/', $css);
        self::assertDoesNotMatchRegularExpression('/\.bar nav[^{]*\{[^}]*display: none/', $css);
        self::assertStringNotContainsString('.opt', $css);
    }

    /** @return array<string, string> */
    private function planSectionsByHeading(): array
    {
        $sections = [];
        $parts = preg_split('/^## /m', (string) file_get_contents(__DIR__.'/../../docs/plan.md'));
        self::assertIsArray($parts);
        foreach ($parts as $section) {
            [$heading, $body] = explode("\n", $section, 2) + [1 => ''];
            $sections[trim($heading)] = $body;
        }

        return $sections;
    }

    private function page(string $name): HTMLDocument
    {
        return HTMLDocument::createFromFile(self::PAGES.'/'.$name);
    }

    private function element(HTMLDocument|Element $scope, string $selector): Element
    {
        $element = $scope->querySelector($selector);
        self::assertNotNull($element, $selector);

        return $element;
    }
}
