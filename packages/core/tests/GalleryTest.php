<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Domain\GalleryService;
use KompanieApp\Core\Http\FileCache;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\Storage\GalleryRepository;
use KompanieApp\Core\Storage\Sql\PdoConnection;
use KompanieApp\Core\Tests\Support\ChunkedHttpClient;
use KompanieApp\Core\Tests\Support\CountingPdo;
use KompanieApp\Core\Tests\Support\DriveMock;
use KompanieApp\Core\Tests\Support\FakeUsers;
use KompanieApp\Core\Tests\Support\TestApp;
use PHPUnit\Framework\TestCase;

/** Galerie mit simuliertem Google Drive. */
final class GalleryTest extends TestCase
{
    private string $dir;
    private DriveMock $drive;
    private FakeUsers $users;
    private App $app;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/kompanie-gallery-' . bin2hex(random_bytes(4));
        $this->drive = new DriveMock();
        $this->users = new FakeUsers();
        $this->app = TestApp::create(TestApp::connection(), $this->users, [], $this->drive->http(), $this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array<string, array<string, mixed>> Alben nach Titel */
    private function titles(bool $member): array
    {
        $out = [];
        foreach ($this->app->gallery()->overview($member) as $y) {
            foreach ($y['albums'] as $a) {
                $out[$a['title']] = $a;
            }
        }
        return $out;
    }

    public function testServiceAccountAndFolder(): void
    {
        $drive = $this->app->drive();
        try {
            $drive->saveServiceAccount('{"foo":1}');
            $this->fail('Ungültiges JSON wurde angenommen');
        } catch (\RuntimeException) {
        }
        $drive->saveServiceAccount($this->drive->serviceAccountJson());
        $this->assertSame('galerie@test.iam.gserviceaccount.com', $drive->clientEmail());
        $this->assertSame('abc_DEF-123', \KompanieApp\Core\Domain\DriveClient::parseFolderId('https://drive.google.com/drive/folders/abc_DEF-123?usp=sharing'));
        $this->assertSame('', \KompanieApp\Core\Domain\DriveClient::parseFolderId('kein link!'));
        $this->assertFalse($this->app->gallery()->isConfigured());
        $this->app->gallery()->setRoot('https://drive.google.com/drive/folders/ROOT');
        $this->assertTrue($this->app->gallery()->isConfigured());
    }

    public function testExistingOAuthConnectionIsUsedBeforeServiceAccount(): void
    {
        $drive = $this->app->drive();
        $drive->saveServiceAccount($this->drive->serviceAccountJson());
        $drive->saveOAuth(['client_id' => 'CID', 'client_secret' => 'SECRET', 'refresh_token' => 'REFRESH1', 'email' => 'galerie@example.org']);
        $this->assertSame('galerie@example.org', $drive->oauthEmail());
        $this->app->gallery()->setRoot('ROOT');
        $this->assertSame(5, $this->app->gallery()->sync()['photos']);
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'REFRESH1', 'client_id' => 'CID', 'client_secret' => 'SECRET'], $this->drive->refreshForm);
        $this->assertFalse($this->drive->jwtValid, 'Dienstkonto nicht genutzt');

        // Widerrufen: verständliche Meldung; nach dem Trennen übernimmt das Dienstkonto (eigener Zwischenspeicher).
        $this->drive->validRefreshToken = 'anderes';
        $drive->saveOAuth(['client_id' => 'CID', 'client_secret' => 'SECRET', 'refresh_token' => 'REFRESH2']);
        try {
            $drive->accessToken();
            $this->fail('Widerrufene Verbindung wurde angenommen');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('abgelaufen oder wurde widerrufen', $e->getMessage());
        }
        $settings = $this->app->settingsService()->update(['drive_oauth' => '']);
        $this->assertFalse($settings['gallery']['oauth_connected']);
        $this->assertSame('TOKEN123', $drive->accessToken());
        $this->assertTrue($this->drive->jwtValid);
        $this->assertTrue($this->app->gallery()->isConfigured());

        $drive->removeServiceAccount();
        $this->assertFalse($this->app->gallery()->isConfigured());
        try {
            $drive->saveOAuth(['client_id' => 'CID', 'refresh_token' => 'R']);
            $this->fail('Ohne client_secret angenommen');
        } catch (\RuntimeException) {
        }
    }

    public function testSyncVisibilityProcessingAndChanges(): void
    {
        $gallery = $this->app->gallery();
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');

        $stats = $gallery->sync();
        $this->assertTrue($this->drive->jwtValid, 'Token per signiertem JWT geholt');
        $this->assertSame(1, $this->drive->tokens);
        $this->assertTrue($this->drive->paged, 'Paging von files.list wird verfolgt');
        $this->assertSame(['albums' => 3, 'photos' => 5, 'new' => 5, 'pending' => 5], $stats, 'Lose Datei ignoriert');
        // Ordner einer Ebene gesammelt abfragen: Wurzel, Jahre, Alben, intern (+ zweite Seite) statt einer Anfrage je Ordner
        $this->assertLessThanOrEqual(5, count($this->drive->listQueries), json_encode($this->drive->listQueries));
        $this->assertGreaterThan(1, max(array_map('count', $this->drive->listQueries)), 'mehrere Ordner in einer Abfrage');

        $guest = $this->titles(false);
        $member = $this->titles(true);
        $this->assertArrayHasKey('Sommerfest', $guest);
        $this->assertArrayNotHasKey('Vereinsabend', $guest, 'Gäste sehen keine rein internen Alben');
        $this->assertSame(2, $guest['Sommerfest']['count']);
        $this->assertSame(3, $member['Sommerfest']['count']);
        $this->assertSame(1, $member['Sommerfest']['intern_count']);
        $this->assertArrayHasKey('Vereinsabend', $member);
        $years = $gallery->overview(false);
        $this->assertSame(['2026', '2025'], array_column($years, 'year'));

        $id = $guest['Sommerfest']['id'];
        $this->assertCount(2, $gallery->album($id, false)['photos']);
        $this->assertCount(3, $gallery->album($id, true)['photos']);
        $this->assertSame(['a.jpg', 'b.jpg'], array_slice(array_column($gallery->album($id, false)['photos'], 'name'), 0, 2), 'nach Aufnahmezeit sortiert');
        $this->assertNull($gallery->album($member['Vereinsabend']['id'], false));

        $this->assertSame(5, $gallery->processPending(60));
        $this->assertSame(0, $gallery->countPending());
        $this->assertSame(5, $this->drive->downloads);
        $album = $gallery->album($id, true);
        $public = $album['photos'][0];
        $intern = array_values(array_filter($album['photos'], static fn ($p) => $p['intern']))[0];
        $this->assertStringStartsWith('https://example.org/media/', $public['thumb'], 'Öffentliche Bilder als statische Datei');
        $this->assertStringStartsWith('https://example.org/app/foto/', $intern['thumb'], 'Interne Bilder nur über die App');
        $this->assertFileExists($this->dir . '/private/.htaccess');

        // Größen: 400er-Vorschau, Großansicht nicht hochskaliert.
        $local = fn (string $url): string => str_replace('https://example.org/media/', $this->dir . '/public/', $url);
        $thumb = getimagesize($local($public['thumb']));
        $large = getimagesize($local($public['large']));
        $this->assertSame(400, max($thumb[0], $thumb[1]));
        $this->assertSame(1200, $large[0]);
        $this->assertSame('image/jpeg', $thumb['mime']);

        // Auslieferung interner Bilder
        $this->assertSame(401, $gallery->photoForDelivery($intern['id'], 'thumb', false, false)['status']);
        $this->assertSame(403, $gallery->photoForDelivery($intern['id'], 'thumb', false, true)['status']);
        $ok = $gallery->photoForDelivery($intern['id'], 'thumb', true, true);
        $this->assertSame(200, $ok['status']);
        $this->assertSame("\xFF\xD8", substr((string) file_get_contents($ok['file']), 0, 2));
        $this->assertSame(404, $gallery->photoForDelivery(99999, 'thumb', true, true)['status']);
        // ETag aus Schlüssel, Größe und Änderungszeit: gleich bei gleicher Datei, anders je Größe und nach Änderung.
        $etag = (string) ($ok['etag'] ?? '');
        $this->assertMatchesRegularExpression('/^"[a-f0-9]{32}"$/', $etag);
        $this->assertSame($etag, $gallery->photoForDelivery($intern['id'], 'thumb', true, true)['etag'] ?? null);
        $this->assertNotSame($etag, $gallery->photoForDelivery($intern['id'], 'large', true, true)['etag'] ?? null);
        $this->assertTrue(FileCache::matches($etag, $etag));
        $this->assertTrue(FileCache::matches($etag, 'W/' . $etag . ', "anders"'), 'Liste und schwacher Vergleich');
        $this->assertTrue(FileCache::matches($etag, '*'));
        $this->assertFalse(FileCache::matches($etag, '"anders"'));
        $this->assertFalse(FileCache::matches($etag, null));
        $this->assertFalse(FileCache::matches(null, $etag));
        touch((string) $ok['file'], time() + 5);
        clearstatcache();
        $this->assertNotSame($etag, $gallery->photoForDelivery($intern['id'], 'thumb', true, true)['etag'] ?? null, 'neue Datei, neuer ETag');
        // Wer anfragt, wird nur bei internen Bildern ermittelt (öffentliche brauchen weder Sitzung noch Konto).
        $asked = 0;
        $access = static function () use (&$asked): array {
            $asked++;
            return [false, false];
        };
        $publicPhoto = $this->app->db->selectOne('SELECT id FROM {photos} WHERE is_intern = 0 ORDER BY id LIMIT 1');
        $this->assertNotNull($publicPhoto);
        $this->assertSame(200, $gallery->deliverPhoto((int) $publicPhoto['id'], 'thumb', $access)['status']);
        $this->assertSame(0, $asked, 'öffentliches Bild: niemand ermittelt');
        $this->assertSame(401, $gallery->deliverPhoto($intern['id'], 'thumb', $access)['status']);
        $this->assertSame(1, $asked);
        // Sehen Gäste die Galerie nicht (Recht entzogen oder Bereich aus), gelten auch für öffentliche Bilder die Rechte.
        $guestCaps = $this->app->roles()->all()['guest']['capabilities'];
        $this->app->roles()->update('guest', ['capabilities' => array_values(array_diff($guestCaps, ['view_gallery']))]);
        $this->assertSame(401, $gallery->deliverPhoto((int) $publicPhoto['id'], 'thumb', $this->app->galleryAccess())['status']);
        $seen = $gallery->deliverPhoto((int) $publicPhoto['id'], 'thumb', static fn (bool $i): array => [!$i, true]);
        $this->assertSame([200, true], [$seen['status'], $seen['intern'] ?? null], 'nicht öffentlich zwischenspeichern');
        $this->app->roles()->update('guest', ['capabilities' => $guestCaps]);
        $this->assertSame(200, $gallery->deliverPhoto((int) $publicPhoto['id'], 'thumb', $this->app->galleryAccess())['status']);
        $this->app->features()->update(['gallery' => false]);
        $this->assertSame(401, $gallery->deliverPhoto((int) $publicPhoto['id'], 'thumb', $this->app->galleryAccess())['status'], 'Bereich aus');
        $this->app->features()->update(['gallery' => true]);
        $this->assertSame(404, $gallery->photoForDelivery($intern['id'], 'riesig', true, true)['status']);
        // Fehlgeschlagene Bilder lösen beim Abruf keinen neuen Download aus.
        $this->app->db->execute("UPDATE {photos} SET status = 'error' WHERE id = ?", [$intern['id']]);
        $downloads = $this->drive->downloads;
        $this->assertSame(404, $gallery->photoForDelivery($intern['id'], 'large', true, true)['status']);
        $this->assertSame($downloads, $this->drive->downloads);
        // Der nächste Abgleich versucht es erneut, höchstens fünfmal.
        $gallery->sync();
        $this->assertSame('pending', $this->app->db->scalar('SELECT status FROM {photos} WHERE id = ?', [$intern['id']]));
        $this->app->db->execute("UPDATE {photos} SET status = 'error', attempts = 5 WHERE id = ?", [$intern['id']]);
        $gallery->sync();
        $this->assertSame('error', $this->app->db->scalar('SELECT status FROM {photos} WHERE id = ?', [$intern['id']]));

        // Liste für Admins (Einstellungen → Galerie): Datei, Album, Fehlermeldung, Link zu Drive; „Erneut versuchen“
        // reiht auch nach den fünf Versuchen wieder ein.
        $this->app->db->execute("UPDATE {photos} SET error = 'Datei ist kein unterstütztes Bild' WHERE id = ?", [$intern['id']]);
        $this->users->current = $this->users->add('mitglied-liste', Roles::MEMBER);
        $this->assertSame(403, $this->app->api()->handle(new Request('GET', '/admin/gallery/failed'))->status);
        $this->users->current = $this->users->add('admin-galerie', Roles::ADMIN);
        $res = $this->app->api()->handle(new Request('GET', '/admin/gallery/failed'));
        $this->assertSame(200, $res->status);
        $this->assertSame(1, $res->data['total']);
        $row = $this->app->db->selectOne('SELECT name, drive_file_id FROM {photos} WHERE id = ?', [$intern['id']]);
        $this->assertSame([[
            'id' => $intern['id'],
            'name' => $row['name'],
            'album' => '2026 · Sommerfest',
            'intern' => true,
            'error' => 'Datei ist kein unterstütztes Bild',
            'attempts' => 5,
            'unsupported' => false,
            'drive_url' => 'https://drive.google.com/file/d/' . $row['drive_file_id'] . '/view',
        ]], $res->data['photos']);
        $this->assertSame(1, $this->app->settingsService()->get()['gallery']['status']['failed']);
        $res = $this->app->api()->handle(new Request('POST', '/admin/gallery/retry'));
        $this->assertSame(['retried' => 1, 'pending' => 1], $res->data);
        $this->assertSame(['pending', 0, ''], array_values($this->app->db->selectOne('SELECT status, attempts, error FROM {photos} WHERE id = ?', [$intern['id']])));
        $this->assertSame(['photos' => [], 'total' => 0], $this->app->api()->handle(new Request('GET', '/admin/gallery/failed'))->data);
        $this->app->db->execute("UPDATE {photos} SET status = 'ready', attempts = 0 WHERE id = ?", [$intern['id']]);

        // API: Gäste und Mitglieder
        $this->users->current = null;
        $res = $this->app->api()->handle(new Request('GET', '/gallery'));
        $this->assertSame(200, $res->status);
        $this->assertNotContains('Vereinsabend', array_column($res->data['years'][0]['albums'], 'title'));
        $this->users->current = $this->users->add('mitglied', Roles::MEMBER);
        $res = $this->app->api()->handle(new Request('GET', '/gallery/' . $member['Vereinsabend']['id']));
        $this->assertSame(200, $res->status);

        // Änderungen in Drive
        $this->drive->tree['A1'][1]['md5Checksum'] = 'm2-neu';
        unset($this->drive->tree['A3'][0]);
        $gone = $this->titles(true)['Maifest'];
        $stats = $gallery->sync();
        $this->assertSame(2, $stats['albums']);
        $this->assertSame(4, $stats['photos']);
        $this->assertArrayNotHasKey('Maifest', $this->titles(true), 'Leeres Album entfernt');
        $this->assertFileDoesNotExist($local((string) $gone['cover']));
        $this->assertSame(1, $gallery->countPending(), 'Geändertes Bild wird neu aufbereitet');
        $this->assertSame(1, $this->drive->tokens, 'Zugriffstoken wird zwischengespeichert');
    }

    /** „Abgleichen“ (POST /admin/gallery/sync): Aufbereiten nur im Rest des Zeitbudgets, Übriges als geplante Aufgabe. */
    public function testListChildrenOfManySplitsLongQueriesAndKeepsEmptyFolders(): void
    {
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $ids = array_merge(['A1', "it's"], array_map(static fn (int $i): string => 'LEER' . $i, range(1, 43)));
        $map = $this->app->drive()->listChildrenOfMany($ids);
        $this->assertSame($ids, array_keys($map), 'jeder Ordner als Schlüssel, auch leere');
        $this->assertSame(['IMG1', 'IMG2', 'I1'], array_column($map['A1'], 'id'));
        $this->assertArrayNotHasKey('parents', $map['A1'][0]);
        $this->assertSame([], $map['LEER1']);
        // 45 Ordner = zwei Abfragen; die erste hat zwei Seiten (A1 im Mock)
        $this->assertSame([40, 40, 5], array_map('count', $this->drive->listQueries), 'höchstens 40 Ordner je Abfrage');
    }

    public function testManualSyncLeavesTheRestToTheTask(): void
    {
        $gallery = $this->app->gallery();
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $scheduler = $this->app->scheduler;
        $this->assertInstanceOf(Support\NullScheduler::class, $scheduler);
        $scheduler->schedule(GalleryService::PROCESS_TASK, 3600);

        // Läuft die Aufbereitung gerade anderswo (Cron), bereitet diese Anfrage nichts auf: Die Aufgabe macht weiter.
        $lock = fopen($this->app->files->path('.aufbereitung.lock', false), 'c');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);
        $r = $this->app->settingsService()->syncGallery(false);
        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertSame([5, 0, 5], [$r['photos'], $r['processed'], $r['pending']]);
        $this->assertSame([GalleryService::PROCESS_TASK], $scheduler->soon, 'Rest als geplante Aufgabe vorgezogen');

        $scheduler->soon = [];
        $r = $this->app->settingsService()->syncGallery(true);
        $this->assertSame([5, 0], [$r['processed'], $r['pending']]);
        $this->assertSame([], $scheduler->soon, 'Nichts mehr übrig: keine Aufgabe vorgezogen');
    }

    public function testSyncErrorIsStoredAndTaskSchedules(): void
    {
        $gallery = $this->app->gallery();
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $this->app->scheduleTasks();
        $this->assertArrayHasKey(GalleryService::TASK, $this->app->scheduler->scheduled);

        $this->drive->tree['ROOT'] = [];
        $broken = new \KompanieApp\Core\Tests\Support\FakeHttpClient(static fn () => ['status' => 500, 'body' => '{"error":{"message":"kaputt"}}']);
        $app = TestApp::create(TestApp::connection(), new FakeUsers(), [], $broken, $this->dir);
        $app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $app->gallery()->setRoot('ROOT');
        try {
            $app->gallery()->sync();
            $this->fail('Fehler erwartet');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('kaputt', $e->getMessage());
        }
        $this->assertStringContainsString('kaputt', $app->gallery()->status()['error']);
        $app->runTask(GalleryService::TASK); // darf trotz Fehler nicht abbrechen
        $this->assertTrue(true);
    }

    public function testSyncWithoutChangesWritesNothing(): void
    {
        $pdo = new CountingPdo('sqlite::memory:');
        $app = TestApp::create(new PdoConnection($pdo, 'kompanie_'), $this->users, [], $this->drive->http(), $this->dir);
        $app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery = $app->gallery();
        $gallery->setRoot('ROOT');
        $gallery->sync();
        $gallery->processPending(60);

        $pdo->log = [];
        $pdo->transactions = [];
        $stats = $gallery->sync();
        $this->assertSame(5, $stats['photos']);
        $this->assertSame([], $pdo->writes(), 'Abgleich ohne Änderungen schreibt nichts in die Datenbank');
        $this->assertSame([], $pdo->transactions, 'und öffnet keine Transaktion (SQLite: keine Schreibsperre)');
        $this->assertSame(3, count(preg_grep('/FROM kompanie_photos WHERE drive_file_id IN/', $pdo->log)), 'eine Abfrage je Album für die vorhandenen Bilder');
        $this->assertSame(["SELECT * FROM kompanie_albums WHERE source = 'drive'"], array_values(preg_grep('/FROM kompanie_albums/', $pdo->log)), 'alle Alben aus Drive mit einer Abfrage');
        // gemessen: 3 Alben → 7 Abfragen (vorher 10 und 4 Transaktionen; bei 23 Alben 27 statt 50 und 24)
        $this->assertCount(7, $pdo->log);

        // Eine Änderung: genau ein UPDATE für dieses Bild.
        $this->drive->tree['A1'][0]['name'] = 'umbenannt.jpg';
        $pdo->log = [];
        $gallery->sync();
        $updates = preg_grep('/^UPDATE kompanie_photos/', $pdo->writes());
        $this->assertCount(1, $updates);
        $this->assertSame([], preg_grep('/^UPDATE kompanie_albums/', $pdo->writes()), 'Album unverändert');
        $this->assertSame(0, $gallery->countPending(), 'Umbenennen allein erzeugt die Bilder nicht neu');
        $this->assertCount(1, $pdo->transactions, 'nur das geänderte Album in einer Transaktion');
    }

    public function testOverviewWithCoversInOneQuery(): void
    {
        $pdo = new CountingPdo('sqlite::memory:');
        $app = TestApp::create(new PdoConnection($pdo, 'kompanie_'), $this->users, [], $this->drive->http(), $this->dir);
        $app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery = $app->gallery();
        $gallery->setRoot('ROOT');
        $gallery->sync();
        $cover = static function (array $years, string $title): ?string {
            foreach ($years as $y) {
                foreach ($y['albums'] as $a) {
                    if ($a['title'] === $title) {
                        return $a['cover'];
                    }
                }
            }
            return null;
        };
        $id = static fn (string $drive): int => (int) $app->db->scalar('SELECT id FROM {photos} WHERE drive_file_id = ?', [$drive]);

        $pdo->log = [];
        $member = $gallery->overview(true);
        $this->assertCount(1, $pdo->log, 'eine Abfrage für alle Alben samt Titelbild');
        $pdo->log = [];
        $guest = $gallery->overview(false);
        $this->assertCount(1, $pdo->log);

        // Noch nichts fertig: öffentliches Bild vor internem, sonst nach Aufnahmezeit (a.jpg vor b.jpg).
        $this->assertSame('https://example.org/app/foto/' . $id('IMG1') . '/thumb?v=m1', $cover($member, 'Sommerfest'));
        $this->assertSame('https://example.org/app/foto/' . $id('IMG1') . '/thumb?v=m1', $cover($guest, 'Sommerfest'));
        $this->assertSame('https://example.org/app/foto/' . $id('IMG4') . '/thumb?v=m4', $cover($member, 'Vereinsabend'), 'rein internes Album: internes Titelbild');
        $this->assertNull($cover($guest, 'Vereinsabend'));

        // Fertige Bilder gehen vor; öffentliche fertige als statische Datei.
        $photo = $app->db->selectOne('SELECT * FROM {photos} WHERE drive_file_id = ?', ['IMG2']);
        $this->assertTrue($gallery->generate($photo));
        $url = (string) $cover($gallery->overview(false), 'Sommerfest');
        $this->assertStringStartsWith('https://example.org/media/' . $photo['album_id'] . '/' . $photo['file_key'] . '-thumb.jpg', $url);
        // Fehlgeschlagene Bilder sind kein Titelbild.
        $app->db->execute("UPDATE {photos} SET status = 'error' WHERE drive_file_id IN ('IMG1', 'IMG2')");
        $this->assertSame('https://example.org/app/foto/' . $id('IMG3') . '/thumb?v=m3', $cover($gallery->overview(true), 'Sommerfest'));
        $this->assertNull($cover($gallery->overview(false), 'Sommerfest'), 'Gäste: Album ohne sichtbare Bilder fehlt');
    }

    public function testPhotoNotReadyIsGeneratedInRequestWithLocks(): void
    {
        $gallery = $this->app->gallery();
        $gallery->waitSeconds = 0;
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $this->app->scheduleTasks();
        $this->assertArrayHasKey(GalleryService::PROCESS_TASK, $this->app->scheduler->scheduled);
        $gallery->sync();
        // das Bild, das auch die Aufbereitung im Hintergrund als nächstes nähme
        $repo = (new \ReflectionProperty($gallery, 'repo'))->getValue($gallery);
        $id = (int) $repo->nextPending()['id'];
        $lockFile = fn (string $name) => fopen($this->app->files->path($name, false), 'c');

        // Ein anderer Prozess erzeugt gerade dieses Bild (Sperre je Bild): nicht noch einmal laden.
        $imageLock = $lockFile('.bild-' . ($id % 64) . '.lock');
        $this->assertTrue(flock($imageLock, LOCK_EX));
        $res = $gallery->photoForDelivery($id, 'thumb', true, true);
        $this->assertSame(202, $res['status'], 'Bild wird gerade erzeugt');
        $this->assertStringStartsWith('<svg', $res['placeholder']);
        $this->assertSame(GalleryService::RETRY_AFTER, $res['retryAfter']);
        $this->assertSame(0, $this->drive->downloads, 'kein doppelter Download');
        $this->assertSame([GalleryService::PROCESS_TASK], $this->app->scheduler->soon, 'Aufbereitung im Hintergrund angestoßen');
        $this->assertSame(0, $gallery->processPending(60), 'auch der Hintergrund lädt das gesperrte Bild nicht');
        $this->assertSame(0, $this->drive->downloads);
        flock($imageLock, LOCK_UN);
        fclose($imageLock);

        // Alle Plätze belegt: sofort ein Platzhalter, kein Download.
        $slots = [];
        for ($i = 0; $i < GalleryService::REQUEST_SLOTS; $i++) {
            $slots[$i] = $lockFile('.erzeugen-' . $i . '.lock');
            $this->assertTrue(flock($slots[$i], LOCK_EX));
        }
        $this->assertSame(202, $gallery->photoForDelivery($id, 'large', true, true)['status'], 'kein Platz frei');
        $this->assertSame(0, $this->drive->downloads);
        $this->assertCount(1, $this->app->scheduler->soon, 'höchstens einmal pro Minute angestoßen');

        // Ein Platz frei: Das Bild entsteht während der Anfrage, beide Größen mit einem Download.
        flock($slots[0], LOCK_UN);
        $res = $gallery->photoForDelivery($id, 'large', true, true);
        $this->assertSame(200, $res['status'], 'sofort erzeugt');
        $this->assertSame("\xFF\xD8", substr((string) file_get_contents($res['file']), 0, 2));
        $this->assertSame(1, $this->drive->downloads);
        $this->assertSame('ready', $this->app->db->scalar('SELECT status FROM {photos} WHERE id = ?', [$id]));
        $this->assertSame(200, $gallery->photoForDelivery($id, 'thumb', true, true)['status']);
        $this->assertSame(1, $this->drive->downloads, 'Vorschau entstand mit der Großansicht');
        foreach ($slots as $slot) {
            flock($slot, LOCK_UN);
            fclose($slot);
        }

        // Läuft gerade eine Aufbereitung (Sperre), bereitet ein zweiter Prozess nichts auf.
        $lock = $lockFile('.aufbereitung.lock');
        $this->assertTrue(flock($lock, LOCK_EX));
        $this->assertSame(0, $gallery->processPending(60));
        flock($lock, LOCK_UN);
        fclose($lock);

        $this->app->scheduler->soon = [];
        $this->app->runTask(GalleryService::PROCESS_TASK);
        $this->assertSame(0, $gallery->countPending());
        $this->assertSame([], $this->app->scheduler->soon, 'nichts mehr ausstehend: kein weiterer Lauf');
        $this->assertSame(5, $this->drive->downloads, 'jedes Bild einmal geladen');

        // Fertig, aber die Datei fehlt: wird während der Anfrage neu erzeugt.
        $photo = $this->app->db->selectOne('SELECT * FROM {photos} WHERE id = ?', [$id]);
        unlink($gallery->path($photo, 'thumb'));
        $this->assertSame(200, $gallery->photoForDelivery($id, 'thumb', true, true)['status']);
        $this->assertSame(6, $this->drive->downloads);

        // Scheitert die Erzeugung, gibt es 404 (und beim nächsten Abruf keinen neuen Download).
        $this->app->db->execute("UPDATE {photos} SET status = 'pending' WHERE id = ?", [$id]);
        $this->drive->downloadFails = true;
        $this->assertSame(404, $gallery->photoForDelivery($id, 'thumb', true, true)['status']);
        $this->assertSame(GalleryRepository::FAILED, $this->app->db->scalar('SELECT status FROM {photos} WHERE id = ?', [$id]));
        $this->assertSame(404, $gallery->photoForDelivery($id, 'thumb', true, true)['status']);
        $this->assertSame(7, $this->drive->downloads);
    }

    public function testOriginalResolutionIsGeneratedWhenOpened(): void
    {
        $gallery = $this->app->gallery();
        $gallery->waitSeconds = 0;
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $this->drive->contents['IMG1'] = JpegMetadataTest::jpegWithMetadata(3000, 2000);
        $gallery->sync();
        $gallery->processPending(60);
        $downloads = $this->drive->downloads;
        $id = (int) $this->app->db->scalar("SELECT id FROM {photos} WHERE drive_file_id = 'IMG1'");
        $album = (int) $this->app->db->scalar("SELECT album_id FROM {photos} WHERE id = ?", [$id]);
        $photo = fn (): array => array_values(array_filter($gallery->album($album, false)['photos'], static fn (array $p): bool => $p['id'] === $id))[0];

        // Noch nicht erzeugt: Adresse über die App, die Großansicht zeigt bis dahin large.
        $this->assertSame('https://example.org/app/foto/' . $id . '/original?v=m1', $photo()['original'], 'mit Fassung (md5): neue Fassung, neue Adresse');
        $res = $gallery->photoForDelivery($id, 'original', false, false);
        $this->assertSame(200, $res['status']);
        $this->assertSame([3000, 2000], array_slice((array) getimagesize((string) $res['file']), 0, 2), 'volle Auflösung, nicht 1600');
        $this->assertStringNotContainsString('GPSLatitude', (string) file_get_contents((string) $res['file']), 'ohne Metadaten');
        $this->assertSame($downloads + 1, $this->drive->downloads, 'Original einmal aus Drive geladen');
        $this->assertSame(200, $gallery->photoForDelivery($id, 'original', false, false)['status']);
        $this->assertSame($downloads + 1, $this->drive->downloads, 'danach aus der Datei');
        $this->assertStringEndsWith('-original.jpg', $photo()['original'], 'öffentlich: jetzt direkt als Datei');

        // Interne Bilder: Rechte wie bei den anderen Größen.
        $intern = (int) $this->app->db->scalar("SELECT id FROM {photos} WHERE drive_file_id = 'IMG3'");
        $this->assertSame(401, $gallery->photoForDelivery($intern, 'original', false, false)['status']);

        // Scheitert das Original (z. B. Störung bei Google): 404, und nicht bei jedem Klick erneut aus Drive laden.
        $this->drive->downloadFails = true;
        $before = $this->drive->downloads;
        $this->assertSame(404, $gallery->photoForDelivery($intern, 'original', true, true)['status']);
        $this->assertSame(404, $gallery->photoForDelivery($intern, 'original', true, true)['status']);
        $this->assertSame($before + 1, $this->drive->downloads, 'Merker verhindert weitere Downloads');
        $this->drive->downloadFails = false;

        // Neuer Inhalt in Drive: alle Fassungen samt Original verschwinden.
        $file = (string) $res['file'];
        $row = (array) $this->app->db->selectOne('SELECT * FROM {photos} WHERE id = ?', [$id]);
        $gallery->deleteFiles($row);
        $this->assertFileDoesNotExist($file);
    }

    public function testBackgroundTaskContinuesWhilePhotosArePending(): void
    {
        $gallery = $this->app->gallery();
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $this->app->scheduleTasks();
        $this->drive->tree['ROOT'] = [];
        $this->app->runTask(GalleryService::TASK);
        $this->assertSame([], $this->app->scheduler->soon, 'nichts ausstehend');

        $this->drive = new DriveMock();
        $app = TestApp::create(TestApp::connection(), $this->users, [], $this->drive->http(), $this->dir);
        $app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $app->gallery()->setRoot('ROOT');
        $app->scheduleTasks();
        $app->gallery()->sync();
        $app->gallery()->runProcessTask(0); // Zeitbudget aufgebraucht, Bilder bleiben ausstehend
        $this->assertSame([GalleryService::PROCESS_TASK], $app->scheduler->soon, 'bei ausstehenden Bildern bald wieder');
    }

    public function testCrashedPhotoDoesNotBlockOthers(): void
    {
        $gallery = $this->app->gallery();
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $gallery->sync();
        $db = $this->app->db;
        $repo = (new \ReflectionProperty($gallery, 'repo'))->getValue($gallery);
        $first = (int) $repo->nextPending()['id'];
        // So sieht es aus, wenn PHP beim Aufbereiten abstürzt (Speicher, Zeitlimit): Versuch vermerkt, Bild noch ausstehend.
        $db->update('photos', ['attempts' => 1], ['id' => $first]);
        $this->assertNotSame($first, (int) $repo->nextPending()['id'], 'ein abgestürztes Bild kommt nach den anderen dran');

        // Stürzt es immer wieder ab, gilt es nach MAX_ATTEMPTS als fehlgeschlagen; die anderen werden fertig.
        $db->update('photos', ['attempts' => GalleryService::MAX_ATTEMPTS], ['id' => $first]);
        $gallery->processPending(60);
        $this->assertSame(GalleryRepository::FAILED, $db->scalar('SELECT status FROM {photos} WHERE id = ?', [$first]));
        $this->assertSame(0, $gallery->countPending());
        $this->assertSame(0, (int) $db->scalar("SELECT COUNT(*) FROM {photos} WHERE status = 'ready' AND attempts <> 0"), 'fertige Bilder ohne offene Versuche');
    }

    /**
     * Nachgebaute RAW-Datei (wie NEF): IFD0 mit Ausrichtung und kleinem Vorschaubild, SubIFD mit großem JPEG.
     */
    private static function raw(int $orientation): string
    {
        $small = DriveMock::jpeg(160, 120);
        $large = DriveMock::jpeg(1200, 900);
        $entry = static fn (int $tag, int $type, int $value): string => pack('vvV', $tag, $type, 1) . ($type === 3 ? pack('vv', $value, 0) : pack('V', $value));
        $sub = 8 + 2 + 4 * 12 + 4;
        $data = $sub + 2 + 2 * 12 + 4;
        $ifd0 = pack('v', 4) . $entry(0x0112, 3, $orientation) . $entry(0x014A, 4, $sub)
            . $entry(0x0201, 4, $data) . $entry(0x0202, 4, strlen($small)) . pack('V', 0);
        $ifd1 = pack('v', 2) . $entry(0x0201, 4, $data + strlen($small)) . $entry(0x0202, 4, strlen($large)) . pack('V', 0);
        return "II*\x00" . pack('V', 8) . $ifd0 . $ifd1 . $small . $large . str_repeat("\x00", 4096);
    }

    public function testUnreadableFormatsUseRawPreviewOrGoogleThumbnail(): void
    {
        $gallery = $this->app->gallery();
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $this->drive->contents = [
            'IMG1' => self::raw(6), // RAW hochkant: eingebettetes JPEG, gedreht
            'IMG2' => "II*\x00" . pack('V', 0) . str_repeat("\x00", 64), // z. B. TIFF ohne JPEG: Vorschaubild von Google
            'IMG3' => 'kaputt', // weder noch: fehlgeschlagen
        ];
        $this->drive->thumbnails = ['IMG2'];
        $gallery->sync();
        $gallery->processPending(60);
        $db = $this->app->db;
        $row = static fn (string $id): array => $db->selectOne('SELECT * FROM {photos} WHERE drive_file_id = ?', [$id]);

        $raw = $row('IMG1');
        $this->assertSame(GalleryRepository::READY, $raw['status']);
        $this->assertSame([900, 1200], [(int) $raw['width'], (int) $raw['height']], 'großes JPEG statt Daumennagel, nach der Ausrichtung der RAW-Datei gedreht');
        $this->assertSame([300, 400], array_slice(getimagesize($gallery->path($raw, 'thumb')), 0, 2));

        $tiff = $row('IMG2');
        $this->assertSame(GalleryRepository::READY, $tiff['status']);
        $this->assertSame([1600, 1200], [(int) $tiff['width'], (int) $tiff['height']]);
        $this->assertSame(['https://lh3.googleusercontent.com/drive-storage/IMG2=s1600'], $this->drive->thumbnailRequests);

        $broken = $row('IMG3');
        $this->assertSame(GalleryRepository::FAILED, $broken['status']);
        $this->assertSame('Das Bild kann nicht gelesen werden.', $broken['error'], 'Meldung des Originals, nicht der Ausweichwege');

        // Stürzt PHP am Original immer wieder ab, kommt das Bild nach MAX_ATTEMPTS aus Googles Vorschaubild.
        $this->drive->thumbnails[] = 'IMG3';
        $db->update('photos', ['status' => GalleryRepository::PENDING, 'attempts' => GalleryService::MAX_ATTEMPTS], ['id' => (int) $broken['id']]);
        $downloads = $this->drive->downloads;
        $gallery->processPending(60);
        $this->assertSame(GalleryRepository::READY, $row('IMG3')['status']);
        $this->assertSame($downloads, $this->drive->downloads, 'das Original wird nicht noch einmal geladen');
    }

    /**
     * Aufnahmezeit von Videos in Drive: aus dem Kopf der Datei (Drive liefert keine), der Abgleich überschreibt sie
     * nicht; schon fertige Videos bekommen sie einmal nachgetragen.
     */
    public function testVideoCaptureTimeFromFileHeader(): void
    {
        $gallery = $this->app->gallery();
        $gallery->waitSeconds = 0;
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        // Bilder des Albums: 18:00 und 19:00 (Ortszeit); Video um 18:30 Ortszeit (16:30 UTC)
        $film = VideoTimeTest::mp4((int) gmmktime(16, 30, 0, 6, 27, 2026));
        $this->drive->tree['A1'][] = ['id' => 'VID1', 'name' => 'film.mp4', 'mimeType' => 'video/mp4', 'md5Checksum' => 'v1', 'size' => (string) strlen($film), 'videoMediaMetadata' => ['width' => 1920, 'height' => 1080]];
        $this->drive->contents = ['VID1' => $film];
        $this->drive->thumbnails = ['VID1'];
        $gallery->sync();
        $gallery->processPending(60);
        $db = $this->app->db;
        $taken = static fn (): ?string => $db->scalar("SELECT taken_at FROM {photos} WHERE drive_file_id = 'VID1'");
        $this->assertSame('2026-06-27 18:30:00', $taken());
        $gallery->sync();
        $this->assertSame('2026-06-27 18:30:00', $taken(), 'Abgleich behält die Zeit');
        $album = (int) $db->scalar("SELECT album_id FROM {photos} WHERE drive_file_id = 'VID1'");
        $this->assertSame(['a.jpg', 'film.mp4', 'b.jpg'], array_slice(array_column($gallery->album($album, true)['photos'], 'name'), 0, 3));

        // Schon vorher fertig, ohne Zeit: wird einmal nachgetragen
        $db->execute("UPDATE {photos} SET taken_at = NULL WHERE drive_file_id = 'VID1'");
        $this->app->settings->set(GalleryService::VIDEO_TIME_SETTING, '0');
        $gallery->processPending(60);
        $this->assertSame('2026-06-27 18:30:00', $taken());
        $db->execute("UPDATE {photos} SET taken_at = NULL WHERE drive_file_id = 'VID1'");
        $gallery->processPending(60);
        $this->assertNull($taken(), 'jedes Video nur einmal angesehen');
    }

    /** Videos (Issue #182): MP4/WebM im Album, abgespielt in Ausschnitten aus Drive; andere Formate in der Liste für Admins. */
    public function testVideosAreListedAndStreamedFromDrive(): void
    {
        $gallery = $this->app->gallery();
        $gallery->waitSeconds = 0;
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $film = str_repeat('0123456789', 4000000); // 40 MB, mehr als VIDEO_CHUNK
        $this->drive->tree['A3'][] = ['id' => 'VID1', 'name' => 'film.mp4', 'mimeType' => 'video/mp4', 'md5Checksum' => 'v1', 'size' => (string) strlen($film), 'videoMediaMetadata' => ['width' => 1920, 'height' => 1080, 'durationMillis' => '61500']];
        $this->drive->tree['A3'][] = ['id' => 'VID3', 'name' => 'alt.mov', 'mimeType' => 'video/quicktime', 'md5Checksum' => 'v3', 'size' => '100'];
        $this->drive->tree['A3'][] = ['id' => 'I3', 'name' => 'intern', 'mimeType' => \KompanieApp\Core\Domain\DriveClient::FOLDER_MIME];
        $this->drive->tree['I3'] = [['id' => 'VID2', 'name' => 'clip.webm', 'mimeType' => 'video/webm', 'md5Checksum' => 'v2', 'size' => '5000']];
        $this->drive->contents = ['VID1' => $film, 'VID2' => str_repeat('x', 5000)];
        $this->drive->thumbnails = ['VID1']; // für VID2 hat Drive (noch) kein Vorschaubild

        $this->assertSame(8, $gallery->sync()['photos']);
        $failed = $gallery->failedPhotos();
        $this->assertSame(['alt.mov'], array_column($failed, 'name'), 'nicht unterstütztes Format für Admins');
        $this->assertSame([GalleryService::UNSUPPORTED_VIDEO, true], [$failed[0]['error'], $failed[0]['unsupported']]);
        $gallery->sync();
        $this->assertSame(1, $gallery->countFailed(), 'wird beim Abgleich nicht erneut versucht');

        // Zustand der App: der echte Grund und der Verweis auf die Liste
        $item = fn (): array => array_column($this->app->status()->report()['items'], null, 'key')['gallery'];
        $this->assertSame('warn', $item()['level']);
        $this->assertStringStartsWith('1 Video hat ein Format, das die App nicht abspielen kann (nur MP4 und WebM).', $item()['text']);
        $this->assertStringNotContainsString('ließ', $item()['text'], 'sonst nichts fehlgeschlagen');
        $this->assertSame('einstellungen/galerie/nicht-geladen', $item()['link'] ?? null);
        $images = array_column($this->app->db->select("SELECT id FROM {photos} WHERE media = 'image' ORDER BY id LIMIT 3"), 'id');
        $fail = fn (int $id, string $error) => $this->app->db->execute("UPDATE {photos} SET status = 'error', error = ? WHERE id = ?", [$error, $id]);
        $fail((int) $images[0], 'Die Datei ist beschädigt.');
        $this->assertStringContainsString('entfernen. 1 Datei ließ sich nicht laden: Die Datei ist beschädigt. Abgleich zuletzt:', $item()['text']);
        $fail((int) $images[1], 'Die Datei ist beschädigt.');
        $fail((int) $images[2], 'Zu groß');
        $this->assertStringContainsString('3 Dateien ließen sich nicht laden, häufigster Grund: Die Datei ist beschädigt. Abgleich', $item()['text']);
        $this->app->db->execute("UPDATE {photos} SET status = 'pending', error = '' WHERE media = 'image'");
        $this->assertSame(7, $gallery->countPending());

        $guest = $this->titles(false)['Maifest'];
        $member = $this->titles(true)['Maifest'];
        $this->assertSame([2, 1], [$guest['count'], $guest['video_count']]);
        $this->assertSame([3, 2, 1], [$member['count'], $member['video_count'], $member['intern_count']]);

        // Aufbereiten: nur die Vorschaubilder, die Videos selbst werden nicht geladen.
        $gallery->processPending(60);
        $this->assertSame(5, $this->drive->downloads, 'nur die Bilder');
        $db = $this->app->db;
        $row = static fn (string $id): array => $db->selectOne('SELECT * FROM {photos} WHERE drive_file_id = ?', [$id]);
        $this->assertSame(GalleryRepository::READY, $row('VID1')['status']);
        $this->assertSame([1920, 1080], [(int) $row('VID1')['width'], (int) $row('VID1')['height']], 'Maße des Videos');
        $this->assertFileExists($gallery->path($row('VID1'), 'thumb'));
        $this->assertSame([GalleryRepository::PENDING, 1], [$row('VID2')['status'], (int) $row('VID2')['attempts']], 'ohne Vorschaubild ausstehend, ein Versuch je Lauf');
        for ($i = 1; $i < GalleryService::MAX_ATTEMPTS; $i++) {
            $gallery->processPending(60);
        }
        $this->assertSame(GalleryRepository::READY, $row('VID2')['status'], 'nach den Versuchen ohne Vorschaubild fertig');

        $album = $gallery->album($guest['id'], true);
        $videos = array_values(array_filter($album['photos'], static fn (array $p): bool => $p['type'] === 'video'));
        $this->assertSame(['clip.webm', 'film.mp4'], array_column($videos, 'name'), 'ohne Aufnahmezeit nach den Bildern, nach Namen');
        [$v2, $v1] = $videos;
        $this->assertSame(['video/mp4', 62, true], [$v1['mime'], $v1['duration'], $v1['ready']]);
        $this->assertStringEndsWith('/foto/' . $v1['id'] . '/video', $v1['video']);
        $this->assertStringStartsWith('https://example.org/media/', $v1['thumb'], 'öffentliches Vorschaubild als Datei');
        $this->assertArrayNotHasKey('original', $v1);
        $this->assertSame(['', ''], [$v2['thumb'], $v2['large']], 'ohne Vorschaubild');
        $this->assertSame(404, $gallery->photoForDelivery($v2['id'], 'thumb', true, true)['status']);
        $this->assertSame(404, $gallery->photoForDelivery($v1['id'], GalleryService::ORIGINAL, true, true)['status']);

        // Abspielen: Ausschnitte aus Drive, höchstens VIDEO_CHUNK Bytes je Anfrage.
        $guestAccess = static fn (): array => [false, false];
        $res = $gallery->deliverVideo($v1['id'], 'bytes=0-1', $guestAccess);
        $this->assertSame([206, '01', 'bytes 0-1/40000000', 'video/mp4'], [$res['status'], $res['body'], $res['contentRange'], $res['mime']]);
        $this->assertSame('bytes=0-1', end($this->drive->ranges), 'Range an Drive weitergereicht');
        $res = $gallery->deliverVideo($v1['id'], 'bytes=100-', $guestAccess);
        $this->assertSame('bytes 100-' . (100 + GalleryService::VIDEO_CHUNK - 1) . '/40000000', $res['contentRange'], 'gekappt');
        $this->assertSame(GalleryService::VIDEO_CHUNK, strlen($res['body']));
        $this->assertSame('bytes 0-' . (GalleryService::VIDEO_CHUNK - 1) . '/40000000', $gallery->deliverVideo($v1['id'], null, $guestAccess)['contentRange'], 'ohne Range ab dem Anfang');
        $res = $gallery->deliverVideo($v1['id'], 'bytes=-10', $guestAccess);
        $this->assertSame(['bytes 39999990-39999999/40000000', '0123456789'], [$res['contentRange'], $res['body']]);
        $this->assertSame(['status' => 416, 'contentRange' => 'bytes */40000000'], $gallery->deliverVideo($v1['id'], 'bytes=40000000-', $guestAccess));

        // Interne Videos nur für Mitglieder; Bilder und nicht unterstützte Formate gibt es hier nicht.
        $this->assertSame(401, $gallery->deliverVideo($v2['id'], 'bytes=0-', $guestAccess)['status']);
        $this->assertSame(403, $gallery->deliverVideo($v2['id'], 'bytes=0-', static fn (): array => [false, true])['status']);
        $res = $gallery->deliverVideo($v2['id'], 'bytes=0-', static fn (): array => [true, true]);
        $this->assertSame([206, 'bytes 0-4999/5000', true], [$res['status'], $res['contentRange'], $res['intern']]);
        $image = array_values(array_filter($album['photos'], static fn (array $p): bool => $p['type'] === 'image'))[0];
        $this->assertSame(404, $gallery->deliverVideo($image['id'], null, $guestAccess)['status']);
        $this->assertSame(404, $gallery->deliverVideo((int) $row('VID3')['id'], null, $guestAccess)['status']);

        // „Erneut versuchen“: das nicht unterstützte Format bleibt in der Liste.
        $gallery->retryFailedNow();
        $gallery->processPending(60);
        $this->assertSame([GalleryRepository::FAILED, GalleryService::UNSUPPORTED_VIDEO], [$row('VID3')['status'], $row('VID3')['error']]);
    }

    /** Videos gehen weiter, während sie aus Drive kommen (StreamingHttpClient): Kopf zuerst, dann die Daten in Stücken. */
    public function testVideoIsPassedOnWhileItArrivesFromDrive(): void
    {
        $http = new ChunkedHttpClient($this->drive->http(), 1000);
        $app = TestApp::create(TestApp::connection(), $this->users, [], $http, $this->dir);
        $gallery = $app->gallery();
        $gallery->waitSeconds = 0;
        $app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $film = str_repeat('0123456789', 1000); // 10 000 Bytes
        $this->drive->tree['A3'][] = ['id' => 'VID1', 'name' => 'film.mp4', 'mimeType' => 'video/mp4', 'md5Checksum' => 'v1', 'size' => (string) strlen($film)];
        $this->drive->tree['A3'][] = ['id' => 'I3', 'name' => 'intern', 'mimeType' => \KompanieApp\Core\Domain\DriveClient::FOLDER_MIME];
        $this->drive->tree['I3'] = [['id' => 'VID2', 'name' => 'clip.webm', 'mimeType' => 'video/webm', 'md5Checksum' => 'v2', 'size' => '5000']];
        $this->drive->contents = ['VID1' => $film, 'VID2' => str_repeat('x', 5000)];
        $gallery->sync();
        $db = $app->db;
        $id = static fn (string $drive): int => (int) $db->selectOne('SELECT id FROM {photos} WHERE drive_file_id = ?', [$drive])['id'];

        $log = [];
        $begin = static function (array $head) use (&$log): void {
            $log[] = $head;
        };
        $write = static function (string $chunk) use (&$log): bool {
            $log[] = $chunk;
            return true;
        };
        $guest = static fn (): array => [false, false];
        $res = $gallery->deliverVideo($id('VID1'), 'bytes=500-', $guest, $begin, $write);
        $this->assertSame([206, true, 'bytes 500-9999/10000', 9500], [$res['status'], $res['sent'], $res['contentRange'], $res['length']]);
        $this->assertArrayNotHasKey('body', $res, 'nichts im Arbeitsspeicher gesammelt');
        $this->assertSame(['status' => 206, 'contentRange' => 'bytes 500-9999/10000', 'length' => 9500, 'mime' => 'video/mp4', 'etag' => '"v' . md5('v1') . '"', 'intern' => false], $log[0], 'Kopf vor den Daten');
        $this->assertCount(11, $log, 'Kopf und zehn Stücke');
        $this->assertSame(substr($film, 500), implode('', array_slice($log, 1)));

        // Der Browser legt auf: kein weiteres Stück.
        $log = [];
        $http->chunks = 0;
        $res = $gallery->deliverVideo($id('VID1'), 'bytes=0-', $guest, $begin, static function (string $chunk) use (&$log): bool {
            $log[] = $chunk;
            return false;
        });
        $this->assertSame([206, true, 1], [$res['status'], $res['sent'], $http->chunks]);

        // Rechte vor dem Abruf aus Drive: kein Kopf, keine Daten, kein Abruf.
        $log = [];
        $ranges = count($this->drive->ranges);
        $this->assertSame(401, $gallery->deliverVideo($id('VID2'), 'bytes=0-', $guest, $begin, $write)['status']);
        $this->assertSame(403, $gallery->deliverVideo($id('VID2'), 'bytes=0-', static fn (): array => [false, true], $begin, $write)['status']);
        $this->assertSame([[], $ranges], [$log, count($this->drive->ranges)]);
        $res = $gallery->deliverVideo($id('VID2'), 'bytes=0-', static fn (): array => [true, true], $begin, $write);
        $this->assertSame([206, true, 'bytes 0-4999/5000'], [$res['status'], $res['intern'], $res['contentRange']]);

        // Ohne $begin/$write wie bisher im Ganzen; Fehler bei Google vor dem Kopf: 502, nichts gesendet.
        $res = $gallery->deliverVideo($id('VID1'), 'bytes=0-99', $guest);
        $this->assertSame([206, substr($film, 0, 100)], [$res['status'], $res['body']]);
        $this->drive->contents['VID1'] = '';
        $log = [];
        $this->assertSame(['status' => 502], $gallery->deliverVideo($id('VID1'), 'bytes=0-', $guest, $begin, $write));
        $this->assertSame([], $log);
    }

    /** DriveClient::streamRange: liefert Drive die ganze Datei (200), geht nur der angefragte Teil weiter. */
    public function testStreamRangePassesOnOnlyTheRequestedPart(): void
    {
        $inner = new \KompanieApp\Core\Tests\Support\FakeHttpClient(static fn (string $method, string $url): array => str_starts_with($url, \KompanieApp\Core\Domain\DriveClient::TOKEN_URI)
            ? ['status' => 200, 'body' => '{"access_token":"T","expires_in":3600}']
            : ['status' => 200, 'headers' => ['content-length' => '5000'], 'body' => str_repeat('a', 5000)]);
        $http = new ChunkedHttpClient($inner, 1000);
        $app = TestApp::create(TestApp::connection(), $this->users, [], $http, $this->dir);
        $app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $start = null;
        $out = '';
        $complete = $app->drive()->streamRange('F', 0, 2499, static function (int $a, int $b, int $t) use (&$start): void {
            $start = [$a, $b, $t];
        }, static function (string $chunk) use (&$out): bool {
            $out .= $chunk;
            return true;
        });
        $this->assertSame([true, [0, 2499, 5000], 2500, 3], [$complete, $start, strlen($out), $http->chunks], 'nach dem dritten Stück Schluss');
        $this->expectException(\RuntimeException::class);
        $app->drive()->streamRange('F', 10, 20, static function (): void {}, static fn (): bool => true); // 200 mitten in der Datei
    }

    /** Update einer bestehenden Datenbank (SQLite und MySQL): vorhandene Bilder bleiben Bilder, Videos kommen dazu. */
    public function testMigrationAddsVideoColumnsToExistingPhotos(): void
    {
        foreach (['sqlite', getenv('KOMPANIE_TEST_MYSQL') ? 'mysql' : null] as $driver) {
            if ($driver === null) {
                continue;
            }
            $db = TestApp::connection($driver);
            try {
                $settings = new \KompanieApp\Core\Tests\Support\MemorySettings();
                $all = \KompanieApp\Core\Storage\Sql\Migrations::all();
                (new \KompanieApp\Core\Storage\Sql\Migrator($db, $settings, array_filter($all, static fn (int $v): bool => $v < 30, ARRAY_FILTER_USE_KEY)))->migrate();
                $this->assertNotContains('media', \KompanieApp\Core\Storage\Sql\Schema::columns($db, 'photos'), $driver);
                $albumId = $db->insert('albums', ['drive_id' => 'A1', 'year' => '2026', 'title' => 'Sommerfest', 'sort_date' => '2026-06-27 18:00:00', 'synced_at' => '2026-06-28 00:00:00']);
                $db->insert('photos', ['album_id' => $albumId, 'drive_file_id' => 'IMG1', 'name' => 'a.jpg', 'is_intern' => 0, 'width' => 1200, 'height' => 900, 'md5' => 'm1', 'file_key' => str_repeat('a', 32), 'status' => GalleryRepository::READY, 'error' => '']);

                $app = TestApp::create($db, new FakeUsers(), [], $this->drive->http(), $this->dir, $settings);
                $this->assertSame(\KompanieApp\Core\Storage\Sql\Migrations::latest(), (new \KompanieApp\Core\Storage\Sql\Migrator($db, $settings))->current(), $driver);
                $row = $db->selectOne('SELECT media, mime, bytes, duration_ms, status FROM {photos} WHERE drive_file_id = ?', ['IMG1']);
                $this->assertSame(['image', '', 0, 0, GalleryRepository::READY], [$row['media'], $row['mime'], (int) $row['bytes'], (int) $row['duration_ms'], $row['status']], $driver);

                // Danach ein Video mit großer Datei (über 4 GB, bigint) und Dauer.
                $db->insert('photos', ['album_id' => $albumId, 'drive_file_id' => 'VID1', 'name' => 'film.mp4', 'md5' => 'v1', 'file_key' => str_repeat('b', 32), 'status' => GalleryRepository::PENDING, 'error' => '', 'media' => 'video', 'mime' => 'video/mp4', 'bytes' => 5000000000, 'duration_ms' => 3600000]);
                $video = $db->selectOne('SELECT bytes, duration_ms FROM {photos} WHERE drive_file_id = ?', ['VID1']);
                $this->assertSame([5000000000, 3600000], [(int) $video['bytes'], (int) $video['duration_ms']], $driver);
                $this->assertSame([2, 1], [(int) $app->gallery()->overview(false)[0]['albums'][0]['count'], $app->gallery()->overview(false)[0]['albums'][0]['video_count']], $driver);
            } finally {
                TestApp::dropTables($db);
            }
        }
    }

    public function testByteRange(): void
    {
        $this->assertSame([0, 99], GalleryService::byteRange(null, 100));
        $this->assertSame([0, 99], GalleryService::byteRange('unsinn', 100));
        $this->assertSame([10, 20], GalleryService::byteRange('bytes=10-20', 100));
        $this->assertSame([10, 99], GalleryService::byteRange('bytes=10-500', 100), 'Ende auf die Größe begrenzt');
        $this->assertSame([10, 20], GalleryService::byteRange('bytes=10-20, 30-40', 100), 'erster Bereich');
        $this->assertSame([90, 99], GalleryService::byteRange('bytes=-10', 100));
        $this->assertSame([0, 99], GalleryService::byteRange('bytes=-500', 100));
        $this->assertNull(GalleryService::byteRange('bytes=100-', 100));
        $this->assertNull(GalleryService::byteRange('bytes=20-10', 100));
        $this->assertSame([5, PHP_INT_MAX], GalleryService::byteRange('bytes=5-', 0), 'Größe unbekannt');
    }

    public function testSameDriveFileTwiceInAlbumIsSyncedOnce(): void
    {
        $gallery = $this->app->gallery();
        $this->app->drive()->saveServiceAccount($this->drive->serviceAccountJson());
        $gallery->setRoot('ROOT');
        $before = $gallery->sync()['photos'];
        $this->drive->tree['A1'][] = $this->drive->tree['A1'][0];
        $stats = $gallery->sync();
        $this->assertSame($before, $stats['photos'], 'doppelte Datei nur einmal');
    }
}
