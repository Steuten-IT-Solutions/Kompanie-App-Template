<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Shortcodes für die Webseite, in den Farben der Kompanie. Namen, Attribute und Aussehen wie im früheren Plugin Kompanie-App.
 *
 * [kompanie_termine anzahl="10"]  Kommende öffentliche Termine aus der App.
 * [kompanie_kalender anzahl="20"] Kommende Termine des internen Kalenders, nur für Angemeldete mit Recht darauf (0: alle).
 * [kompanie_galerie]              Galerie (Jahre → Alben → Bilder).
 * [kompanie_aemter gruppe="…" amt="…"]  Ämter mit Inhabern und Chronik (optional nur eine Gruppe und/oder ein Amt).
 * [kompanie_mitglieder]           Mitglieder (ohne Anwärter) als Bildergalerie (Foto mit Namen, Großansicht beim Antippen).
 */
final class Shortcodes
{
    /** Bild aus der Mediathek (ID) für Personen ohne Foto in [kompanie_mitglieder]; 0 = Anfangsbuchstaben. */
    public const PLACEHOLDER = 'kompanie_verbindung_platzhalter';
    /** Dieselbe Einstellung im früheren Plugin: gilt, bis hier eine gespeichert ist. */
    private const LEGACY_PLACEHOLDER = 'kompanie_app_members_placeholder';

    public static function init(): void
    {
        // Ist das frühere Plugin noch aktiv, behält es seine Shortcodes.
        add_action('init', static function (): void {
            $codes = [
                'kompanie_termine' => static fn (mixed $atts): string => self::events(is_array($atts) ? $atts : []),
                'kompanie_kalender' => static fn (mixed $atts): string => self::calendar(is_array($atts) ? $atts : []),
                'kompanie_galerie' => static fn (): string => self::gallery(),
                'kompanie_aemter' => static fn (mixed $atts): string => self::offices(is_array($atts) ? $atts : []),
                'kompanie_mitglieder' => static fn (): string => self::members(),
            ];
            foreach ($codes as $tag => $render) {
                if (Link::current() !== null && !shortcode_exists($tag)) {
                    add_shortcode($tag, $render);
                }
            }
        }, 20);
    }

    public static function placeholder(): int
    {
        return (int) get_option(self::PLACEHOLDER, get_option(self::LEGACY_PLACEHOLDER, 0));
    }

    /**
     * CSS bei jedem Shortcode mitgeben: Plugins (SEO, Open Graph) rendern Inhalte teils vorab und verwerfen sie; eine „nur
     * einmal“-Ausgabe ginge dann verloren. Doppelt schadet nicht. Schrift in der Textfarbe der Webseite (hell und dunkel
     * lesbar); die Kompaniefarbe nur für Flächen und Leisten. Abstände der Listen mit !important: Themes rücken Listen im
     * Inhalt mit spezifischeren Regeln ein (Astra: .entry-content ul{padding-left:20px}).
     *
     * @param array<mixed> $content
     */
    private static function styles(array $content): string
    {
        return '<style id="kompanie-app-css">
.ka{--ka-primary:' . esc_attr(self::color($content, 'primary')) . ';--ka-accent:' . esc_attr(self::color($content, 'accent')) . ';--ka-line:color-mix(in srgb,currentColor 15%,transparent)}
.ka-termine{list-style:none;margin:0!important;padding:0!important;display:flex;flex-direction:column;gap:12px}
.ka-termin{display:flex;gap:16px;align-items:flex-start;padding:14px 16px;border:1px solid var(--ka-line);border-left:4px solid var(--ka-primary);border-radius:10px}
.ka-datum{flex:none;width:56px;border-radius:8px;overflow:hidden;text-align:center;background:var(--ka-primary);color:#fff;display:flex;flex-direction:column}
.ka-monat{background:rgba(0,0,0,.18);font-size:.72rem;font-weight:700;letter-spacing:.1em;text-transform:uppercase;padding:2px 0}
.ka-tag{font-size:1.5rem;font-weight:700;line-height:1;padding:6px 0 8px}
.ka-text{min-width:0}
.ka-titel{margin:0 0 2px;font-size:1.1rem;line-height:1.3}
.ka-titel a{color:inherit;text-decoration:underline;text-decoration-color:var(--ka-accent);text-underline-offset:3px}.ka-titel a:hover{text-decoration-thickness:2px}
.ka-wann,.ka-ort{font-size:.92rem;opacity:.8}
.ka-beschreibung{margin:6px 0 0;font-size:.95rem}
.ka-jahr{margin:28px 0 12px;font-size:1.4rem;border-bottom:2px solid var(--ka-accent);padding-bottom:4px}
.ka-alben{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:16px}
.ka-album{display:flex;flex-direction:column;text-decoration:none;color:inherit;border:1px solid var(--ka-line);border-radius:10px;overflow:hidden}
.ka-album img,.ka-platzhalter{display:block;width:100%;aspect-ratio:4/3;object-fit:cover;background:rgba(0,0,0,.06);border-bottom:3px solid var(--ka-accent)}
.ka-album-titel{font-weight:700;padding:10px 12px 0}.ka-album-anzahl{font-size:.85rem;opacity:.7;padding:0 12px 10px}
.ka-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}
.ka-foto{display:block;aspect-ratio:1;overflow:hidden;border-radius:6px;background:rgba(0,0,0,.06)}
.ka-foto img{width:100%;height:100%;object-fit:cover;display:block}
.ka-foto-video{position:relative;display:flex;align-items:center;justify-content:center}
.ka-foto-video::after{content:"▶";position:absolute;width:44px;height:44px;border-radius:50%;background:rgba(0,0,0,.55);color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.1rem;padding-left:3px;box-sizing:border-box}
.ka-foto-dauer{position:absolute;right:6px;bottom:6px;background:rgba(0,0,0,.65);color:#fff;font-size:.75rem;padding:1px 6px;border-radius:4px}
.ka-lb video{max-width:96vw;max-height:88vh;background:#000}
.ka-lb-fehler{color:#fff;text-align:center;padding:0 24px}
.ka-lb{position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.92);display:flex;align-items:center;justify-content:center}
.ka-lb img{max-width:96vw;max-height:88vh;object-fit:contain}
.ka-lb button{position:absolute;background:rgba(255,255,255,.15);color:#fff;border:0;border-radius:999px;width:48px;height:48px;font-size:1.6rem;cursor:pointer}
.ka-lb .ka-lb-close{top:16px;right:16px}.ka-lb .ka-lb-prev{left:12px}.ka-lb .ka-lb-next{right:12px}
.ka-lb-count{position:absolute;bottom:14px;left:0;right:0;text-align:center;color:#fff;font-size:.9rem}
.ka-lb-laedt img{visibility:hidden}
.ka-lb-laedt::after{content:"";position:absolute;width:40px;height:40px;border:3px solid rgba(255,255,255,.3);border-top-color:#fff;border-radius:50%;animation:ka-lb-dreh .8s linear infinite}
@keyframes ka-lb-dreh{to{transform:rotate(360deg)}}
@media(prefers-reduced-motion:reduce){.ka-lb-laedt::after{animation:none}}
.ka-gruppe{margin:28px 0 12px;font-size:1.4rem;border-bottom:2px solid var(--ka-accent);padding-bottom:4px}
.ka-aemter{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px;align-items:start}
.ka-amt{border:1px solid var(--ka-line);border-top:4px solid var(--ka-primary);border-radius:10px;padding:14px 16px}
.ka-amt-titel{margin:0 0 10px;font-size:1.1rem}
.ka-inhaber{list-style:none;margin:0!important;padding:0!important;display:flex;flex-direction:column;gap:8px}
.ka-person{display:flex;gap:10px;align-items:center}
.ka-bild{flex:none;width:56px;height:56px;border-radius:50%;object-fit:cover;object-position:50% 0;background:var(--ka-primary);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:.95rem}
.ka-name{font-weight:700}.ka-klein{display:block;font-size:.85rem;opacity:.75}
.ka-chronik{margin-top:10px}.ka-chronik summary{cursor:pointer;font-size:.92rem}
.ka-chronik ol{list-style:none;margin:8px 0 0;padding:0 0 0 12px;border-left:2px solid var(--ka-accent);display:flex;flex-direction:column;gap:6px;font-size:.92rem}
.ka-jahre{font-weight:700;margin-right:6px}
.ka-mitglieder{list-style:none;margin:0!important;padding:0!important;display:grid;grid-template-columns:repeat(8,minmax(0,1fr));gap:8px}
@media(max-width:976px){.ka-mitglieder{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:767px){.ka-mitglieder{grid-template-columns:repeat(2,minmax(0,1fr))}}
.ka-mitglied{position:relative;margin:0!important;overflow:hidden;box-shadow:0 18px 40px -10px rgba(0,0,0,.2);transition:box-shadow .2s}
.ka-mitglied:hover,.ka-mitglied:focus-within{box-shadow:none}
.ka-mitglied a{display:block;color:inherit}
.ka-mitglied img,.ka-mitglied-leer{display:block;width:100%;height:auto;aspect-ratio:2/3;object-fit:cover}
.ka-mitglied-leer{display:flex;align-items:center;justify-content:center;background:var(--ka-primary);color:#fff;font-size:2rem;font-weight:700}
.ka-mitglied-name{position:absolute;left:0;right:0;bottom:0;padding:8px;background:rgba(0,0,0,.75);color:#fff;text-align:center;line-height:1.3}
</style>';
    }

    /** @param array<mixed> $content */
    private static function color(array $content, string $which): string
    {
        return (string) sanitize_hex_color((string) ($content['colors'][$which] ?? '')) ?: '#444444';
    }

    /**
     * Großansicht. Das Skript schützt sich selbst vor doppelter Ausführung (window.kaLightbox). Erst erscheint das Bild
     * hinter href, data-ka-original (Originalauflösung) wird nachgeladen und ersetzt es, sobald es ganz da ist. Mit
     * data-ka-video ein Video (href ist dann seine Adresse, data-ka-poster das Vorschaubild); Wischen auf dem Video
     * blättert nicht (dort bedient man den Player). Beim Blättern zeigt der Browser das alte Bild, bis das neue geladen
     * ist; solange blendet ka-lb-laedt es aus und zeigt einen Kreis, damit Bild und Name immer zusammenpassen. Das
     * vorherige und das nächste Bild lädt das Skript vorab.
     */
    private static function lightbox(): string
    {
        return '<script>
(function(){if(window.kaLightbox)return;window.kaLightbox=1;
document.addEventListener("click",function(e){var a=e.target.closest("[data-ka-lightbox]");if(!a)return;e.preventDefault();
var g=a.getAttribute("data-ka-lightbox"),links=[].slice.call(document.querySelectorAll("[data-ka-lightbox]")).filter(function(l){return l.getAttribute("data-ka-lightbox")===g}),i=links.indexOf(a);
var box=document.createElement("div");box.className="ka-lb";box.setAttribute("role","dialog");box.setAttribute("aria-modal","true");
box.innerHTML="<img alt=\"\"><video controls playsinline preload=\"metadata\" hidden></video><p class=\"ka-lb-fehler\" hidden>Dieses Video kann dein Browser nicht abspielen.</p><button class=\"ka-lb-close\" aria-label=\"Schließen\">✕</button><button class=\"ka-lb-prev\" aria-label=\"Vorheriges Bild\">‹</button><button class=\"ka-lb-next\" aria-label=\"Nächstes Bild\">›</button><div class=\"ka-lb-count\"></div>";
var img=box.querySelector("img"),vid=box.querySelector("video"),err=box.querySelector(".ka-lb-fehler"),cnt=box.querySelector(".ka-lb-count");
vid.onerror=function(){if(vid.getAttribute("src")){vid.hidden=true;err.hidden=false;}};
img.onload=img.onerror=function(){box.classList.remove("ka-lb-laedt");};
function show(n){i=(n+links.length)%links.length;var l=links[i],o=l.getAttribute("data-ka-original"),v=l.hasAttribute("data-ka-video");var t=l.getAttribute("data-ka-titel");
vid.pause();err.hidden=true;img.hidden=v;vid.hidden=!v;
box.classList.remove("ka-lb-laedt");
if(v){img.removeAttribute("src");vid.poster=l.getAttribute("data-ka-poster")||"";vid.src=l.href;}else{vid.removeAttribute("src");vid.load();box.classList.add("ka-lb-laedt");img.src=l.href;img.alt=t||"";if(img.complete&&img.naturalWidth)box.classList.remove("ka-lb-laedt");}
cnt.textContent=(t?t+" · ":"")+(i+1)+" / "+links.length;
if(o&&!v){var big=new Image();big.onload=function(){if(links[i]===l)img.src=o;};big.src=o;}
if(links.length>1)[i+1,i-1+links.length].forEach(function(n){var q=links[n%links.length];if(!q.hasAttribute("data-ka-video"))new Image().src=q.href;});}
function close(){document.removeEventListener("keydown",key);vid.pause();box.remove();a.focus();}
function key(ev){if(ev.key==="Escape")close();if(ev.key==="ArrowLeft")show(i-1);if(ev.key==="ArrowRight")show(i+1);}
box.addEventListener("click",function(ev){if(ev.target===box||ev.target.classList.contains("ka-lb-close"))close();});
box.querySelector(".ka-lb-prev").onclick=function(){show(i-1)};box.querySelector(".ka-lb-next").onclick=function(){show(i+1)};
var x0=null;box.addEventListener("touchstart",function(ev){x0=ev.target===vid?null:ev.touches[0].clientX},{passive:true});
box.addEventListener("touchend",function(ev){if(x0===null)return;var dx=ev.changedTouches[0].clientX-x0;if(Math.abs(dx)>40)show(dx<0?i+1:i-1);x0=null;});
document.addEventListener("keydown",key);document.body.appendChild(box);show(i);box.querySelector(".ka-lb-close").focus();});})();
</script>';
    }

    private static function unavailable(string $text): string
    {
        return '<p>' . esc_html($text) . '</p>';
    }

    /** @param array<mixed> $atts */
    private static function events(array $atts): string
    {
        $limit = max(1, min(100, (int) ($atts['anzahl'] ?? 10)));
        $content = Content::shared('events', ['limit' => $limit]);
        if ($content === null) {
            return self::unavailable('Die Termine sind gerade nicht erreichbar.');
        }
        if (!$content['visible']) {
            return '';
        }
        $html = '';
        foreach ($content['events'] as $ev) {
            $start = new \DateTimeImmutable($ev['start_date'], wp_timezone());
            $html .= self::event($ev, $start->getTimestamp(), self::when($ev), (string) $ev['description'], wp_timezone());
        }
        return self::eventList($content, $html);
    }

    /**
     * Interner Kalender: Hier zählt die angemeldete Person, nicht Gast. Ohne Anmeldung ein Hinweis, angemeldet ohne das Recht
     * nichts. DONOTCACHEPAGE bittet Seiten-Cache-Plugins, die Seite nicht für alle zu speichern.
     *
     * @param array<mixed> $atts
     */
    private static function calendar(array $atts): string
    {
        self::noPageCache();
        $content = Content::personal('calendar');
        if ($content === null) {
            return self::unavailable('Der Kalender ist gerade nicht erreichbar.');
        }
        if (!$content['visible']) {
            return $content['enabled'] && !is_user_logged_in() ? self::styles($content) . '<p class="ka">Die internen Termine siehst du, wenn du angemeldet bist.</p>' : '';
        }
        if (!$content['available']) {
            return self::styles($content) . '<p class="ka">Der Kalender ist gerade nicht erreichbar.</p>';
        }
        // 0: alle kommenden Termine (der Kalender reicht etwa ein Jahr voraus).
        $limit = max(0, (int) ($atts['anzahl'] ?? 20));
        // Zeiten gelten in der Zeitzone der App: Die von WordPress steht oft noch auf UTC, dann stünde der Termin falsch da.
        $tz = timezone_open((string) $content['timezone']) ?: wp_timezone();
        $today = (new \DateTimeImmutable('today', $tz))->getTimestamp();
        $events = array_values(array_filter($content['events'], static fn (array $ev): bool => self::calendarRange($ev, $tz)[1] >= $today));
        $html = '';
        foreach ($limit > 0 ? array_slice($events, 0, $limit) : $events as $ev) {
            // Beschreibungen aus Google Kalender können HTML enthalten: als Text zeigen.
            $description = trim(wp_strip_all_tags(str_ireplace(['<br>', '<br/>', '<br />'], "\n", (string) ($ev['description'] ?? ''))));
            $html .= self::event($ev, self::calendarRange($ev, $tz)[0], self::calendarWhen($ev, $tz), $description, $tz);
        }
        return self::eventList($content, $html);
    }

    /** @param array<mixed> $content */
    private static function eventList(array $content, string $items): string
    {
        return self::styles($content) . ($items === '' ? '<p class="ka">Derzeit sind keine Termine eingetragen.</p>' : '<ol class="ka ka-termine">' . $items . '</ol>');
    }

    /** @param array<mixed> $ev */
    private static function event(array $ev, int $start, string $when, string $description, \DateTimeZone $tz): string
    {
        $title = esc_html((string) $ev['title']);
        $url = (string) ($ev['url'] ?? '');
        if ($url !== '') {
            $external = !str_starts_with($url, home_url());
            $title = sprintf('<a href="%s"%s>%s</a>', esc_url($url), $external ? ' target="_blank" rel="noopener"' : '', $title);
        }
        $location = (string) ($ev['location'] ?? '');
        return '<li class="ka-termin">'
            . sprintf('<div class="ka-datum" aria-hidden="true"><span class="ka-monat">%s</span><span class="ka-tag">%s</span></div>', esc_html((string) wp_date('M', $start, $tz)), esc_html((string) wp_date('j', $start, $tz)))
            . '<div class="ka-text"><h4 class="ka-titel">' . $title . '</h4><div class="ka-wann">' . esc_html($when) . '</div>'
            . ($location !== '' ? '<div class="ka-ort">' . esc_html('Ort: ' . $location) . '</div>' : '')
            . ($description !== '' ? '<p class="ka-beschreibung">' . nl2br(esc_html($description)) . '</p>' : '')
            . '</div></li>';
    }

    /**
     * Beginn und (inklusives) Ende eines Termins des internen Kalenders als Zeitstempel. Ganztägige Termine haben ein
     * Datum; Google und iCal liefern das Ende exklusiv (Tag danach), daher einen Tag abziehen.
     *
     * @param array<mixed> $ev
     * @return array{0: int, 1: int}
     */
    private static function calendarRange(array $ev, \DateTimeZone $tz): array
    {
        $startText = (string) $ev['start'];
        $endText = (string) ($ev['end'] ?? '') !== '' ? (string) $ev['end'] : $startText;
        if (!empty($ev['all_day'])) {
            $start = new \DateTimeImmutable(substr($startText, 0, 10), $tz);
            $end = new \DateTimeImmutable(substr($endText, 0, 10), $tz);
            if ($end > $start) {
                $end = $end->modify('-1 day');
            }
            return [$start->getTimestamp(), $end->setTime(23, 59, 59)->getTimestamp()];
        }
        $start = (new \DateTimeImmutable($startText, $tz))->getTimestamp();
        return [$start, max($start, (new \DateTimeImmutable($endText, $tz))->getTimestamp())];
    }

    /**
     * Zeit eines Termins des internen Kalenders: „Sa., 27. Juni 2027 · 19:00–23:00 Uhr“, „25.–28. Juni 2027“.
     *
     * @param array<mixed> $ev
     */
    private static function calendarWhen(array $ev, \DateTimeZone $tz): string
    {
        [$start, $end] = self::calendarRange($ev, $tz);
        $day = static fn (int $t): string => rtrim(wp_date('D', $t, $tz), '.') . '., ' . wp_date('j. F Y', $t, $tz);
        $sameDay = wp_date('Y-m-d', $start, $tz) === wp_date('Y-m-d', $end, $tz);
        if (!empty($ev['all_day'])) {
            if ($sameDay) {
                return $day($start);
            }
            $sameMonth = wp_date('Y-m', $start, $tz) === wp_date('Y-m', $end, $tz);
            return ($sameMonth ? wp_date('j.', $start, $tz) : wp_date('j. F', $start, $tz)) . '–' . wp_date('j. F Y', $end, $tz);
        }
        $time = static fn (string $t): string => $t . ' Uhr';
        if ($end <= $start) {
            return $day($start) . ' · ' . $time(wp_date('H:i', $start, $tz));
        }
        return $sameDay
            ? $day($start) . ' · ' . $time(wp_date('H:i', $start, $tz) . '–' . wp_date('H:i', $end, $tz))
            : $day($start) . ', ' . $time(wp_date('H:i', $start, $tz)) . ' – ' . $day($end) . ', ' . $time(wp_date('H:i', $end, $tz));
    }

    /**
     * „Sa., 27. Juni 2027 · 19:00–23:00 Uhr“ bzw. „25.–28. Juni 2027“.
     *
     * @param array<mixed> $ev
     */
    private static function when(array $ev): string
    {
        $tz = wp_timezone();
        $start = (new \DateTimeImmutable($ev['start_date'], $tz))->getTimestamp();
        // Manche Sprachen kürzen den Wochentag schon mit Punkt ab (de_DE: „So.“); dann keinen zweiten anhängen.
        $text = rtrim(wp_date('D', $start), '.') . '., ' . wp_date('j. F Y', $start);
        if ($ev['end_date']) {
            $end = (new \DateTimeImmutable($ev['end_date'], $tz))->getTimestamp();
            $same = wp_date('Y-m', $start) === wp_date('Y-m', $end);
            $text = ($same ? wp_date('j.', $start) : wp_date('j. F', $start)) . '–' . wp_date('j. F Y', $end);
        }
        if ($ev['start_time']) {
            $text .= ' · ' . $ev['start_time'] . ($ev['end_time'] ? '–' . $ev['end_time'] : '') . ' Uhr';
        }
        return $text;
    }

    private static function gallery(): string
    {
        if (is_user_logged_in()) {
            self::noPageCache();
        }
        $albumId = isset($_GET['album']) && is_string($_GET['album']) ? absint($_GET['album']) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- reine Navigation
        $content = $albumId > 0 ? Content::viewer('album', ['id' => $albumId]) : Content::viewer('gallery');
        if ($content === null) {
            return self::unavailable('Die Galerie ist gerade nicht erreichbar.');
        }
        if (!$content['visible']) {
            return '';
        }
        return self::styles($content) . ($albumId > 0 ? self::album($content['album']) : self::years($content['years']));
    }

    /** @param array<mixed>|null $album */
    private static function album(?array $album): string
    {
        $back = '<a href="' . esc_url(remove_query_arg('album')) . '">‹ Zur Galerie</a></p>';
        if ($album === null) {
            return '<p class="ka">' . $back . '<p>Dieses Album gibt es nicht (mehr).</p>';
        }
        $html = self::lightbox() . '<div class="ka"><p>' . $back . '<h2>' . esc_html($album['title']) . ' <small>' . esc_html((string) $album['year']) . '</small></h2><div class="ka-grid">';
        foreach ($album['photos'] as $ph) {
            if ($ph['type'] === 'video') {
                // Ohne Skript öffnet der Link das Video direkt im Browser.
                $duration = (int) $ph['duration'];
                $html .= sprintf(
                    '<a class="ka-foto ka-foto-video" href="%s" data-ka-lightbox data-ka-video data-ka-poster="%s" aria-label="%s">%s%s</a>',
                    esc_url($ph['video']),
                    esc_url($ph['large']),
                    esc_attr('Video: ' . $album['title']),
                    $ph['thumb'] !== '' ? '<img src="' . esc_url($ph['thumb']) . '" alt="" loading="lazy" width="400" height="400" />' : '',
                    $duration > 0 ? '<span class="ka-foto-dauer">' . esc_html(sprintf('%d:%02d', intdiv($duration, 60), $duration % 60)) . '</span>' : '',
                );
                continue;
            }
            $html .= sprintf(
                '<a class="ka-foto" href="%s" data-ka-lightbox data-ka-original="%s"><img src="%s" alt="%s" loading="lazy" width="400" height="400" /></a>',
                esc_url($ph['large']),
                esc_url($ph['original']),
                esc_url($ph['thumb']),
                esc_attr($album['title']),
            );
        }
        return $html . '</div></div>';
    }

    /** @param array<mixed> $years */
    private static function years(array $years): string
    {
        if ($years === []) {
            return '<p class="ka">Noch keine Bilder in der Galerie.</p>';
        }
        $html = '<div class="ka">';
        foreach ($years as $year) {
            $html .= '<h2 class="ka-jahr">' . esc_html((string) $year['year']) . '</h2><div class="ka-alben">';
            foreach ($year['albums'] as $al) {
                $html .= sprintf(
                    '<a class="ka-album" href="%s">%s<span class="ka-album-titel">%s</span><span class="ka-album-anzahl">%s</span></a>',
                    esc_url(add_query_arg('album', (int) $al['id'])),
                    $al['cover'] ? '<img src="' . esc_url($al['cover']) . '" alt="" loading="lazy" />' : '<span class="ka-platzhalter"></span>',
                    esc_html($al['title']),
                    esc_html(self::mediaCount((int) $al['count'], (int) $al['video_count'])),
                );
            }
            $html .= '</div>';
        }
        return $html . '</div>';
    }

    /** „3 Bilder · 1 Video“ */
    private static function mediaCount(int $count, int $videos): string
    {
        $images = $count - $videos;
        $parts = [];
        if ($images > 0 || $videos === 0) {
            $parts[] = $images === 1 ? '1 Bild' : "$images Bilder";
        }
        if ($videos > 0) {
            $parts[] = $videos === 1 ? '1 Video' : "$videos Videos";
        }
        return implode(' · ', $parts);
    }

    /** @param array<mixed> $atts */
    private static function offices(array $atts): string
    {
        $content = Content::shared('offices');
        if ($content === null) {
            return self::unavailable('Die Ämter sind gerade nicht erreichbar.');
        }
        if (!$content['visible']) {
            return '';
        }
        $wanted = mb_strtolower(self::attribute($atts, 'gruppe'));
        $wantedOffice = mb_strtolower(self::attribute($atts, 'amt'));
        $groups = [];
        foreach ($content['groups'] as $g) {
            if ($wanted === '' || mb_strtolower($g['title']) === $wanted) {
                $groups[$g['id']] = $g['title'];
            }
        }
        $byGroup = [];
        foreach ($content['offices'] as $o) {
            if ($wantedOffice !== '' && mb_strtolower($o['title']) !== $wantedOffice) {
                continue;
            }
            if ($o['group_id'] === null ? $wanted === '' : isset($groups[$o['group_id']])) {
                $byGroup[$o['group_id'] ?? 0][] = $o;
            }
        }
        if ($byGroup === []) {
            return self::styles($content) . '<p class="ka">Noch keine Ämter eingetragen.</p>';
        }
        $html = self::styles($content) . '<div class="ka">';
        // Überschrift nur, wenn mehrere Gruppen erscheinen; mit gruppe="…" oder amt="…" steht sie meist schon auf der Seite.
        foreach ($byGroup as $groupId => $offices) {
            if (count($byGroup) > 1) {
                $html .= '<h3 class="ka-gruppe">' . esc_html($groups[$groupId] ?? 'Weitere Ämter') . '</h3>';
            }
            $html .= '<div class="ka-aemter">' . implode('', array_map([self::class, 'office'], $offices)) . '</div>';
        }
        return $html . '</div>';
    }

    /**
     * Wert eines Attributs. Typografische Anführungszeichen (gruppe=„…“ bzw. ”…”, z. B. aus Word oder dem Editor) erkennt
     * WordPress nicht als Anführungszeichen: Sie landen im Wert, und ein Leerzeichen teilt ihn (der Rest kommt als
     * Attribute ohne Namen direkt dahinter). Deshalb wieder zusammensetzen und die Zeichen entfernen.
     *
     * @param array<int|string, mixed> $atts
     */
    private static function attribute(array $atts, string $name): string
    {
        $value = '';
        $collecting = false;
        foreach ($atts as $k => $v) {
            if ($k === $name) {
                $value = (string) $v;
                $collecting = true;
            } elseif (is_int($k) && $collecting) {
                $value .= ' ' . $v;
            } else {
                $collecting = false;
            }
        }
        return trim((string) preg_replace('/^[\s"\'\p{Pi}\p{Pf}„‚]+|[\s"\'\p{Pi}\p{Pf}„‚]+$/u', '', $value));
    }

    /**
     * Ein Amt: laufende Amtszeiten (sonst die letzte) mit Fotos, darunter die übrigen als aufklappbare Chronik.
     *
     * @param array<mixed> $o
     */
    private static function office(array $o): string
    {
        $current = array_values(array_filter($o['terms'], static fn (array $t): bool => $t['current']));
        $shown = $current !== [] ? $current : array_slice($o['terms'], 0, 1);
        $rest = array_slice($o['terms'], count($shown));
        $html = '<section class="ka-amt"><h4 class="ka-amt-titel">' . esc_html($o['title']) . '</h4>';
        if ($shown === []) {
            return $html . '<p class="ka-klein">Noch nicht besetzt.</p></section>';
        }
        $html .= '<ul class="ka-inhaber">';
        foreach ($shown as $t) {
            foreach ($t['holders'] as $h) {
                $html .= '<li class="ka-person">' . self::photo($h['name'], $h['photo'], 56)
                    . '<span><span class="ka-name">' . esc_html($h['name']) . '</span>'
                    . ($h['companions'] !== [] ? '<span class="ka-klein">' . esc_html('mit ' . self::names($h['companions'])) . '</span>' : '')
                    . '<span class="ka-klein">' . esc_html(self::termYears($t)) . ($t['note'] !== '' ? ' · ' . esc_html($t['note']) : '') . '</span></span></li>';
            }
        }
        $html .= '</ul>';
        if ($rest !== []) {
            $html .= '<details class="ka-chronik"><summary>' . esc_html('Chronik seit ' . min(array_column($o['terms'], 'start_year'))) . '</summary><ol>';
            foreach ($rest as $t) {
                $names = implode(', ', array_map(static fn (array $h): string => $h['name'] . ($h['companions'] !== [] ? ' mit ' . self::names($h['companions']) : ''), $t['holders']));
                $html .= '<li><span class="ka-jahre">' . esc_html(self::termYears($t)) . '</span>' . esc_html($names)
                    . ($t['note'] !== '' ? '<span class="ka-klein">' . esc_html($t['note']) . '</span>' : '') . '</li>';
            }
            $html .= '</ol></details>';
        }
        return $html . '</section>';
    }

    /**
     * „Laura“ bzw. „Laura und Max“
     *
     * @param array<mixed> $names
     */
    private static function names(array $names): string
    {
        $last = (string) array_pop($names);
        return $names === [] ? $last : implode(', ', $names) . ' und ' . $last;
    }

    /**
     * „2007–2020“, „seit 2020“ (läuft), „2025“ (einzelnes Jahr).
     *
     * @param array<mixed> $t
     */
    private static function termYears(array $t): string
    {
        if ($t['kind'] === 'point' || $t['end_year'] === $t['start_year']) {
            return (string) $t['start_year'];
        }
        return $t['end_year'] === null ? 'seit ' . $t['start_year'] : $t['start_year'] . '–' . $t['end_year'];
    }

    /** Wie eine Bildergalerie: Fotos im Hochformat mit dem Namen als Balken, Großansicht beim Antippen. */
    private static function members(): string
    {
        if (is_user_logged_in()) {
            self::noPageCache();
        }
        $content = Content::viewer('members');
        if ($content === null) {
            return self::unavailable('Die Mitglieder sind gerade nicht erreichbar.');
        }
        if (!$content['visible']) {
            return '';
        }
        $members = $content['members'];
        if ($members === []) {
            return self::styles($content) . '<p class="ka">Noch keine Mitglieder eingetragen.</p>';
        }
        $collator = class_exists(\Collator::class) ? new \Collator('de_DE') : null;
        usort($members, static fn (array $a, array $b): int => $collator !== null ? (int) $collator->compare($a['name'], $b['name']) : strcasecmp($a['name'], $b['name']));
        $placeholder = self::placeholderImage();
        $html = self::styles($content) . self::lightbox() . '<ul class="ka ka-mitglieder">';
        foreach ($members as $m) {
            $caption = '<span class="ka-mitglied-name">' . esc_html($m['name']) . '</span>';
            if ($m['medium'] !== null && $m['large'] !== null) {
                // Alte Fotos ohne größere Fassung: ohne srcset (dieselbe Datei, keine falsche Breite).
                $srcset = $m['large'] !== $m['medium']
                    ? sprintf(' srcset="%1$s 320w, %2$s 683w" sizes="(min-width: 977px) 13vw, (min-width: 768px) 33vw, 50vw"', esc_url($m['medium']), esc_url($m['large']))
                    : '';
                $html .= sprintf(
                    '<li class="ka-mitglied"><a href="%1$s" data-ka-lightbox="mitglieder" data-ka-original="%5$s" data-ka-titel="%2$s"><img src="%3$s"%6$s alt="%2$s" loading="lazy" width="320" height="480" />%4$s</a></li>',
                    esc_url($m['large']),
                    esc_attr($m['name']),
                    esc_url($m['medium']),
                    $caption,
                    esc_url($m['original'] ?? $m['large']),
                    $srcset,
                );
            } else {
                // Ohne Großansicht: Das Platzhalterbild zeigt nicht die Person.
                $html .= '<li class="ka-mitglied">' . ($placeholder !== '' ? $placeholder : '<span class="ka-mitglied-leer" aria-hidden="true">' . esc_html(self::initials($m['name'])) . '</span>') . $caption . '</li>';
            }
        }
        return $html . '</ul>';
    }

    /** Leer ohne Einstellung oder wenn das Bild nicht mehr in der Mediathek ist; dann bleiben die Anfangsbuchstaben. */
    private static function placeholderImage(): string
    {
        $id = self::placeholder();
        if ($id <= 0 || !wp_attachment_is_image($id)) {
            return '';
        }
        return wp_get_attachment_image($id, 'medium_large', false, [
            'class' => 'ka-mitglied-platzhalter',
            'alt' => '',
            'loading' => 'lazy',
            'sizes' => '(min-width: 977px) 13vw, (min-width: 768px) 33vw, 50vw',
        ]);
    }

    private static function noPageCache(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
    }

    /** Foto rund (Hochformat oben ausgerichtet), ohne Foto die Initialen auf der Kompaniefarbe. */
    private static function photo(string $name, ?string $url, int $size): string
    {
        if ($url) {
            return sprintf('<img class="ka-bild" src="%s" alt="" loading="lazy" width="%2$d" height="%2$d" />', esc_url($url), $size);
        }
        return '<span class="ka-bild" aria-hidden="true">' . esc_html(self::initials($name)) . '</span>';
    }

    private static function initials(string $name): string
    {
        $initials = '';
        foreach (array_slice(preg_split('/\s+/u', trim($name)) ?: [], 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        return $initials;
    }
}
