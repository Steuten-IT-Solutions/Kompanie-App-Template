<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\DriveClient;
use KompanieApp\Core\Domain\EventAttachmentService;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Tests\Support\DriveMock;
use KompanieApp\Core\Tests\Support\FakeHttpClient;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\MemorySettings;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Anhänge an Terminen aus Google Kalender (EventAttachmentService, Plan „Dokumente an Terminen“). */
final class EventAttachmentTest extends TestCase
{
    private DriveMock $google;
    private FakeUsers $users;

    /** Termin mit PDF, Google-Dokument und Anhang eines fremden Dienstes; zweiter Termin mit eigenem PDF. */
    private function app(bool $connection = true): App
    {
        $this->google = new DriveMock();
        $this->google->calendarItems = [
            ['id' => 'g1', 'summary' => 'Versammlung', 'start' => ['dateTime' => '2030-05-01T19:00:00Z'], 'end' => ['dateTime' => '2030-05-01T21:00:00Z'], 'attachments' => [
                ['fileId' => 'pdf1', 'title' => 'Tagesordnung.pdf', 'mimeType' => 'application/pdf', 'fileUrl' => 'https://drive.google.com/open?id=pdf1'],
                ['fileId' => 'doc1', 'title' => 'Protokoll', 'mimeType' => 'application/vnd.google-apps.document', 'fileUrl' => 'https://docs.google.com/document/d/doc1'],
                ['title' => 'Fremd', 'mimeType' => 'text/html', 'fileUrl' => 'https://example.org/x'],
                ['fileId' => 'form1', 'title' => 'Umfrage', 'mimeType' => 'application/vnd.google-apps.form', 'fileUrl' => 'https://docs.google.com/forms/d/form1'],
                ['fileId' => '../böse', 'title' => 'Kaputt'],
            ]],
            ['id' => 'g2', 'summary' => 'Fest', 'start' => ['date' => '2030-05-04'], 'end' => ['date' => '2030-05-05'], 'attachments' => [
                ['fileId' => 'pdf2', 'title' => 'Plan.pdf', 'mimeType' => 'application/pdf', 'fileUrl' => 'https://drive.google.com/open?id=pdf2'],
            ]],
            ['id' => 'g3', 'summary' => 'Ohne', 'start' => ['date' => '2030-05-06'], 'end' => ['date' => '2030-05-07']],
        ];
        $this->google->contents = ['pdf1' => '%PDF-1.4 Tagesordnung', 'pdf2' => '%PDF-1.4 Plan'];
        $this->google->fileInfo = ['doc1' => ['mimeType' => 'application/vnd.google-apps.document'], 'form1' => ['mimeType' => 'application/vnd.google-apps.form']];
        $settings = $connection
            ? new MemorySettings(['calendar_ids' => 'a@group.calendar.google.com'])
            : new MemorySettings(['calendar_ids' => 'a@group.calendar.google.com', 'google_api_key' => 'KEY']);
        $this->users = new FakeUsers();
        $http = $connection ? $this->google->http() : new FakeHttpClient(fn (): array => ['status' => 200, 'body' => (string) json_encode(['items' => $this->google->calendarItems])]);
        $app = TestApp::create(TestApp::connection(), $this->users, [], $http, null, $settings);
        if ($connection) {
            $app->drive()->saveOAuth(['client_id' => 'CID', 'client_secret' => 'SECRET', 'refresh_token' => 'REFRESH1', 'email' => 'kompanie@example.org', 'scope' => DriveClient::SCOPE . ' ' . DriveClient::CALENDAR_SCOPE]);
        }
        return $app;
    }

    /** @return array<string, array<string, mixed>> Titel => Termin aus GET /calendar */
    private function calendar(App $app): array
    {
        $res = $app->api()->handle(new Request('GET', '/calendar'));
        $this->assertSame(200, $res->status);
        return array_column($res->data, null, 'title');
    }

    /** @param array{status: int, headers: array<string, string>, write?: \Closure} $res */
    private static function body(array $res): string
    {
        $out = fopen('php://memory', 'w+b');
        self::assertIsResource($out);
        ($res['write'] ?? throw new \LogicException('kein Inhalt'))($out);
        rewind($out);
        return (string) stream_get_contents($out);
    }

    public function testCalendarShowsAttachmentsWithAppAddress(): void
    {
        $app = $this->app();
        $this->users->current = $this->users->add('m', Roles::MEMBER);
        $events = $this->calendar($app);
        $id = $events['Versammlung']['id'];
        $this->assertSame([
            ['title' => 'Tagesordnung.pdf', 'mime' => 'application/pdf', 'url' => 'https://example.org/app/terminanhang/' . $id . '/pdf1', 'drive_url' => 'https://drive.google.com/open?id=pdf1'],
            ['title' => 'Protokoll', 'mime' => 'application/pdf', 'url' => 'https://example.org/app/terminanhang/' . $id . '/doc1', 'drive_url' => 'https://docs.google.com/document/d/doc1'],
            ['title' => 'Fremd', 'mime' => 'text/html', 'url' => null, 'drive_url' => 'https://example.org/x'],
            ['title' => 'Umfrage', 'mime' => 'application/vnd.google-apps.form', 'url' => null, 'drive_url' => 'https://docs.google.com/forms/d/form1'],
        ], $events['Versammlung']['attachments'], 'Google-Dokument als PDF über die App, fremder Dienst nur über Google, ungültige Kennung ohne Adresse fällt weg');
        $this->assertArrayNotHasKey('attachments', $events['Ohne']);
        $this->assertArrayNotHasKey('file_id', $events['Fest']['attachments'][0], 'die Kennung in Drive geht nicht an die App');
    }

    public function testDeliveryOnlyForAttachedFilesAndPeopleWithCalendar(): void
    {
        $app = $this->app();
        $this->users->current = $this->users->add('m', Roles::MEMBER);
        $member = $app->authContext->currentUser();
        $events = $this->calendar($app);
        $id = $events['Versammlung']['id'];
        $service = $app->eventAttachments();

        $res = $service->forDelivery($member, $id, 'pdf1');
        $this->assertSame(200, $res['status']);
        $this->assertSame('application/pdf', $res['headers']['Content-Type']);
        $this->assertStringContainsString('filename*=UTF-8\'\'Tagesordnung.pdf', $res['headers']['Content-Disposition']);
        $this->assertSame('sandbox; default-src \'none\'', $res['headers']['Content-Security-Policy']);
        $this->assertSame('%PDF-1.4 Tagesordnung', self::body($res));

        $this->assertSame(404, $service->forDelivery($member, $id, 'pdf2')['status'], 'Datei eines anderen Termins nicht über diesen');
        $this->assertSame(404, $service->forDelivery($member, $id, 'irgendwas')['status'], 'keine beliebige Datei aus dem Drive');
        $this->assertSame(200, $service->forDelivery($member, $events['Fest']['id'], 'pdf2')['status']);
        $this->assertSame(401, $service->forDelivery(null, $id, 'pdf1')['status']);
        $this->users->current = $this->users->add('g', Roles::GUEST);
        $this->assertSame(403, $service->forDelivery($app->authContext->currentUser(), $id, 'pdf1')['status'], 'ohne internen Kalender');
    }

    public function testLargeUnreadableAndUnreachableFiles(): void
    {
        $app = $this->app();
        $this->users->current = $this->users->add('m', Roles::MEMBER);
        $member = $app->authContext->currentUser();
        $id = $this->calendar($app)['Versammlung']['id'];
        $service = $app->eventAttachments();

        $this->google->fileInfo['pdf1'] = ['size' => (string) (EventAttachmentService::MAX_BYTES + 1), 'mimeType' => 'application/pdf'];
        $this->assertSame(413, $service->forDelivery($member, $id, 'pdf1')['status']);
        $this->assertSame(0, $this->google->downloads, 'zu große Dateien nicht erst herunterladen');

        unset($this->google->fileInfo['pdf1'], $this->google->contents['pdf1']);
        $this->assertSame(404, $service->forDelivery($member, $id, 'pdf1')['status'], 'für das verbundene Konto nicht lesbar');

        $this->google->contents['pdf1'] = '%PDF-1.4';
        $this->google->downloadFails = true;
        $this->assertSame(502, $service->forDelivery($member, $id, 'pdf1')['status']);
    }

    public function testWithApiKeyOnlyTheGoogleLink(): void
    {
        $app = $this->app(false);
        $this->users->current = $this->users->add('m', Roles::MEMBER);
        $member = $app->authContext->currentUser();
        $this->assertSame('google', $app->calendar()->source());
        $events = $this->calendar($app);
        $this->assertNull($events['Versammlung']['attachments'][0]['url']);
        $this->assertSame('https://drive.google.com/open?id=pdf1', $events['Versammlung']['attachments'][0]['drive_url']);
        $this->assertSame(404, $app->eventAttachments()->forDelivery($member, $events['Versammlung']['id'], 'pdf1')['status']);
    }

    public function testGoogleDocsAreExportedAsPdf(): void
    {
        $app = $this->app();
        $this->users->current = $this->users->add('m', Roles::MEMBER);
        $member = $app->authContext->currentUser();
        $id = $this->calendar($app)['Versammlung']['id'];
        $service = $app->eventAttachments();

        $res = $service->forDelivery($member, $id, 'doc1');
        $this->assertSame(200, $res['status']);
        $this->assertSame('application/pdf', $res['headers']['Content-Type']);
        $this->assertStringContainsString("filename*=UTF-8''Protokoll.pdf", $res['headers']['Content-Disposition'], 'mit Endung .pdf');
        $this->assertSame('%PDF-1.4 Export doc1', self::body($res));
        $this->assertSame(['doc1'], $this->google->exports);
        $this->assertSame(0, $this->google->downloads, 'exportiert, nicht heruntergeladen');

        $this->assertSame(404, $service->forDelivery($member, $id, 'form1')['status'], 'Formulare lassen sich nicht als PDF exportieren');
        $this->google->exportTooLarge = ['doc1'];
        $this->assertSame(413, $service->forDelivery($member, $id, 'doc1')['status'], 'Google exportiert höchstens 10 MB');
    }
}
