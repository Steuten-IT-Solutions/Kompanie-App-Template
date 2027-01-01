<?php

declare(strict_types=1);

namespace KompanieApp\Core\Update;

use KompanieApp\Core\I18n\I18n;

/**
 * Die Update-Liste einer Kompanie (updates.json, signiert, auf GitHub Pages).
 *
 * - type/kompanie: wofür die Liste gilt; Installationen nehmen nur die Liste ihrer Kompanie an
 * - serial: steigt mit jeder Änderung (mindestens auf die aktuelle Unix-Zeit, damit auch eine neu
 *   angelegte Liste höher liegt); Installationen nehmen nie eine ältere Liste an
 *   (Schutz vor dem Wiedereinspielen einer alten, ebenfalls signierten Liste)
 * - versions: alle veröffentlichten Versionen, neueste zuerst, mit Adresse und SHA-256 der Pakete
 * - channels: early (nur unsere Demo-Installation) und stable (alle Kompanien)
 * - stableHistory: Versionen, die schon einmal für alle freigegeben waren (Rückfallziele)
 * - withdrawn: zurückgezogene Versionen; Installationen darauf rollen automatisch zurück
 * - blockedCores: Kern-Versionen mit zurückgezogenem Release; sie gehen nie mehr direkt nach stable
 * - maintenance (optional): letzter Tag des Wartungsabos (JJJJ-MM-TT, UTC) oder „unbefristet“; danach entstehen für
 *   die Kompanie keine neuen Versionen mehr (scripts/wartung.php), die App zeigt das Admins an
 * - offer (optional): gebuchtes Angebot, app (nur die App), website (nur die Webseite) oder both; ohne Angabe ist alles
 *   möglich (scripts/angebot.php)
 */
final class UpdateList
{
    public const FORMAT = 1;
    public const TYPE = 'updates';
    public const CHANNELS = ['early', 'stable'];
    public const OFFERS = ['app', 'website', 'both'];
    private const MAX_VERSIONS = 60;

    /** @param array<string, mixed> $data */
    private function __construct(private array $data)
    {
    }

    public static function create(string $kompanie, string $name): self
    {
        return new self([
            'format' => self::FORMAT,
            'type' => self::TYPE,
            'kompanie' => $kompanie,
            'name' => $name,
            'serial' => 0,
            'generated' => gmdate('c'),
            'channels' => ['early' => null, 'stable' => null],
            'stableHistory' => [],
            'withdrawn' => [],
            'blockedCores' => [],
            'versions' => [],
        ]);
    }

    /** @param array<string, mixed> $payload geprüfter Inhalt (SignedEnvelope::open) */
    public static function fromPayload(array $payload): self
    {
        if ((int) ($payload['format'] ?? 0) !== self::FORMAT || ($payload['type'] ?? self::TYPE) !== self::TYPE
            || !is_array($payload['versions'] ?? null) || !is_array($payload['channels'] ?? null)) {
            throw new \RuntimeException(I18n::t('Die Update-Liste hat ein unbekanntes Format.'));
        }
        foreach (['withdrawn', 'stableHistory', 'blockedCores'] as $k) {
            $payload[$k] = array_values(array_filter((array) ($payload[$k] ?? []), 'is_string'));
        }
        $payload['type'] = self::TYPE;
        $payload['serial'] = (int) ($payload['serial'] ?? 0);
        return new self($payload);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    public function kompanie(): string
    {
        return (string) ($this->data['kompanie'] ?? '');
    }

    public const MAINTENANCE_UNLIMITED = 'unbefristet';

    /** Wartung bis (JJJJ-MM-TT) oder „unbefristet“; null = keine Angabe (z. B. vor dem Wartungsabo). */
    public function maintenance(): ?string
    {
        $m = $this->data['maintenance'] ?? null;
        return is_string($m) && self::validMaintenance($m) ? $m : null;
    }

    /** Setzt „Wartung bis“; null oder leer entfernt die Angabe. */
    public function setMaintenance(?string $until): void
    {
        $until = $until === null ? '' : strtolower(trim($until));
        if ($until === '') {
            if (array_key_exists('maintenance', $this->data)) {
                unset($this->data['maintenance']);
                $this->touch();
            }
            return;
        }
        if (!self::validMaintenance($until)) {
            throw new \RuntimeException("Ungültige Angabe für „Wartung bis“: $until (JJJJ-MM-TT oder „unbefristet“).");
        }
        if (($this->data['maintenance'] ?? null) !== $until) {
            $this->data['maintenance'] = $until;
            $this->touch();
        }
    }

    /** Gebuchtes Angebot (OFFERS); null = keine Angabe. */
    public function offer(): ?string
    {
        $o = $this->data['offer'] ?? null;
        return in_array($o, self::OFFERS, true) ? $o : null;
    }

    /** Setzt das gebuchte Angebot; null entfernt die Angabe. */
    public function setOffer(?string $offer): void
    {
        if ($offer !== null && !in_array($offer, self::OFFERS, true)) {
            throw new \RuntimeException("Unbekanntes Angebot: $offer (" . implode(', ', self::OFFERS) . ').');
        }
        if (($this->data['offer'] ?? null) === $offer) {
            return;
        }
        if ($offer === null) {
            unset($this->data['offer']);
        } else {
            $this->data['offer'] = $offer;
        }
        $this->touch();
    }

    /** Ist die Wartung an diesem Tag (JJJJ-MM-TT, UTC) vorbei? Ohne Angabe nie. */
    public function maintenanceEnded(string $today): bool
    {
        $m = $this->maintenance();
        return $m !== null && $m !== self::MAINTENANCE_UNLIMITED && strcmp($today, $m) > 0;
    }

    private static function validMaintenance(string $m): bool
    {
        if ($m === self::MAINTENANCE_UNLIMITED) {
            return true;
        }
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $m, $d) === 1 && checkdate((int) $d[2], (int) $d[3], (int) $d[1]);
    }

    public function serial(): int
    {
        return (int) $this->data['serial'];
    }

    /**
     * Nimmt ein Release auf (Inhalt von release.json) und setzt es in den Kanal $channel.
     * Neue Versionen müssen neuer sein als alle bisherigen; vorhandene werden nie überschrieben.
     *
     * @param array<string, mixed> $release
     * @param string $baseUrl Adresse, unter der die Paketdateien liegen (mit abschließendem /)
     */
    public function addRelease(array $release, string $baseUrl, string $channel = 'early'): void
    {
        $v = (string) ($release['version'] ?? '');
        if (!Version::valid($v)) {
            throw new \RuntimeException('release.json enthält keine gültige Version.');
        }
        if (($release['type'] ?? 'release') !== 'release') {
            throw new \RuntimeException('Das ist keine release.json.');
        }
        if ($this->kompanie() !== '' && (string) ($release['kompanie'] ?? '') !== $this->kompanie()) {
            throw new \RuntimeException('Das Release gehört zu einer anderen Kompanie (' . ($release['kompanie'] ?? '?') . ').');
        }
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new \RuntimeException('Unbekannter Kanal: ' . $channel);
        }
        if ($this->entry($v) !== null || in_array($v, $this->data['withdrawn'], true)) {
            throw new \RuntimeException("Version $v gibt es schon; veröffentlichte Versionen werden nie ersetzt.");
        }
        foreach ($this->data['versions'] as $e) {
            if (Version::compare($e['version'], $v) > 0) {
                throw new \RuntimeException("Version $v ist älter als die schon veröffentlichte {$e['version']}.");
            }
        }
        $files = [];
        foreach ((array) ($release['files'] ?? []) as $variant => $f) {
            if (!is_array($f) || !preg_match('/^[a-f0-9]{64}$/', (string) ($f['sha256'] ?? '')) || !is_string($f['name'] ?? null)) {
                throw new \RuntimeException("release.json: Angaben zum Paket $variant fehlen.");
            }
            $files[$variant] = ['url' => $baseUrl . rawurlencode($f['name']), 'sha256' => $f['sha256'], 'size' => (int) ($f['size'] ?? 0)];
        }
        // Das gemeinsame Paket gibt es nur eigenständig (ADR 0012), Pakete aus Kompanie-Repos immer in beiden Varianten.
        if (!isset($files['standalone']) || (!isset($files['wordpress']) && ($release['shared'] ?? false) !== true)) {
            throw new \RuntimeException('release.json muss beide Pakete enthalten (gemeinsames Paket: das eigenständige).');
        }
        array_unshift($this->data['versions'], [
            'version' => $v,
            'major' => Version::major($v),
            'coreVersion' => (string) ($release['coreVersion'] ?? ''),
            'coreCommit' => (string) ($release['coreCommit'] ?? ''),
            'coreCode' => (string) ($release['coreCode'] ?? ''),
            'kompanieCommit' => (string) ($release['kompanieCommit'] ?? ''),
            'configHash' => (string) ($release['configHash'] ?? ''),
            'minPhp' => (string) ($release['minPhp'] ?? '8.1'),
            'minWordPress' => (string) ($release['minWordPress'] ?? '6.2'),
            'extensions' => array_values((array) ($release['extensions'] ?? [])),
            'schema' => (array) ($release['schema'] ?? []),
            'published' => (string) ($release['published'] ?? gmdate('Y-m-d')),
            'files' => $files,
        ]);
        $this->data['channels']['early'] = $v;
        if ($channel === 'stable') {
            $this->markStable($v);
        }
        $this->trim();
        $this->touch();
    }

    /**
     * Kanal für ein neues Release. Direkt stable, wenn der Programmcode schon geprüft ist:
     * - er ist derselbe wie der auf der Demo-Installation geprüfte ($stableCore = Inhalt der Datei
     *   STABLE_CORE: „Kern-Version Code-Prüfsumme“, beides aus der release.json der geprüften Version), oder
     * - es ändert sich nur das Aussehen (gleicher Programmcode wie die Version in stable).
     * Nie für Kern-Versionen, von denen ein Release zurückgezogen wurde. Sonst early.
     *
     * @param array<string, mixed> $release
     */
    public function channelFor(array $release, string $stableCore = ''): string
    {
        $core = (string) ($release['coreVersion'] ?? '');
        $code = (string) ($release['coreCode'] ?? '');
        if ($core === '' || in_array($core, $this->data['blockedCores'], true)) {
            return 'early';
        }
        if (self::isChecked($core, $code, $stableCore)) {
            return 'stable';
        }
        $stable = $this->channel('stable');
        $entry = $stable !== null ? $this->entry($stable) : null;
        if ($entry === null || ($entry['coreVersion'] ?? null) !== $core) {
            return 'early';
        }
        // Gleiche Kern-Version: Auch der Programmcode muss gleich sein (kein still geänderter Kern).
        if ($code !== '' && ($entry['coreCode'] ?? '') !== '') {
            return hash_equals((string) $entry['coreCode'], $code) ? 'stable' : 'early';
        }
        $commit = (string) ($release['coreCommit'] ?? '');
        return $commit !== '' && ($entry['coreCommit'] ?? '') === $commit ? 'stable' : 'early';
    }

    /**
     * Freizugebende Version mit geprüftem Programmcode (Aktion „promote-checked“ in „Versionen steuern“): die neueste
     * nicht zurückgezogene Version, deren Kern-Version und Code-Prüfsumme in STABLE_CORE stehen, deren Kern-Version
     * nicht gesperrt ist und die neuer ist als die freigegebene. Sonst null (nichts zu tun).
     */
    public function checkedCandidate(string $stableCore): ?string
    {
        $stable = $this->channel('stable');
        foreach ($this->available() as $e) {
            $core = (string) ($e['coreVersion'] ?? '');
            if ($stable !== null && Version::compare($e['version'], $stable) <= 0) {
                return null;
            }
            if (!in_array($core, $this->data['blockedCores'], true) && self::isChecked($core, (string) ($e['coreCode'] ?? ''), $stableCore)) {
                return $e['version'];
            }
        }
        return null;
    }

    /** Steht genau dieser Programmcode als geprüft in STABLE_CORE („Kern-Version Code-Prüfsumme“)? */
    private static function isChecked(string $core, string $code, string $stableCore): bool
    {
        $checked = preg_split('/\s+/', trim($stableCore)) ?: [];
        return count($checked) === 2 && $core !== '' && $checked[0] === $core && $code !== '' && hash_equals($checked[1], $code);
    }

    /**
     * Nächste Versionsnummer für eine Kern-Version: Kern-Version plus fortlaufende Build-Nummer
     * (eins mehr als die höchste schon vergebene, auch zurückgezogene).
     *
     * Mit den Listen der anderen Kompanien ($others) bleiben die Nummern gleich: Hat eine andere denselben Programmcode
     * ($coreCode) schon unter einer höheren Nummer als der letzten eigenen, gilt diese, sonst eins mehr als die höchste
     * Nummer aller Kompanien. Fällt der Bau einer Kompanie einmal aus, fehlt ihr so nur eine Nummer; ab der nächsten
     * Version zählen wieder alle gleich.
     *
     * @param list<self> $others
     */
    public function nextVersion(string $coreVersion, array $others = [], string $coreCode = ''): string
    {
        if (!preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $coreVersion)) {
            throw new \RuntimeException("Ungültige Kern-Version: $coreVersion");
        }
        $own = $this->highestBuild($coreVersion);
        $highest = $own;
        $same = [];
        foreach ($others as $other) {
            $highest = max($highest, $other->highestBuild($coreVersion));
            foreach ($other->data['versions'] as $e) {
                $build = self::build((string) ($e['version'] ?? ''), $coreVersion);
                if ($coreCode !== '' && ($e['coreCode'] ?? '') === $coreCode && $build > $own) {
                    $same[] = $build;
                }
            }
        }
        $next = $coreVersion . '.' . ($same !== [] ? min($same) : $highest + 1);
        foreach ($this->data['versions'] as $e) {
            if (Version::compare($e['version'], $next) > 0) {
                throw new \RuntimeException("Kern-Version $coreVersion ist älter als die schon veröffentlichte {$e['version']}.");
            }
        }
        return $next;
    }

    /** Höchste vergebene Build-Nummer einer Kern-Version, auch zurückgezogene; 0 = noch keine. */
    private function highestBuild(string $coreVersion): int
    {
        $build = 0;
        foreach (array_merge(array_column($this->data['versions'], 'version'), $this->data['withdrawn']) as $v) {
            $build = max($build, self::build((string) $v, $coreVersion));
        }
        return $build;
    }

    /** Build-Nummer einer Version (27 bei 1.4.0.27), wenn sie zu dieser Kern-Version gehört, sonst 0. */
    private static function build(string $version, string $coreVersion): int
    {
        return Version::valid($version) && str_starts_with($version, $coreVersion . '.') ? (int) substr($version, strlen($coreVersion) + 1) : 0;
    }

    /** Befördert eine Version nach stable (nach erfolgreichem Test der Demo-Installation). */
    public function promote(string $version): void
    {
        if ($this->entry($version) === null) {
            throw new \RuntimeException("Version $version ist nicht in der Liste.");
        }
        if (in_array($version, $this->data['withdrawn'], true)) {
            throw new \RuntimeException("Version $version wurde zurückgezogen.");
        }
        $current = $this->channel('stable');
        if ($current !== null && Version::compare($version, $current) < 0) {
            throw new \RuntimeException("Version $version ist älter als die freigegebene $current. Zum Zurückgehen bitte die neuere Version zurückziehen.");
        }
        $this->markStable($version);
        $this->touch();
    }

    /**
     * Zieht eine Version zurück. stable fällt auf die letzte Version derselben Hauptversion zurück,
     * die schon einmal freigegeben war; early auf die nächstältere nicht zurückgezogene. Die
     * Kern-Version ist danach gesperrt (kein direkter Weg mehr nach stable).
     */
    public function withdraw(string $version): void
    {
        $entry = $this->entry($version);
        if ($entry === null) {
            throw new \RuntimeException("Version $version ist nicht in der Liste.");
        }
        if (!in_array($version, $this->data['withdrawn'], true)) {
            $this->data['withdrawn'][] = $version;
        }
        $core = (string) ($entry['coreVersion'] ?? '');
        if ($core !== '' && !in_array($core, $this->data['blockedCores'], true)) {
            $this->data['blockedCores'][] = $core;
        }
        if ($this->channel('stable') === $version) {
            $this->data['channels']['stable'] = $this->previous($version, true);
        }
        if ($this->channel('early') === $version) {
            $this->data['channels']['early'] = $this->previous($version, false) ?? $this->channel('stable');
        }
        $this->touch();
    }

    public function channel(string $channel): ?string
    {
        $v = $this->data['channels'][$channel] ?? null;
        return is_string($v) && Version::valid($v) ? $v : null;
    }

    public function isWithdrawn(string $version): bool
    {
        return in_array($version, $this->data['withdrawn'], true);
    }

    public function wasStable(string $version): bool
    {
        return in_array($version, $this->data['stableHistory'], true);
    }

    /** @return array<string, mixed>|null */
    public function entry(string $version): ?array
    {
        foreach ($this->data['versions'] as $e) {
            if (($e['version'] ?? null) === $version) {
                return $e;
            }
        }
        return null;
    }

    /**
     * Die Liste, wie sie für einen Update-Schlüssel gilt: nur Versionen, die er bekommt (Antwort des Cockpits). Kanäle zeigen
     * auf die neueste davon, Nummer und zurückgezogene Versionen bleiben.
     *
     * @param list<string> $allowed
     */
    public function only(array $allowed): self
    {
        $list = new self($this->data);
        $list->data['versions'] = array_values(array_filter($this->data['versions'], static fn (array $e): bool => in_array($e['version'] ?? null, $allowed, true)));
        $newest = static function (bool $stable) use ($list): ?string {
            foreach ($list->available() as $e) {
                if (!$stable || $list->wasStable($e['version'])) {
                    return $e['version'];
                }
            }
            return null;
        };
        $list->data['channels'] = ['early' => $newest(false), 'stable' => $newest(true)];
        return $list;
    }

    /**
     * Nimmt Versionen wieder heraus, deren Paket nie im Cockpit ankam (scripts/shared-lib.sh). Nur für solche, die noch keine
     * Installation gesehen hat ($sent = zuletzt angenommene Liste); ihre Nummer wird danach neu vergeben.
     *
     * @param list<string> $sha256 fehlende Pakete
     * @return list<string> herausgenommene Versionen
     */
    public function forgetUnsent(array $sha256, ?self $sent): array
    {
        $gone = [];
        foreach ($this->data['versions'] as $e) {
            if (array_intersect(array_column($e['files'], 'sha256'), $sha256) === []) {
                continue;
            }
            if ($sent?->entry($e['version']) !== null) {
                throw new \RuntimeException("Das Paket der schon verteilten Version {$e['version']} fehlt auf dem Server; bitte dort aus der Sicherung zurückholen.");
            }
            $gone[] = $e['version'];
        }
        if ($gone !== []) {
            $this->data['versions'] = array_values(array_filter($this->data['versions'], static fn (array $e): bool => !in_array($e['version'], $gone, true)));
            $this->data['stableHistory'] = array_values(array_diff($this->data['stableHistory'], $gone));
            $this->data['channels'] = $this->only(array_column($this->data['versions'], 'version'))->data['channels'];
            $this->touch();
        }
        return $gone;
    }

    /** Changelog der neuesten Version in der Liste (nur gemeinsames Paket, UpdateService::check). Ändert die Nummer nicht. */
    public function setChangelog(array $changelog): void
    {
        $this->data['changelog'] = $changelog;
    }

    /** @return array<int, array<string, mixed>> neueste zuerst, ohne zurückgezogene */
    public function available(): array
    {
        return array_values(array_filter($this->data['versions'], fn (array $e): bool => !$this->isWithdrawn($e['version'])));
    }

    /**
     * Neueste Version einer Hauptversion für einen Kanal (stable: nur freigegebene).
     * So bekommen Installationen einer älteren Hauptversion weiter Updates, auch wenn stable
     * schon auf die nächste Hauptversion zeigt.
     */
    public function latestFor(int $major, string $channel): ?string
    {
        foreach ($this->available() as $e) {
            if (Version::major($e['version']) === $major && ($channel === 'early' || $this->wasStable($e['version']))) {
                return $e['version'];
            }
        }
        return null;
    }

    private function markStable(string $version): void
    {
        $this->data['channels']['stable'] = $version;
        if (!in_array($version, $this->data['stableHistory'], true)) {
            $this->data['stableHistory'][] = $version;
        }
        if ($this->channel('early') === null || Version::compare($this->channel('early'), $version) < 0) {
            $this->data['channels']['early'] = $version;
        }
    }

    private function previous(string $version, bool $stableOnly): ?string
    {
        foreach ($this->available() as $e) {
            if (Version::compare($e['version'], $version) < 0 && Version::major($e['version']) === Version::major($version)
                && (!$stableOnly || $this->wasStable($e['version']))) {
                return $e['version'];
            }
        }
        return null;
    }

    /** Ältere Einträge kürzen; Kanalziele und die letzten freigegebenen Versionen bleiben immer. */
    private function trim(): void
    {
        $keep = array_filter([$this->channel('early'), $this->channel('stable')]);
        $keep = array_merge($keep, array_slice($this->data['stableHistory'], -10));
        $out = [];
        foreach ($this->data['versions'] as $i => $e) {
            if ($i < self::MAX_VERSIONS || in_array($e['version'], $keep, true)) {
                $out[] = $e;
            }
        }
        $this->data['versions'] = $out;
    }

    private function touch(): void
    {
        $this->data['serial'] = max($this->serial() + 1, time());
        $this->data['generated'] = gmdate('c');
    }
}
