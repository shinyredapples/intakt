<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

use Dom\Element;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

// Issue #4754: blog posts link the team page, so its file name stays team.html, and every role of the README's team line has one entry.
#[CoversNothing]
final class TeamPageTest extends TestCase
{
    private const string PAGES = __DIR__.'/../../docs/pages';
    private const array ROLES = ['The octopus conductor', 'Tech lead', 'Developer', 'Code reviewer', 'Judge', 'Security engineer', 'Designer', 'AI engineer', 'Maintainer', 'Technical writer'];
    private const array STATUSES = ['Works today', 'Joins with M7 Builder half', 'Joins with M8 Switch', 'Later'];

    public function testTheTeamPageListsEveryRoleInTheReadmeOrderWithASentenceAndAStatus(): void
    {
        $members = $this->page('team.html')->querySelectorAll('ol.team > li.member');

        self::assertCount(count(self::ROLES), $members);
        foreach ($members as $index => $member) {
            self::assertSame(self::ROLES[$index], trim((string) $this->element($member, 'h2')->textContent));
            self::assertNotSame('', trim((string) $this->element($member, 'p.does')->textContent), self::ROLES[$index]);
            self::assertContains(trim((string) $this->element($member, '.status')->textContent), self::STATUSES, self::ROLES[$index]);
        }
    }

    public function testTheReadmeNamesTheRolesInTheTeamPageOrder(): void
    {
        $readme = (string) file_get_contents(__DIR__.'/../../README.md');

        self::assertStringContainsString('The octopus conducts: '.implode(', ', array_slice(self::ROLES, 1, -1)).' and '.self::ROLES[count(self::ROLES) - 1].', in that order.', $readme);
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
