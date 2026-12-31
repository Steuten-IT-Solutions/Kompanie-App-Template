<?php
/**
 * Pflegt die signierte Update-Liste einer Kompanie (updates.json auf GitHub Pages).
 *
 *   php scripts/updates.php --list=updates.json --add=release.json --base-url=https://…/download/v1.2.3.4/ [--channel=early|stable|auto]
 *   php scripts/updates.php --list=updates.json --promote=1.2.3.4
 *   php scripts/updates.php --list=updates.json --withdraw=1.2.3.4
 *   php scripts/updates.php --list=updates.json --checked-version --stable-core="$(cat STABLE_CORE)"
 *       gibt die Version aus, die „promote-checked“ freigeben würde (geprüfter Code, neuer als stable), sonst nichts
 *   php scripts/updates.php --list=updates.json --show
 *   php scripts/updates.php --list=updates.json --next-version=1.2.3 [--others=Ordner --core-code=<Prüfsumme>]
 *       nächste freie Versionsnummer; mit den Update-Listen der anderen Kompanien (Ordner mit *.json aus
 *       scripts/fetch-update-lists.sh) bekommt derselbe Programmcode bei allen dieselbe Nummer. Eine fehlende oder nicht
 *       gültig signierte Liste zählt nicht mit (Warnung), das Veröffentlichen geht weiter
 *   php scripts/updates.php --list=updates.json --find=<Commit des Kompanie-Repos> --core-code=<Prüfsumme> --config-hash=<Prüfsumme>
 *       gibt „Version early|stable“ aus, wenn die neueste Version genau diesen Stand enthält, „Version withdrawn“,
 *       wenn sie denselben Code und Commit hat, aber zurückgezogen ist (sonst nichts)
 *
 *   php scripts/updates.php --list=updates.json [--add=…] --maintenance=JJJJ-MM-TT|unbefristet|keine
 *       setzt „Wartung bis“ in der Liste (keine = Angabe entfernen); die App zeigt es Admins an
 *   php scripts/updates.php --list=updates.json [--add=…] --offer=app|website|both|keine
 *       setzt das gebuchte Angebot in der Liste (keine = Angabe entfernen), siehe scripts/angebot.php
 *   php scripts/updates.php --list=updates.json [--add=…] --changelog=datei --changelog-version=1.2.3.4
 *       legt changelog.json (signiert) neben die Liste: das Changelog dieser Version aus scripts/changelog.php --app. Die App
 *       zeigt damit unter „Was ist neu“ auch Änderungen, die noch nicht installiert sind
 *       mit --embed-changelog steht es gekürzt in der Liste selbst (gemeinsames Paket, scripts/publish-shared.sh)
 *   php scripts/updates.php --list=updates.json --forget-unsent=<SHA-256,…> --sent=gesendet.json
 *       nimmt Versionen heraus, deren Paket nie im Cockpit ankam, und gibt sie aus (scripts/shared-lib.sh)
 *
 * --channel=auto (Standard): stable, wenn der Kern schon auf der Demo geprüft ist (--stable-core=Inhalt
 * von STABLE_CORE: „Kern-Version Code-Prüfsumme“) oder sich nur das Aussehen ändert; sonst early.
 * --kompanie legt fest, zu welcher Kompanie eine neue Liste gehört (sonst aus der release.json).
 * --list wird gelesen (fehlt die Datei, entsteht eine neue Liste) und überschrieben.
 * Signiert und geprüft wird mit KOMPANIE_SIGNING_KEY; vorhandene Listen und Releases müssen mit
 * diesem Schlüssel oder einem aus TrustedKeys signiert sein.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/adapters/standalone/autoload.php';

use KompanieApp\Core\Update\SignedEnvelope;
use KompanieApp\Core\Update\TrustedKeys;
use KompanieApp\Core\Update\UpdateList;
use KompanieApp\Core\Update\UpdateService;
use KompanieApp\Core\Update\Version;

$opt = getopt('', ['list:', 'add:', 'base-url:', 'channel:', 'promote:', 'withdraw:', 'show', 'kompanie:', 'stable-core:', 'dry-run', 'next-version:', 'others:', 'find:', 'core-code:', 'config-hash:', 'checked-version', 'maintenance:', 'offer:', 'changelog:', 'changelog-version:', 'embed-changelog', 'forget-unsent:', 'sent:']);
$fail = static function (string $msg): never {
    fwrite(STDERR, "Fehler: $msg\n");
    exit(1);
};
$file = (string) ($opt['list'] ?? '');
if ($file === '') {
    $fail('--list fehlt.');
}
$key = (string) getenv('KOMPANIE_SIGNING_KEY');
if ($key === '') {
    $fail('KOMPANIE_SIGNING_KEY fehlt.');
}
try {
    [$secret, $public] = SignedEnvelope::keyPairFromSecret($key);
    $keyId = SignedEnvelope::keyId($public);
    $trusted = TrustedKeys::all() + [$keyId => base64_encode($public)];

    if (is_file($file)) {
        $list = UpdateList::fromPayload(SignedEnvelope::open((string) file_get_contents($file), $trusted));
        if (isset($opt['kompanie']) && $list->kompanie() !== (string) $opt['kompanie']) {
            $fail("Die Liste gehört zu {$list->kompanie()}, nicht zu {$opt['kompanie']}.");
        }
    } elseif (isset($opt['next-version']) || isset($opt['find'])) {
        $list = UpdateList::create((string) ($opt['kompanie'] ?? ''), '');
    } elseif (isset($opt['add'])) {
        $release = SignedEnvelope::open((string) file_get_contents((string) $opt['add']), $trusted);
        $list = UpdateList::create((string) ($opt['kompanie'] ?? $release['kompanie'] ?? ''), (string) ($release['name'] ?? ''));
    } else {
        $fail("$file gibt es nicht.");
    }

    if (isset($opt['checked-version'])) {
        $v = $list->checkedCandidate((string) ($opt['stable-core'] ?? ''));
        if ($v !== null) {
            echo $v, "\n";
        }
        exit(0);
    }
    if (isset($opt['next-version'])) {
        $others = [];
        foreach (isset($opt['others']) ? (glob($opt['others'] . '/*.json') ?: []) : [] as $f) {
            try {
                $others[] = UpdateList::fromPayload(SignedEnvelope::open((string) file_get_contents($f), $trusted));
            } catch (RuntimeException $e) {
                fwrite(STDERR, '::warning::Update-Liste ' . basename($f) . " zählt für die Versionsnummer nicht mit: {$e->getMessage()}\n");
            }
        }
        echo $list->nextVersion((string) $opt['next-version'], $others, (string) ($opt['core-code'] ?? '')), "\n";
        exit(0);
    }
    if (isset($opt['find'])) {
        // Je Programmcode zählt nur dessen neueste Version (auch eine zurückgezogene): Ein Revert auf einen früheren
        // Stand ist ein neuer Stand und wird neu veröffentlicht, ein zurückgezogener nicht still erneut. Versionen
        // mit anderem Code (develop → early, main → stable) stören sich so nicht gegenseitig.
        $code = (string) ($opt['core-code'] ?? '');
        $e = null;
        foreach ($list->toArray()['versions'] as $v) {
            if ($code !== '' && ($v['coreCode'] ?? '') === $code) {
                $e = $v;
                break;
            }
        }
        $config = (string) ($opt['config-hash'] ?? '');
        $same = is_array($e) && $opt['find'] !== '' && ($e['kompanieCommit'] ?? '') === $opt['find'] && $code !== '' && ($e['coreCode'] ?? '') === $code;
        if ($same && $list->isWithdrawn($e['version'])) {
            // Zurückgezogener Stand: nie still neu veröffentlichen, auch nicht mit anderer Paket-Konfiguration.
            echo $e['version'], " withdrawn\n";
        } elseif ($same && ($e['configHash'] ?? '') === $config) {
            echo $e['version'], ' ', $list->wasStable($e['version']) ? 'stable' : 'early', "\n";
        }
        exit(0);
    }
    if (isset($opt['add'])) {
        $release = SignedEnvelope::open((string) file_get_contents((string) $opt['add']), $trusted);
        $base = (string) ($opt['base-url'] ?? '');
        // Nur https (für Tests auch http auf dem eigenen Rechner, wie im UpdateService).
        if (!preg_match('#^(https://|http://(127\.0\.0\.1|localhost)[:/])#', $base)) {
            $fail('--base-url muss mit https:// beginnen.');
        }
        $channel = (string) ($opt['channel'] ?? 'auto');
        $channel = $channel === 'auto' ? $list->channelFor($release, trim((string) ($opt['stable-core'] ?? ''))) : $channel;
        if ($list->entry((string) $release['version']) !== null) {
            echo "Version {$release['version']} ist schon in der Liste.\n";
            exit(0);
        }
        if (isset($opt['dry-run'])) {
            echo "Kanal: $channel\n";
            exit(0);
        }
        $list->addRelease($release, rtrim($base, '/') . '/', $channel);
        echo "Version {$release['version']} aufgenommen (Kanal $channel).\n";
    }
    if (isset($opt['maintenance'])) {
        $m = (string) $opt['maintenance'];
        $list->setMaintenance($m === 'keine' ? null : $m);
        echo 'Wartung bis: ', $list->maintenance() ?? '–', "\n";
    }
    if (isset($opt['offer'])) {
        $o = (string) $opt['offer'];
        $list->setOffer($o === 'keine' ? null : $o);
        echo 'Angebot: ', $list->offer() ?? '–', "\n";
    }
    if (isset($opt['promote'])) {
        $list->promote((string) $opt['promote']);
        echo "Version {$opt['promote']} ist jetzt stable.\n";
    }
    if (isset($opt['withdraw'])) {
        $list->withdraw((string) $opt['withdraw']);
        echo "Version {$opt['withdraw']} zurückgezogen. stable: " . ($list->channel('stable') ?? '–') . ", early: " . ($list->channel('early') ?? '–') . "\n";
    }
    if (isset($opt['forget-unsent'])) {
        $sent = is_file((string) ($opt['sent'] ?? '')) ? UpdateList::fromPayload(SignedEnvelope::open((string) file_get_contents($opt['sent']), $trusted)) : null;
        foreach ($list->forgetUnsent(explode(',', (string) $opt['forget-unsent']), $sent) as $v) {
            echo $v, "\n";
        }
    }
    if (isset($opt['show'])) {
        echo json_encode($list->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
        exit(0);
    }
    if (isset($opt['changelog'])) {
        $changelog = json_decode((string) @file_get_contents((string) $opt['changelog']), true);
        $v = (string) ($opt['changelog-version'] ?? '');
        if (!is_array($changelog) || !is_array($changelog['versionen'] ?? null) || !Version::valid($v)) {
            $fail('--changelog braucht die Ausgabe von scripts/changelog.php --app und --changelog-version.');
        }
        $payload = ['type' => UpdateService::CHANGELOG_TYPE, 'kompanie' => $list->kompanie(), 'version' => $v] + $changelog;
        if (isset($opt['embed-changelog'])) {
            // Die Liste geht bei jeder Prüfung mit: nur die neuesten Versionen (das ganze Changelog steckt im Paket).
            $payload['versionen'] = array_slice($payload['versionen'], 0, 5);
            $list->setChangelog($payload);
        } else {
            file_put_contents(dirname($file) . '/changelog.json', SignedEnvelope::sign($payload, $secret, $keyId));
        }
    }
    file_put_contents($file, SignedEnvelope::sign($list->toArray(), $secret, $keyId));
} catch (RuntimeException $e) {
    $fail($e->getMessage());
}
