<?php
/**
 * Rendert alle Shortcodes und holt die News für einen Gast, ein Mitglied und ein Gast-Konto (wp eval-file, von vergleich.sh vor und nach dem
 * Umzug). $args[0]: vorher oder nachher.
 */

$out = [];
$render = static function (string $title, string $code, int $album = 0) use (&$out): void {
    foreach ([0 => 'Besucher', get_user_by('login', 'mia')->ID => 'Mitglied', get_user_by('login', 'gabi')->ID => 'Gast-Konto', 1 => 'Administrator'] as $id => $who) {
        wp_set_current_user($id);
        $_GET['album'] = (string) $album;
        $out["$title ($who)"] = do_shortcode($code);
    }
};
foreach ([
    '[kompanie_termine]', '[kompanie_termine anzahl="1"]', '[kompanie_kalender]', '[kompanie_kalender anzahl="1"]', '[kompanie_kalender anzahl="0"]',
    '[kompanie_galerie]', '[kompanie_aemter]', '[kompanie_aemter gruppe="kompanie"]', '[kompanie_aemter gruppe=”Verein”]', '[kompanie_aemter amt="Vorsitz"]',
    '[kompanie_aemter gruppe="Verein" amt="Kapitän"]', '[kompanie_mitglieder]',
] as $code) {
    $render($code, $code);
}
for ($album = 1; $album <= 4; $album++) {
    $render("Album $album", '[kompanie_galerie]', $album);
}
// News in der App: vorher aus dem Plugin, nachher von der eigenständigen App
$news = static function (string $path, string $lang): string {
    if (class_exists(KompanieApp\WordPress\Plugin::class)) {
        wp_set_current_user(0);
        $res = KompanieApp\WordPress\Plugin::app()->api()->handle(new KompanieApp\Core\Http\Request('GET', $path, locale: $lang));
        return $res->status . ' ' . wp_json_encode($res->data);
    }
    $res = wp_remote_get(getenv('APP_URL') . 'index.php?r=/api/v1' . $path, ['headers' => ['X-Kompanie-Lang' => $lang], 'timeout' => 20]);
    return is_wp_error($res) ? $res->get_error_message() : wp_remote_retrieve_response_code($res) . ' ' . wp_json_encode(json_decode(wp_remote_retrieve_body($res), true));
};
foreach (['de', 'en'] as $lang) {
    $out["News ($lang)"] = $news('/news', $lang);
    foreach (json_decode((string) file_get_contents(getenv('VERGLEICH') . '/beitraege.json'), true) as $i => $id) {
        $out["Beitrag $i ($lang)"] = $news("/news/$id", $lang);
    }
}
file_put_contents(getenv('VERGLEICH') . '/' . $args[0] . '.json', (string) json_encode($out, JSON_THROW_ON_ERROR));
