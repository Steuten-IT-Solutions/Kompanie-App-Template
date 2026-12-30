<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Http\Response;
use KompanieApp\Core\Mail\MailResult;
use KompanieApp\Core\Tests\Support\FakeMailer;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\FakeWebsiteHost;
use KompanieApp\Core\Tests\Support\FixedClock;
use KompanieApp\Core\Tests\Support\TestApp;
use KompanieApp\Core\Website\SiteAreas;
use PHPUnit\Framework\TestCase;

/** Contact form of the website (ContactForm): messages go by mail to the address from the administration. */
final class ContactFormTest extends TestCase
{
    private const URL = 'https://example.org/?page=kontakt';
    private FakeMailer $mailer;
    private FixedClock $clock;
    private App $app;
    private int $home;

    protected function setUp(): void
    {
        $users = new FakeUsers();
        $this->mailer = new FakeMailer();
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-28 12:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->app = TestApp::create(TestApp::connection(), $users, ['name' => 'Testkompanie'], clock: $this->clock, mailer: $this->mailer, websiteHost: new FakeWebsiteHost());
        $users->current = $users->add('admin', Roles::ADMIN);
        $this->app->settingsService()->update(['legal_imprint_url' => 'https://example.org/impressum', 'legal_privacy_url' => 'https://example.org/datenschutz']);
        $this->home = (int) ((array) $this->patch('/pages', ['title' => 'Willkommen', 'audience' => 'public', 'body' => '<p>Hallo</p>'], 'POST')->data)['id'];
    }

    private function patch(string $path, array $body, string $method = 'PATCH'): Response
    {
        return $this->app->api()->handle(new Request($method, $path, [], $body));
    }

    private function mail(): void
    {
        $this->assertSame(200, $this->patch('/admin/mail', ['from' => 'app@example.org', 'host' => 'smtp.example.org', 'port' => 587, 'secure' => 'starttls'])->status);
    }

    /** @return array<string, mixed> */
    private function contact(): array
    {
        $this->mail();
        $res = $this->patch('/admin/website', ['home_page_id' => $this->home, 'contact_email' => ' info@example.org ', 'pages' => [['id' => $this->home], ['id' => SiteAreas::CONTACT, 'menu' => true]]]);
        $this->assertSame(200, $res->status, json_encode($res->data) ?: '');
        return (array) $res->data;
    }

    /** @return array<string, string> filled in, with the token of the form, some seconds later */
    private function fields(array $more = [], int $seconds = 10): array
    {
        $html = $this->app->website()->render('kontakt')['html'];
        $this->assertSame(1, preg_match('/name="token" value="([^"]+)"/', $html, $m));
        $this->clock->at = $this->clock->at?->modify("+$seconds seconds");
        return $more + ['name' => 'Erika Muster', 'email' => 'erika@example.com', 'message' => "Guten Tag,\nwann ist das Fest?", 'website' => '', 'token' => $m[1]];
    }

    /** @return array{status: int, html: string, location: string|null} */
    private function send(array $fields, string $client = '192.0.2.1'): array
    {
        return $this->app->website()->render('kontakt', [], $fields, $client);
    }

    public function testNeedsMailAndAddress(): void
    {
        $page = ['pages' => [['id' => $this->home], ['id' => SiteAreas::CONTACT]]];
        $res = $this->patch('/admin/website', ['contact_email' => 'info@example.org'] + $page);
        $this->assertSame(400, $res->status);
        $this->assertStringContainsString('Mailversand', (string) ((array) $res->data)['message']);
        $this->mail();
        $this->assertSame(400, $this->patch('/admin/website', $page)->status, 'ohne Adresse');
        $this->assertSame(400, $this->patch('/admin/website', ['contact_email' => 'keine'] + $page)->status);

        $d = $this->contact();
        $this->assertSame(['email' => 'info@example.org', 'mail' => true], $d['contact']);
        $this->assertSame(['contact', 'kontakt', true, true], [$d['site_pages'][1]['kind'], $d['site_pages'][1]['slug'], $d['site_pages'][1]['public'], $d['site_pages'][1]['indexed']]);

        // Adresse entfernt: Die Seite bleibt in der Liste, fehlt aber auf der Webseite
        $d = (array) $this->patch('/admin/website', ['contact_email' => ''])->data;
        $this->assertFalse($d['site_pages'][1]['public']);
        $this->assertSame(404, $this->app->website()->render('kontakt')['status']);
        $this->assertStringNotContainsString('page=kontakt', $this->app->website()->render()['html']);
    }

    public function testSends(): void
    {
        $this->contact();
        $this->assertStringContainsString('href="' . self::URL . '"', $this->app->website()->render()['html'], 'im Menü');
        $html = $this->app->website()->render('kontakt')['html'];
        $this->assertStringContainsString('<h1 class="site-title">Kontakt</h1><form class="site-form" method="post">', $html);
        $this->assertStringContainsString('<a href="https://example.org/datenschutz">Datenschutzerklärung</a>', $html);
        $this->assertStringNotContainsString('info@example.org', $html, 'Die Adresse des Vereins steht nicht auf der Seite');

        $res = $this->send($this->fields());
        $this->assertSame([303, self::URL . '&gesendet=1'], [$res['status'], $res['location']]);
        $this->assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0];
        $this->assertSame('info@example.org', $mail->to);
        $this->assertSame(['email' => 'erika@example.com', 'name' => 'Erika Muster'], $mail->replyTo);
        $this->assertSame('Nachricht über die Webseite von Erika Muster', $mail->subject);
        $this->assertStringContainsString("Guten Tag,\nwann ist das Fest?", $mail->text);
        $thanks = $this->app->website()->render('kontakt', ['gesendet' => '1'])['html'];
        $this->assertStringContainsString('deine Nachricht ist unterwegs', $thanks);
        $this->assertStringNotContainsString('<form', $thanks);
    }

    public function testErrorsKeepWhatWasEntered(): void
    {
        $this->contact();
        foreach ([['name' => ' '], ['email' => 'erika'], ['email' => ['x']], ['message' => ''], ['message' => str_repeat('a', 5001)], ['message' => 'http://a.example http://b.example www.c.example'], ['token' => 'x']] as $bad) {
            $res = $this->send($this->fields($bad));
            $this->assertSame(400, $res['status'], json_encode($bad) ?: '');
            $this->assertStringContainsString('role="alert"', $res['html']);
            $this->assertStringContainsString('noindex', $res['html']);
        }
        $res = $this->send($this->fields(['name' => '"><script>', 'email' => 'nein']));
        $this->assertStringContainsString('value="&quot;&gt;&lt;script&gt;"', $res['html']);
        $this->assertStringContainsString('wann ist das Fest?</textarea>', $res['html']);

        // Zu schnell: mit derselben Zeitmarke geht es gleich danach
        $fields = $this->fields([], 1);
        $res = $this->send($fields);
        $this->assertSame(429, $res['status']);
        $this->assertStringContainsString($fields['token'], $res['html']);
        $this->clock->at = $this->clock->at?->modify('+5 seconds');
        $this->mailer->results['info@example.org'] = [new MailResult(false, 'Verbindung')];
        $this->assertSame(503, $this->send($fields)['status']);
        $this->assertSame([], $this->mailer->sent);
        $this->assertSame(303, $this->send($fields)['status']);
    }

    public function testAgainstSpam(): void
    {
        $this->contact();
        $this->assertSame(303, $this->send($this->fields(['website' => 'https://spam.example']))['status'], 'wie bei Erfolg');
        $this->assertSame([], $this->mailer->sent);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(303, $this->send($this->fields())['status']);
        }
        $this->assertSame(429, $this->send($this->fields())['status']);
        $this->assertSame(303, $this->send($this->fields(), '198.51.100.7')['status'], 'andere Adresse');
        $this->assertCount(6, $this->mailer->sent);
    }

    public function testOtherAddressesTakeNothing(): void
    {
        $this->contact();
        foreach (['', 'kontakt/1', 'gibt-es-nicht'] as $path) {
            $this->assertSame(405, $this->app->website()->render($path, [], $this->fields())['status'], $path);
        }
        $this->app->features()->update(['website' => false]);
        $this->assertSame(405, $this->app->website()->render('kontakt', [], [])['status'], 'Bereich aus');
        $this->assertSame([], $this->mailer->sent);
    }
}
