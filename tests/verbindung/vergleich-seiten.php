<?php
/**
 * Rendert alle Shortcodes für einen Gast, ein Mitglied und ein Gast-Konto (wp eval-file, von vergleich.sh vor und nach dem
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
file_put_contents(getenv('VERGLEICH') . '/' . $args[0] . '.json', (string) json_encode($out, JSON_THROW_ON_ERROR));
