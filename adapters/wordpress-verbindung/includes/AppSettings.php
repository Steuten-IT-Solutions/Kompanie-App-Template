<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/**
 * Einstellungen der App auf der Seite Einstellungen → Kompanie-Verbindung: Wartungsmodus, Bereiche, Google-Zugang, Kalender
 * und Galerie, dazu das Platzhalterbild der Mitgliederliste. Gespeichert wird alles außer diesem Bild in der App (Api), mit
 * den Rechten des angemeldeten Administrators.
 */
final class AppSettings
{
    private const CONTINUE = 'kompanie_verbindung_weiter_';

    /**
     * Aktion eines Formulars ausführen.
     *
     * @param array<mixed> $post ohne Schrägstriche von WordPress
     * @return array{0: string, 1: string}|null Meldung und Abschnitt der Seite; null: nicht für diese Klasse
     * @throws \RuntimeException mit der Meldung für den Admin
     */
    public static function handle(string $do, array $post): ?array
    {
        $text = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        switch ($do) {
            case 'maintenance':
                $on = !isset($post['off']);
                Api::call('POST', '/admin/maintenance', ['on' => $on, 'reason' => $text('reason')]);
                return [$on ? 'Wartungsmodus ist an.' : 'Wartungsmodus beendet.', 'wartung'];
            case 'features':
                $on = is_array($post['features'] ?? null) ? $post['features'] : [];
                $state = [];
                foreach (is_array($post['known'] ?? null) ? $post['known'] : [] as $key) {
                    if (is_string($key) && $key !== '') {
                        $state[$key] = in_array($key, $on, true);
                    }
                }
                Api::call('PUT', '/admin/features', $state);
                Content::forget();
                return ['Bereiche gespeichert.', 'bereiche'];
            case 'google_disconnect':
                Api::call('POST', '/admin/google/disconnect');
                return ['Die Verbindung zu Google wurde getrennt.', 'google'];
            case 'service_account':
                if (!isset($post['remove']) && $text('drive_sa') === '') {
                    throw new \RuntimeException('Bitte den Inhalt der JSON-Datei einfügen.');
                }
                Api::call('PATCH', '/admin/settings', ['drive_service_account' => isset($post['remove']) ? '' : $text('drive_sa')]);
                return [isset($post['remove']) ? 'Schlüssel des Dienstkontos entfernt.' : 'Schlüssel des Dienstkontos gespeichert.', 'google'];
            case 'calendar':
                $in = ['calendar_ids' => $text('calendar_ids'), 'calendar_cache_minutes' => $text('calendar_cache_minutes')];
                foreach (['calendar_ics_url', 'google_api_key'] as $secret) {
                    // Die App gibt beides nicht heraus: Leer heißt unverändert, gelöscht wird mit dem Haken.
                    if (isset($post[$secret . '_remove'])) {
                        $in[$secret] = '';
                    } elseif ($text($secret) !== '') {
                        $in[$secret] = $text($secret);
                    }
                }
                Api::call('PATCH', '/admin/settings', $in);
                return ['Gespeichert. ' . self::testCalendar(), 'kalender'];
            case 'gallery':
                Api::call('PATCH', '/admin/settings', ['gallery_root' => $text('gallery_root')]);
                return ['Gespeichert.', 'galerie'];
            case 'gallery_sync':
                $r = Api::call('POST', '/admin/gallery/sync', ['only_process' => isset($post['only_process'])], null, 60);
                if ((int) ($r['pending'] ?? 0) > 0) {
                    set_transient(self::CONTINUE . get_current_user_id(), '1', 60);
                }
                if (is_string($r['error'] ?? null) && $r['error'] !== '') {
                    throw new \RuntimeException($r['error']);
                }
                Content::forget();
                return [sprintf('%d Alben, %d Bilder gefunden. %d Bilder aufbereitet, %d ausstehend.', (int) ($r['albums'] ?? 0), (int) ($r['photos'] ?? 0), (int) ($r['processed'] ?? 0), (int) ($r['pending'] ?? 0)), 'galerie'];
            case 'placeholder':
                if (isset($post['remove'])) {
                    // Auf 0 statt gelöscht: Sonst gälte wieder das Bild aus dem früheren Plugin.
                    update_option(Shortcodes::PLACEHOLDER, 0);
                    return ['Platzhalterbild entfernt. Personen ohne Foto zeigen wieder die Anfangsbuchstaben.', 'webseite'];
                }
                $id = absint($text('placeholder_id'));
                if ($id === 0 || !wp_attachment_is_image($id)) {
                    throw new \RuntimeException('Bitte ein Bild aus der Mediathek wählen.');
                }
                update_option(Shortcodes::PLACEHOLDER, $id);
                return ['Platzhalterbild gespeichert.', 'webseite'];
            default:
                return null;
        }
    }

    private static function testCalendar(): string
    {
        $r = Api::call('POST', '/admin/calendar/test');
        $count = (int) ($r['count'] ?? 0);
        $sample = [];
        foreach (is_array($r['sample'] ?? null) ? $r['sample'] : [] as $e) {
            if (is_array($e)) {
                $sample[] = ($e['start'] ?? '') . ' – ' . ($e['title'] ?? '');
            }
        }
        return ($count === 1 ? '1 Termin gefunden.' : $count . ' Termine gefunden.') . ($sample !== [] ? ' ' . implode(' · ', $sample) : '');
    }

    /** @param \Closure(string, string, string, string): void $form Aktion, Felder (HTML), Knöpfe (HTML), ID */
    public static function render(string $app, \Closure $form): void
    {
        try {
            $s = Api::call('GET', '/admin/settings', [], null, 8);
            $maintenance = Api::call('GET', '/admin/maintenance', [], null, 8);
            $features = Api::call('GET', '/admin/features', [], null, 8);
        } catch (\RuntimeException $e) {
            echo '<div class="notice notice-error inline"><p>' . esc_html('Die Einstellungen der App lassen sich gerade nicht laden: ' . $e->getMessage()) . '</p></div>';
            self::placeholder($form);
            return;
        }
        $settings = $app . '#/einstellungen';
        self::maintenance($maintenance, $form);
        self::features($features, $settings, $form);
        self::google(self::part($s, 'google'), $settings, $form);
        self::calendar(self::part($s, 'calendar'), $settings, $form);
        self::gallery(self::part($s, 'gallery'), $form);
        self::placeholder($form);
    }

    /**
     * @param array<mixed> $s
     * @return array<mixed>
     */
    private static function part(array $s, string $key): array
    {
        return is_array($s[$key] ?? null) ? $s[$key] : [];
    }

    private static function button(string $label, string $type = 'secondary', string $name = 'submit'): string
    {
        return get_submit_button($label, $type, $name, false) . ' ';
    }

    /**
     * @param array<mixed> $m
     * @param \Closure(string, string, string, string): void $form
     */
    private static function maintenance(array $m, \Closure $form): void
    {
        $on = ($m['on'] ?? false) === true;
        echo '<hr><h2 id="wartung">Wartungsmodus</h2>';
        if ($on) {
            $since = is_int($m['since'] ?? null) && $m['since'] > 0 ? ' Seit ' . wp_date('d.m.Y H:i', $m['since']) . '.' : '';
            echo '<div class="notice notice-error inline"><p><strong>Wartungsmodus aktiv – nur Admins können die App nutzen.</strong>' . esc_html($since) . '</p></div>';
        }
        echo '<p>Solange der Wartungsmodus an ist, sehen alle außer Admins in der App nur eine Wartungsseite. Die übrige Webseite und ihre Shortcodes sind nicht betroffen.</p>';
        $form(
            'maintenance',
            '<p><label for="kompanie-reason">Begründung (optional, erscheint auf der Wartungsseite)</label><br><textarea id="kompanie-reason" name="reason" rows="3" class="large-text">' . esc_textarea((string) ($m['reason'] ?? '')) . '</textarea></p>',
            $on ? self::button('Begründung speichern', 'secondary', 'keep') . self::button('Wartungsmodus beenden', 'primary', 'off') : self::button('Wartungsmodus einschalten', 'secondary', 'on'),
            '',
        );
    }

    /**
     * @param array<mixed> $features
     * @param \Closure(string, string, string, string): void $form
     */
    private static function features(array $features, string $settings, \Closure $form): void
    {
        $fields = '';
        foreach ($features as $f) {
            if (!is_array($f) || !is_string($f['key'] ?? null)) {
                continue;
            }
            $on = ($f['enabled'] ?? false) === true;
            $fields .= '<p><input type="hidden" name="known[]" value="' . esc_attr($f['key']) . '"><label><input type="checkbox" name="features[]" value="' . esc_attr($f['key']) . '"' . checked($on, true, false) . '> <strong>' . esc_html((string) ($f['label'] ?? '')) . '</strong> – ' . esc_html((string) ($f['description'] ?? '')) . '</label>'
                . ($on && ($f['configured'] ?? null) === false ? '<br><span class="description">Noch nicht eingerichtet (siehe unten).</span>' : '') . '</p>';
        }
        echo '<hr><h2 id="bereiche">Bereiche</h2><p>Welche Bereiche die App für alle hat, dasselbe wie in der App unter <a href="' . esc_url($settings) . '">Einstellungen → Bereiche</a>. Ausgeschaltete Bereiche verschwinden aus der App; ihre Daten bleiben erhalten.</p>';
        $form('features', '<fieldset>' . $fields . '</fieldset>', self::button('Bereiche speichern'), '');
    }

    /**
     * @param array<mixed> $g
     * @param \Closure(string, string, string, string): void $form
     */
    private static function google(array $g, string $settings, \Closure $form): void
    {
        $email = (string) ($g['email'] ?? '');
        $service = (string) ($g['service_account_email'] ?? '');
        echo '<hr><h2 id="google">Google-Zugang</h2><p>Über diesen Zugang liest die App den Galerie-Ordner aus Google Drive und private Google Kalender.</p>';
        if (($g['connected'] ?? false) === true) {
            echo '<p>✓ Verbunden mit Google' . ($email !== '' ? ' als <strong>' . esc_html($email) . '</strong>' : '') . '. '
                . (($g['calendar_access'] ?? false) === true ? 'Es darf auch den Kalender lesen.' : 'Den Kalender darf es noch nicht lesen. Für einen privaten Kalender die Verbindung trennen und neu verbinden, dabei beide Häkchen setzen.') . '</p>';
            $form('google_disconnect', '', self::button('Verbindung trennen'), '');
        } else {
            // Die Anmeldung bei Google gehört zur Sitzung in der App: dort beginnen.
            echo '<p><a class="button button-primary" href="' . esc_url($settings) . '">In der App mit Google verbinden</a></p>';
        }
        echo '<h3>Alternative: Dienstkonto mit JSON-Schlüssel</h3>';
        if ($service !== '') {
            echo '<p>Hinterlegt: <code>' . esc_html($service) . '</code>. Gib den Galerie-Ordner in Google Drive für diese Adresse frei, für Termine über die Kalender-IDs auch den Kalender.</p>';
        }
        $form(
            'service_account',
            '<p><label for="kompanie-sa">Schlüssel des Dienstkontos (JSON)</label><br><textarea id="kompanie-sa" name="drive_sa" rows="4" class="large-text code" placeholder="' . esc_attr($service !== '' ? 'Nur ausfüllen, um den Schlüssel zu ersetzen' : 'Inhalt der JSON-Datei hier einfügen') . '"></textarea></p>',
            self::button('Schlüssel speichern') . ($service !== '' ? self::button('Schlüssel entfernen', 'delete', 'remove') : ''),
            '',
        );
    }

    /**
     * @param array<mixed> $c
     * @param \Closure(string, string, string, string): void $form
     */
    private static function calendar(array $c, string $settings, \Closure $form): void
    {
        $source = match ($c['source'] ?? '') {
            'app' => 'Termine in der App gepflegt (die Felder hier gelten dann nicht)',
            'google' => 'Google-API mit eigenem API-Schlüssel',
            'google_connection' => 'Kalender-IDs über den Google-Zugang',
            'ics' => 'iCal-Link',
            default => 'noch keine Quelle',
        };
        echo '<hr><h2 id="kalender">Kalender</h2><p>Am einfachsten: In Google Kalender unter <em>Einstellungen → Kalender → Kalender integrieren</em> die <strong>„Privatadresse im iCal-Format“</strong> kopieren und hier einfügen. Welche Quelle gilt, wählst du in der App unter <a href="' . esc_url($settings) . '">Einstellungen → Kalender</a>.</p>';
        echo '<p>Genutzt wird: <strong>' . esc_html($source) . '</strong></p>';
        if (($c['connection_needs_calendar_access'] ?? false) === true) {
            echo '<div class="notice notice-info inline"><p>Die Verbindung mit Google darf den Kalender nicht lesen. Bitte trennen und neu verbinden, dabei auch das Häkchen für den Kalender setzen.</p></div>';
        }
        $secret = static function (string $name, string $label, string $type, bool $set): string {
            return '<tr><th scope="row"><label for="' . $name . '">' . $label . '</label></th><td><input type="' . $type . '" autocomplete="off" class="large-text" id="' . $name . '" name="' . $name . '" value="" placeholder="' . ($set ? 'gespeichert – leer lassen, um es zu behalten' : '') . '">'
                . ($set ? '<br><label><input type="checkbox" name="' . $name . '_remove" value="1"> entfernen</label>' : '') . '</td></tr>';
        };
        $form(
            'calendar',
            '<table class="form-table" role="presentation">'
            . $secret('calendar_ics_url', 'Kalender-Link (iCal)', 'text', ($c['ics_url_set'] ?? false) === true)
            . '<tr><th scope="row"><label for="calendar_ids">Oder: Google-Kalender-IDs</label></th><td><input type="text" class="large-text" id="calendar_ids" name="calendar_ids" value="' . esc_attr((string) ($c['calendar_ids'] ?? '')) . '"><p class="description">Mit API-Schlüssel (nur öffentliche Kalender) oder über den Google-Zugang (auch private). Mehrere durch Komma trennen.</p></td></tr>'
            . $secret('google_api_key', 'Google-API-Schlüssel', 'password', ($c['google_api_key_set'] ?? false) === true)
            . '<tr><th scope="row"><label for="calendar_cache_minutes">Aktualisieren alle … Minuten</label></th><td><input type="number" class="small-text" min="1" max="1440" step="1" required id="calendar_cache_minutes" name="calendar_cache_minutes" value="' . esc_attr((string) (int) ($c['cache_minutes'] ?? 15)) . '"></td></tr></table>',
            self::button('Speichern und testen', 'primary'),
            '',
        );
    }

    /**
     * @param array<mixed> $g
     * @param \Closure(string, string, string, string): void $form
     */
    private static function gallery(array $g, \Closure $form): void
    {
        $status = self::part($g, 'status');
        $key = self::CONTINUE . get_current_user_id();
        $continue = get_transient($key) === '1';
        delete_transient($key);
        echo '<hr><h2 id="galerie">Galerie (Google Drive)</h2><p>Aufbau in Drive: <strong>Galerie-Ordner → Jahr → Album → Bilder</strong>. Bilder im Unterordner <strong>„intern“</strong> eines Albums sehen nur angemeldete Mitglieder.</p>';
        $form(
            'gallery',
            '<table class="form-table" role="presentation"><tr><th scope="row"><label for="gallery_root">Galerie-Ordner</label></th><td><input type="text" class="large-text" id="gallery_root" name="gallery_root" value="' . esc_attr((string) ($g['root'] ?? '')) . '" placeholder="Link zum Ordner in Google Drive"></td></tr></table>',
            self::button('Galerie speichern'),
            '',
        );
        $last = (int) ($status['last_sync'] ?? 0);
        echo '<ul><li>Letzter Abgleich: ' . esc_html($last > 0 ? (string) wp_date('d.m.Y H:i', $last) : '–') . '</li><li>'
            . esc_html(sprintf('Alben: %s, Bilder: %s, noch aufzubereiten: %s', $status['albums'] ?? '–', $status['photos'] ?? '–', $status['pending'] ?? '–')) . '</li>'
            . (!empty($status['error']) ? '<li><strong style="color:#b32d2e">' . esc_html('Fehler: ' . $status['error']) . '</strong></li>' : '') . '</ul>';
        if (($g['configured'] ?? false) === true) {
            $form(
                'gallery_sync',
                $continue ? '<input type="hidden" name="only_process" value="1">' : '',
                self::button('Jetzt abgleichen', 'primary') . '<p class="description">Neue Bilder kommen danach stündlich automatisch dazu. Beim ersten Mal lädt die Seite selbstständig weiter, bis alle Bilder aufbereitet sind.</p>',
                'kompanie-gallery-sync',
            );
            if ($continue) {
                echo '<p><em>Bereite weitere Bilder auf …</em></p><script>setTimeout(function(){document.getElementById("kompanie-gallery-sync").requestSubmit();},800);</script>';
            }
        }
    }

    /** @param \Closure(string, string, string, string): void $form */
    private static function placeholder(\Closure $form): void
    {
        $id = Shortcodes::placeholder();
        $preview = $id > 0 ? wp_get_attachment_image_url($id, 'medium') : false;
        echo '<hr><h2 id="webseite">Webseite: Mitglieder ohne Foto</h2><p>Die Mitgliederliste auf der Webseite (<code>[kompanie_mitglieder]</code>) zeigt bei Personen ohne Foto dieses Bild statt der Anfangsbuchstaben. Am besten im Hochformat 2 : 3; andere Formate werden mittig zugeschnitten.</p>';
        if ($id > 0 && $preview === false) {
            echo '<div class="notice notice-warning inline"><p>Das gewählte Bild ist nicht mehr in der Mediathek. Bis du ein neues wählst, stehen dort die Anfangsbuchstaben.</p></div>';
        }
        $form(
            'placeholder',
            '<input type="hidden" name="placeholder_id" id="kompanie-placeholder-id" value="">'
            . ($preview !== false ? '<p><img src="' . esc_url($preview) . '" alt="Aktuelles Platzhalterbild" style="width:120px;aspect-ratio:2/3;object-fit:cover;display:block"></p>' : ''),
            '<button type="button" class="button" id="kompanie-placeholder-choose">' . ($preview !== false ? 'Anderes Bild wählen' : 'Bild aus der Mediathek wählen') . '</button> '
            . ($id > 0 ? self::button('Platzhalterbild entfernen', 'delete', 'remove') : ''),
            'kompanie-placeholder',
        );
        echo <<<'HTML'
            <script>
            (function(){var b=document.getElementById('kompanie-placeholder-choose');if(!b)return;
            b.addEventListener('click',function(){if(!window.wp||!wp.media)return;
            var f=wp.media({title:'Platzhalterbild für Mitglieder ohne Foto',library:{type:'image'},multiple:false,button:{text:'Übernehmen'}});
            f.on('select',function(){var a=f.state().get('selection').first();if(!a)return;
            document.getElementById('kompanie-placeholder-id').value=a.id;document.getElementById('kompanie-placeholder').requestSubmit();});
            f.open();});})();
            </script>
            HTML;
    }
}
