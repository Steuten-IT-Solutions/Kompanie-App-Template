<?php
/**
 * Beispieldaten für vergleich.sh, angelegt mit dem bisherigen Plugin (wp eval-file). Schreibt danach die Sicherung, mit der
 * die App umzieht.
 */

use KompanieApp\Core\Domain\CalendarService;
use KompanieApp\Core\Domain\Features;
use KompanieApp\WordPress\Plugin;
use KompanieApp\WordPress\Shortcodes;
use KompanieApp\WordPress\WpBackup;

$app = Plugin::app();
$app->features()->update(array_fill_keys(Features::keys(), true));
$user = static function (string $login, string $name, string $role) use ($app): int {
    [$first, $last] = explode(' ', $name, 2);
    $id = $app->users->create($first, $last, $login, "$login@example.com", "$login-passwort", $role);
    return $id;
};
$member = $user('mia', 'Mia Musterfrau', 'member');
$user('otto', 'Otto Ohnebild', 'member');
$user('gabi', 'Gabi Gast', 'guest');
$hidden = $user('vera', 'Vera Verborgen', 'member');
wp_set_current_user(1);

$app->guestHidden()->setFor($app->authContext->currentUser(), [$hidden], true);

$im = imagecreatetruecolor(1500, 2250);
imagefilledrectangle($im, 0, 0, 1499, 2249, (int) imagecolorallocate($im, 20, 90, 160));
ob_start();
imagejpeg($im);
$jpeg = (string) ob_get_clean();
$app->memberPhotos()->upload($app->authContext->currentUser(), $member, ['name' => 'mia.jpg', 'data' => base64_encode($jpeg)]);

$tz = wp_timezone();
$day = static fn (int $n): string => (new DateTimeImmutable("today +$n days", $tz))->format('Y-m-d');
$post = static function (string $path, array $body): void {
    $request = new WP_REST_Request('POST', '/kompanie-app/v1' . $path);
    $request->set_header('Content-Type', 'application/json');
    $request->set_body((string) wp_json_encode($body));
    $response = rest_do_request($request);
    if ($response->get_status() !== 201) {
        throw new RuntimeException($path . ': ' . wp_json_encode($response->get_data()));
    }
};
$post('/events', ['title' => 'Sommerfest & mehr', 'start_date' => $day(3), 'end_date' => $day(5), 'location' => 'Festplatz', 'url' => 'https://example.org/fest', 'description' => "Erste Zeile\nZweite <Zeile>"]);
$post('/events', ['title' => 'Vereinsabend', 'start_date' => $day(8), 'start_time' => '19:00', 'end_time' => '23:00', 'url' => home_url('/abend')]);
$app->settings->set(CalendarService::SOURCE_SETTING, 'app');
$post('/calendar/entries', ['title' => 'Vorstandssitzung', 'start_date' => $day(4), 'start_time' => '19:00', 'end_time' => '21:00', 'location' => 'Vereinsheim']);
$post('/calendar/entries', ['title' => 'Fahrt', 'start_date' => $day(40), 'end_date' => $day(43)]);
$post('/calendar/entries', ['title' => 'Vorbei', 'start_date' => $day(-1)]);

$offices = $app->offices();
$groupA = $offices->createGroup('Kompanie');
$groupB = $offices->createGroup('Verein');
$a = $offices->createOffice(['title' => 'Kapitän', 'group_id' => $groupA['id']]);
$b = $offices->createOffice(['title' => 'Vorsitz', 'group_id' => $groupB['id']]);
$offices->createOffice(['title' => 'Unbesetzt', 'group_id' => null]);
$offices->createTerm($a['id'], ['start_year' => 1980, 'end_year' => 1990, 'holders' => [['name' => 'Früher Mal']]]);
$offices->createTerm($a['id'], ['start_year' => 2020, 'holders' => [['user_id' => $member]], 'note' => 'mit Zusatz']);
$offices->createTerm($b['id'], ['kind' => 'point', 'start_year' => 2018, 'holders' => [['name' => 'Frei Name']]]);

// Galerie aus dem simulierten Google Drive, wie in scripts/setup-test-wp.sh
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $pem);
$app->drive()->saveServiceAccount((string) wp_json_encode(['client_email' => 'test@example.iam.gserviceaccount.com', 'private_key' => $pem]));
$app->gallery()->setRoot('TESTROOT');
$app->gallery()->sync();
$app->gallery()->processPending(60);

// Platzhalterbild aus der Mediathek
require_once ABSPATH . 'wp-admin/includes/image.php';
$file = wp_upload_dir()['path'] . '/platzhalter.png';
imagepng(imagecreatetruecolor(400, 600), $file);
$attachment = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Platzhalter', 'post_status' => 'inherit'], $file);
wp_update_attachment_metadata($attachment, wp_generate_attachment_metadata($attachment, $file));
$app->settings->set(Shortcodes::MEMBERS_PLACEHOLDER, $attachment);

// Fertige öffentliche Bilder liegen als Datei unter ihrem Schlüssel: für den Vergleich der Adressen
$files = [];
foreach ($app->db->select('SELECT id, file_key FROM {photos}') as $row) {
    $files[(string) $row['file_key']] = (int) $row['id'];
}
file_put_contents(getenv('VERGLEICH') . '/bilder.json', (string) json_encode($files, JSON_THROW_ON_ERROR));

// Beiträge für die News, auch in zwei Sprachen (Nachbildung von Polylang)
$app->settings->set('languages', 'de,en');
$write = static fn (string $title, int $days, array $more = []): int => wp_insert_post($more + [
    'post_title' => $title, 'post_content' => "<!-- wp:paragraph --><p>Inhalt von <b>$title</b> &amp; mehr.</p><!-- /wp:paragraph -->", 'post_status' => 'publish',
    'post_date' => (new DateTimeImmutable("-$days days", $tz))->format('Y-m-d H:i:s'),
]);
$german = $write('Zeltfest „groß“', 2, ['post_excerpt' => 'Eigener Auszug &amp; kurz']);
set_post_thumbnail($german, $attachment);
$english = $write('Big fair', 2);
$only = $write('Nur auf Deutsch', 3);
$write('Ohne Sprache', 4);
$write('Mit Kennwort', 5, ['post_password' => 'geheim']);
$write('Entwurf', 6, ['post_status' => 'draft']);
update_option('test_polylang', ['lang' => [$german => 'de', $english => 'en', $only => 'de'], 'groups' => [['de' => $german, 'en' => $english]]]);
file_put_contents(getenv('VERGLEICH') . '/beitraege.json', (string) json_encode([$german, $english, $only]));

$backup = new WpBackup($app->db, KOMPANIE_APP_VERSION, $app->config->name(), $app->files);
file_put_contents(getenv('VERGLEICH') . '/sicherung.json', (string) json_encode($backup->export(), JSON_THROW_ON_ERROR));
