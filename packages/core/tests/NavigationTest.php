<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Einrichtbare Navigation (Issue #277): speichern, prüfen, zurücksetzen, für alle in /config. */
final class NavigationTest extends TestCase
{
    private FakeUsers $users;
    private App $app;
    private int $admin;
    private int $member;

    protected function setUp(): void
    {
        $this->users = new FakeUsers();
        $this->app = TestApp::create(TestApp::connection(), $this->users);
        $this->admin = $this->users->add('admin', Roles::ADMIN);
        $this->member = $this->users->add('mitglied', Roles::MEMBER);
        $this->users->current = $this->admin;
    }

    private function call(string $method, string $path, array $body = []): Response
    {
        return $this->app->api()->handle(new Request($method, $path, [], $body));
    }

    private function save(mixed $navigation): Response
    {
        return $this->call('PUT', '/admin/navigation', ['navigation' => $navigation]);
    }

    public function testOtherNamesApplyEverywhere(): void
    {
        $res = $this->call('PUT', '/admin/navigation', ['navigation' => null, 'names' => [
            'punkte' => ['label' => ' Taler ', 'icon' => 'stern'], 'strafen' => ['label' => 'Kasse'], 'dienstgrad' => ['label' => 'Rang'], 'listen' => ['label' => 'Tabellen'],
        ]]);
        $this->assertSame(200, $res->status);
        $this->assertSame(['label' => 'Taler'], $res->data['names']['punkte'], 'nur ein Name, kein Symbol');
        $config = $this->app->config;
        $this->assertSame(['Taler', 'Talerkatalog', 'Kasse', 'Tabellen', 'Rang', 'Dienstgrade'], [
            $config->sectionLabel('points'), $config->sectionLabel('catalog'), $config->sectionLabel('penalties'), $config->sectionLabel('lists'),
            $config->rankLabel(), $config->sectionLabel('ranks'),
        ]);
        $this->assertSame('Dienstgrad', $config->configuredRankLabel());
        $this->assertEquals(['points' => 'Taler', 'penalties' => 'Kasse', 'rank' => 'Rang', 'lists' => 'Tabellen'], $this->call('GET', '/config')->data['section_labels']);

        $this->assertSame(400, $this->call('PUT', '/admin/navigation', ['navigation' => null, 'names' => ['kasse' => ['label' => 'x']]])->status);
        $this->assertSame(400, $this->call('PUT', '/admin/navigation', ['navigation' => ['items' => ['punkte'], 'hidden' => []]])->status, 'kein Punkt der Leiste');
    }

    public function testNameInTheBarWinsForOffices(): void
    {
        $names = ['mitglieder' => ['label' => 'Vorstand'], 'aemter' => ['label' => 'Posten']];
        $this->assertSame(200, $this->call('PUT', '/admin/navigation', ['navigation' => null, 'names' => $names])->status);
        $nav = $this->app->navigation();
        $this->assertEquals(['directory' => 'Vorstand', 'offices' => 'Posten'], $nav->sectionOverrides(true, true));
        $this->assertEquals(['offices' => 'Vorstand'], $nav->sectionOverrides(false, true));
        $this->call('PUT', '/admin/navigation', ['navigation' => null, 'names' => array_reverse($names)]);
        $this->assertEquals(['offices' => 'Vorstand'], $nav->sectionOverrides(false, true));
    }

    public function testDefaultIsNull(): void
    {
        $this->assertNull($this->call('GET', '/config')->data['navigation'], 'ohne Einstellung die Standardnavigation');
        $res = $this->call('GET', '/admin/navigation');
        $this->assertSame(200, $res->status);
        $this->assertNull($res->data['navigation']);
        $this->assertContains('termine', $res->data['targets']);
        $this->assertArrayNotHasKey('max_main', $res->data, 'keine Grenze für Hauptpunkte (Issue #362)');
        $this->assertEquals(new \stdClass(), $res->data['names'], 'leer als Objekt');
        $this->assertEquals(new \stdClass(), $res->data['start']);
        $this->assertTrue($res->data['show_labels']);
        $this->assertEquals(new \stdClass(), $this->call('GET', '/config')->data['section_labels']);
    }

    public function testSaveAndResetVisibleForEveryone(): void
    {
        $nav = [
            'items' => ['termine', ['label' => '  Über <b>uns</b> ', 'icon' => 'stern', 'items' => ['mitglieder', 'dokumente']], 'galerie'],
            'hidden' => ['punktekatalog'],
        ];
        $res = $this->save($nav);
        $this->assertSame(200, $res->status, (string) json_encode($res->data));
        $expected = ['items' => ['termine', ['label' => 'Über uns', 'icon' => 'stern', 'items' => ['mitglieder', 'dokumente']], 'galerie'], 'hidden' => ['punktekatalog']];
        $this->assertSame($expected, $res->data['navigation'], 'Name als Klartext');

        foreach ([$this->member, null] as $who) {
            $this->users->current = $who;
            $this->assertSame($expected, $this->call('GET', '/config')->data['navigation'], 'auch für Mitglieder und Gäste');
        }

        $this->users->current = $this->admin;
        $this->assertNull($this->save(null)->data['navigation'], 'null stellt die Standardnavigation wieder her');
        $this->assertNull($this->call('GET', '/config')->data['navigation']);
    }

    public function testOnlyAdmins(): void
    {
        $this->users->current = $this->member;
        $this->assertSame(403, $this->call('GET', '/admin/navigation')->status);
        $this->assertSame(403, $this->save(['items' => ['termine']])->status);
        $this->users->current = null;
        $this->assertSame(401, $this->save(['items' => ['termine']])->status);
    }

    public function testRejectsInvalid(): void
    {
        $menu = static fn (array $items, string $label = 'Mehr', string $icon = 'ordner'): array => ['label' => $label, 'icon' => $icon, 'items' => $items];
        $cases = [
            'ohne Angabe' => null,
            'keine Liste' => ['items' => 'termine'],
            'unbekannter Bereich' => ['items' => ['verwaltung']],
            'doppelt' => ['items' => ['termine', $menu(['termine'])]],
            'doppelt mit ausgeblendet' => ['items' => ['news'], 'hidden' => ['news']],
            'Untermenü ohne Namen' => ['items' => [$menu(['termine'], ' ')]],
            'Name zu lang' => ['items' => [$menu(['termine'], str_repeat('x', 25))]],
            'leeres Untermenü' => ['items' => [$menu([])]],
            'verschachtelt' => ['items' => [$menu([$menu(['termine'])])]],
            'unbekanntes Symbol' => ['items' => [$menu(['termine'], 'Mehr', 'x')]],
        ];
        foreach ($cases as $name => $nav) {
            $res = $name === 'ohne Angabe' ? $this->call('PUT', '/admin/navigation') : $this->save($nav);
            $this->assertSame(400, $res->status, $name);
        }
        $this->assertNull($this->call('GET', '/config')->data['navigation'], 'nichts gespeichert');
    }

    public function testUnknownStoredTargetsAreDropped(): void
    {
        // z. B. nach dem Zurückrollen auf eine Version, die einen neueren Bereich nicht kennt
        $this->app->settings->set('navigation', ['items' => ['termine', 'spaeter', ['label' => 'Mehr', 'icon' => '?', 'items' => ['spaeter', 'news']]], 'hidden' => ['spaeter']]);
        $this->assertSame(
            ['items' => ['termine', ['label' => 'Mehr', 'icon' => 'ordner', 'items' => ['news']]], 'hidden' => []],
            $this->call('GET', '/config')->data['navigation'],
        );
    }

    public function testAnyNumberOfMainItems(): void
    {
        $all = ['termine', 'news', 'galerie', 'kompanien', 'sponsoren', 'mitglieder', 'dokumente', 'brett', 'dienstgrade', 'punktekatalog'];
        $res = $this->save(['items' => $all]);
        $this->assertSame(200, $res->status, 'zehn Hauptpunkte gehen (Issue #362)');
        $this->assertSame($all, $res->data['navigation']['items']);
    }

    public function testNamesIconsStartAndLabels(): void
    {
        $res = $this->call('PUT', '/admin/navigation', [
            'navigation' => null,
            'names' => [
                'galerie' => ['label' => '  Fotos ', 'icon' => 'kamera'],
                'termine' => ['label' => 'Kalender'],
                'punktekatalog' => ['label' => 'Ordensliste'],
                'intern' => ['label' => 'Vorstand', 'icon' => 'fahne'],
                'news' => ['label' => '', 'icon' => ''],
            ],
            'start' => ['guest' => 'galerie', 'member' => 'meins'],
            'show_labels' => false,
        ]);
        $this->assertSame(200, $res->status, (string) json_encode($res->data));
        $this->assertSame(
            ['galerie' => ['label' => 'Fotos', 'icon' => 'kamera'], 'termine' => ['label' => 'Kalender'], 'punktekatalog' => ['label' => 'Ordensliste'], 'intern' => ['label' => 'Vorstand', 'icon' => 'fahne']],
            $res->data['names'],
            'leere Angaben fallen weg',
        );
        $this->assertSame(['guest' => 'galerie', 'member' => 'meins'], $res->data['start']);
        $this->assertFalse($res->data['show_labels']);

        // Der Name gilt überall, wo der Kern den Bereich nennt (KompanieConfig::sectionLabel).
        $this->assertSame('Fotos', $this->app->config->sectionLabel('gallery'));
        $this->assertSame('Kalender', $this->app->config->sectionLabel('events', 'Termine'));
        $this->assertSame('Ordensliste', $this->app->config->sectionLabel('catalog'));
        $this->assertSame('Vorstand', $this->app->config->sectionLabel('intern'));
        $this->assertSame('News', $this->app->config->sectionLabel('news'), 'ohne eigenen Namen der Standard');

        foreach ([$this->member, null] as $who) {
            $this->users->current = $who;
            $config = $this->call('GET', '/config')->data;
            $this->assertSame('Fotos', $config['section_labels']['gallery'] ?? null);
            $this->assertSame('Ordensliste', $config['section_labels']['catalog'] ?? null);
            $this->assertSame('kamera', $config['navigation_names']['galerie']['icon'] ?? null);
            $this->assertSame(['guest' => 'galerie', 'member' => 'meins'], $config['navigation_start']);
            $this->assertFalse($config['navigation_labels']);
        }

        // Standardnavigation wiederherstellen setzt alles zurück (so schickt es die App).
        $this->users->current = $this->admin;
        $res = $this->call('PUT', '/admin/navigation', ['navigation' => null, 'names' => [], 'start' => [], 'show_labels' => true]);
        $this->assertEquals(new \stdClass(), $res->data['names']);
        $this->assertEquals(new \stdClass(), $res->data['start']);
        $this->assertTrue($res->data['show_labels']);
        $this->assertSame('Galerie', $this->app->config->sectionLabel('gallery'));
        $this->assertSame('Punktekatalog', $this->app->config->sectionLabel('catalog'));
    }

    public function testMembersNameFollowsTheShownSection(): void
    {
        $this->call('PUT', '/admin/navigation', ['navigation' => null, 'names' => ['mitglieder' => ['label' => 'Unsere Leute']]]);
        $this->assertSame(['directory' => 'Unsere Leute'], $this->app->navigation()->sectionOverrides(true, true));
        $this->assertSame(['offices' => 'Unsere Leute'], $this->app->navigation()->sectionOverrides(false, true), 'nur Ämter: der Tab heißt wie die Ämter');
    }

    public function testRejectsInvalidNamesAndStart(): void
    {
        $cases = [
            'Name zu lang' => ['names' => ['galerie' => ['label' => str_repeat('x', 25)]]],
            'unbekannter Bereich' => ['names' => ['verwaltung' => ['label' => 'X']]],
            'unbekanntes Symbol' => ['names' => ['galerie' => ['icon' => 'unbekannt']]],
            'Namen als Liste' => ['names' => [['label' => 'X']]],
            'Startseite unbekannt' => ['start' => ['member' => 'verwaltung']],
            'Meins für Gäste' => ['start' => ['guest' => 'meins']],
            'Startseite ausgeblendet' => ['navigation' => ['items' => ['termine'], 'hidden' => ['news']], 'start' => ['guest' => 'news']],
            'Untermenü fehlt' => ['navigation' => ['items' => ['termine']], 'start' => ['guest' => 'menue/1']],
            'Intern mit eigener Navigation' => ['navigation' => ['items' => ['termine']], 'start' => ['guest' => 'intern']],
            'Schalter kein Wahrheitswert' => ['show_labels' => 'nein'],
        ];
        foreach ($cases as $name => $body) {
            $res = $this->call('PUT', '/admin/navigation', $body + ['navigation' => null]);
            $this->assertSame(400, $res->status, $name);
        }
        $this->assertSame([], $this->app->navigation()->names(), 'nichts gespeichert');

        $ok = $this->call('PUT', '/admin/navigation', [
            'navigation' => ['items' => ['termine', ['label' => 'Mehr', 'icon' => 'ordner', 'items' => ['news']]]],
            'start' => ['guest' => 'menue/1', 'member' => 'news'],
        ]);
        $this->assertSame(200, $ok->status, 'Untermenü und Bereich darin gehen');
    }

    public function testDeletedPageLosesNameAndStart(): void
    {
        $this->app->settings->set('navigation_names', ['seiten/7' => ['label' => 'Anfahrt'], 'galerie' => ['label' => 'Fotos']]);
        $this->app->settings->set('navigation_start', ['guest' => 'seiten/7', 'member' => 'galerie']);
        $this->app->navigation()->removeTarget('seiten/7');
        $this->assertSame(['galerie' => ['label' => 'Fotos']], $this->app->navigation()->names());
        $this->assertSame(['member' => 'galerie'], $this->app->navigation()->start());
    }
    public function testGuestNavigationIsSeparate(): void
    {
        $this->assertNull($this->call('GET', '/config')->data['navigation_guest'], 'ohne Einstellung wie Angemeldete');
        $this->assertNull($this->call('GET', '/admin/navigation')->data['guest_navigation']);

        // Unabhängig: Angemeldete behalten die Standardnavigation, Gäste bekommen eine eigene Leiste.
        $guest = ['items' => ['termine', 'mitglieder', 'galerie'], 'hidden' => ['brett']];
        $res = $this->call('PUT', '/admin/navigation', ['navigation' => null, 'guest_navigation' => $guest, 'start' => ['guest' => 'mitglieder']]);
        $this->assertSame(200, $res->status, (string) json_encode($res->data));
        $this->assertNull($res->data['navigation']);
        $this->assertSame($guest, $res->data['guest_navigation']);
        foreach ([$this->member, null] as $who) {
            $this->users->current = $who;
            $config = $this->call('GET', '/config')->data;
            $this->assertSame($guest, $config['navigation_guest'], 'für alle in /config, die App wählt die Leiste');
            $this->assertNull($config['navigation']);
        }

        // Ohne Angabe bleibt die Leiste der Gäste, wie sie ist.
        $this->users->current = $this->admin;
        $res = $this->save(['items' => ['news']]);
        $this->assertSame($guest, $res->data['guest_navigation']);

        // Die Startseite der Gäste prüft ihre eigene Leiste, die der Angemeldeten deren.
        $bad = [
            'ausgeblendet bei Gästen' => ['start' => ['guest' => 'brett']],
            'Intern bei eigener Leiste der Gäste' => ['start' => ['guest' => 'intern']],
            'Untermenü fehlt bei Gästen' => ['start' => ['guest' => 'menue/1']],
            'ungültige Leiste der Gäste' => ['guest_navigation' => ['items' => ['verwaltung']]],
        ];
        foreach ($bad as $name => $body) {
            $this->assertSame(400, $this->call('PUT', '/admin/navigation', $body + ['navigation' => null])->status, $name);
        }
        $this->assertSame($guest, $this->app->navigation()->guest(), 'nichts gespeichert');
        $this->assertSame(['guest' => 'mitglieder'], $this->app->navigation()->start());
        $ok = $this->call('PUT', '/admin/navigation', ['navigation' => null, 'start' => ['guest' => 'galerie', 'member' => 'intern']]);
        $this->assertSame(200, $ok->status, 'Intern geht für Angemeldete mit Standardnavigation');

        // null: wieder dieselbe Leiste wie für Angemeldete
        $res = $this->call('PUT', '/admin/navigation', ['navigation' => null, 'guest_navigation' => null, 'start' => ['guest' => 'intern']]);
        $this->assertSame(200, $res->status, 'Intern auch für Gäste, wenn für alle die Standardnavigation gilt');
        $this->assertNull($res->data['guest_navigation']);
        $this->assertNull($this->app->settings->get('navigation_guest'));
    }

    public function testDeletedPageLeavesBothNavigations(): void
    {
        $this->app->settings->set('navigation', ['items' => ['termine', 'seiten/7'], 'hidden' => []]);
        $this->app->settings->set('navigation_guest', ['items' => ['seiten/7', ['label' => 'Mehr', 'icon' => 'ordner', 'items' => ['seiten/7']]], 'hidden' => ['news']]);
        $this->app->navigation()->removeTarget('seiten/7');
        $this->assertSame(['items' => ['termine'], 'hidden' => []], $this->app->navigation()->get());
        $this->assertSame(['items' => [], 'hidden' => ['news']], $this->app->navigation()->guest(), 'leeres Untermenü fällt mit weg');
    }

    public function testInternAndAdminOrder(): void
    {
        $res = $this->call('GET', '/admin/navigation');
        $this->assertSame([], $res->data['intern_order'], 'ohne Einstellung die Standardreihenfolge');
        $this->assertEquals(new \stdClass(), $res->data['admin_order']);
        $this->assertEquals(new \stdClass(), $this->call('GET', '/config')->data['admin_order']);

        $res = $this->call('PUT', '/admin/navigation', [
            'navigation' => null,
            'intern_order' => ['brett', 'mitglieder', 'seiten/3'],
            'admin_order' => ['start' => ['einstellungen', 'mitglieder', 'einrichtungen'], 'setup' => ['seiten', 'katalog']],
        ]);
        $this->assertSame(200, $res->status);
        $this->assertNull($res->data['navigation'], 'die Standardnavigation bleibt');
        $this->assertSame(['brett', 'mitglieder', 'seiten/3'], $res->data['intern_order']);
        $this->users->current = $this->member;
        $config = $this->call('GET', '/config')->data;
        $this->assertSame(['brett', 'mitglieder', 'seiten/3'], $config['navigation_intern_order'], 'für alle in /config');
        $this->assertSame(['start' => ['einstellungen', 'mitglieder', 'einrichtungen'], 'setup' => ['seiten', 'katalog']], $config['admin_order']);
        $this->users->current = $this->admin;

        // Ohne die Schlüssel bleibt alles, wie es ist.
        $this->assertSame(200, $this->save(null)->status);
        $this->assertSame(['brett', 'mitglieder', 'seiten/3'], $this->app->navigation()->internOrder());

        // Gelöschte Seite fällt auch aus der Reihenfolge von „Intern“.
        $this->app->navigation()->removeTarget('seiten/3');
        $this->assertSame(['brett', 'mitglieder'], $this->app->navigation()->internOrder());

        // Zurücksetzen
        $res = $this->call('PUT', '/admin/navigation', ['navigation' => null, 'intern_order' => null, 'admin_order' => ['setup' => []]]);
        $this->assertSame(200, $res->status);
        $this->assertSame([], $this->app->navigation()->internOrder());
        $this->assertSame([], $this->app->navigation()->adminOrder());
        $this->assertNull($this->app->settings->get('admin_order'), 'nichts mehr gespeichert');
    }

    public function testRejectsInvalidOrder(): void
    {
        $cases = [
            'Intern unbekannt' => ['intern_order' => ['verwaltung']],
            'Intern doppelt' => ['intern_order' => ['brett', 'brett']],
            'Intern als Objekt' => ['intern_order' => ['a' => 'brett']],
            'Verwaltung als Liste' => ['admin_order' => ['mitglieder']],
            'Verwaltung Gruppe unbekannt' => ['admin_order' => ['mehr' => ['mitglieder']]],
            'Kachel der anderen Gruppe' => ['admin_order' => ['start' => ['katalog']]],
            'Kachel doppelt' => ['admin_order' => ['setup' => ['seiten', 'seiten']]],
            'Kachel kein Text' => ['admin_order' => ['start' => [1]]],
        ];
        foreach ($cases as $name => $body) {
            $this->assertSame(400, $this->call('PUT', '/admin/navigation', $body + ['navigation' => null])->status, $name);
        }
        $this->assertSame([], $this->app->navigation()->internOrder(), 'nichts gespeichert');
        $this->assertSame([], $this->app->navigation()->adminOrder());
    }

    public function testStoredOrderDropsUnknownTiles(): void
    {
        $this->app->settings->set('admin_order', ['start' => ['alt', 'mail', 'mail'], 'setup' => 'kaputt']);
        $this->app->settings->set('navigation_intern_order', ['brett', 'weg', 'brett']);
        $this->assertSame(['start' => ['mail']], $this->app->navigation()->adminOrder());
        $this->assertSame(['brett'], $this->app->navigation()->internOrder());
    }
}
