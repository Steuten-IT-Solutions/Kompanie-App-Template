<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\Blocks\Blocks;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;

/**
 * Eigene Seiten in der App (Issue #287, Bereich pages): freie Texte wie Geschichte, Festprogramm oder Anfahrt, mit
 * formatiertem Text (RichText, kein eigenes HTML, CSS oder JavaScript) und Bildern (rich_images, Besitzer page).
 *
 * - audience public: alle, auch ohne Anmeldung; members: Mitglieder und Rollen mit internem Kalender (wer das Schwarze
 *   Brett liest, wie BoardService::isRecipient). Lesen prüft der Server danach.
 * - Pflegen mit manage_pages (Standardrolle „Seiten verwalten“); wer pflegt, sieht alle Seiten.
 * - In der Navigation steht jede Seite als eigener Punkt „seiten/<id>“ (NavigationService), den der Admin in die
 *   Leiste oder ein Untermenü schiebt; gelöschte Seiten fallen dort heraus.
 * - Inhalt aus Blöcken (Domain\Blocks\Blocks, Spalte blocks): Text, Countdown …, jeder Block für alle oder nur
 *   Mitglieder. body enthält weiter den Text der Textblöcke für alle (ältere Versionen und Apps).
 * - Speichern mit updated_at (Stand, den die App geladen hat): 409 conflict, wenn jemand dazwischen gespeichert hat
 *   (wie bei den Listen). Reihenfolge per Ziehen (sort).
 * - Inhalte je Sprache (Plan „Mehrsprachigkeit“, PR 9b, ContentTranslations): je weitere Sprache ein eigener Titel und
 *   die Texte der Blöcke (Blocks::TRANSLATABLE, Feld blocks als JSON Kennung => Feld => Wert); Aufbau, Zielgruppe und
 *   Einstellungen der Blöcke gelten für alle Sprachen. Gelesen wird in der Sprache der Anfrage, was fehlt, auf Deutsch
 *   (untranslated). Zum Bearbeiten (source) gibt es die deutsche Fassung und die Fassungen getrennt.
 * - Entwürfe (Issue #273): Eine Seite ist erst nach dem Veröffentlichen (published) für andere da. Titel, Zielgruppe,
 *   in_app und Blöcke eines Entwurfs stehen in draft (JSON); die übrigen Spalten zeigen immer nur, was veröffentlicht ist
 *   (auch einer älteren Version der App nach dem Zurückrollen). Bei nie veröffentlichten Seiten folgt nur title dem
 *   Entwurf, für die Liste der Pflege. Sprachfassungen gehören zur veröffentlichten Fassung.
 * - in_app: 0 = nur auf der Webseite, kein Punkt der Navigation. Gilt nur, solange der Bereich website an ist.
 *
 * @phpstan-type Version array{title: string, audience: string, in_app: bool, blocks: list<array<string, mixed>>}
 */
final class PageService
{
    public const FEATURE = 'pages';
    public const TITLE_MAX = 100;
    public const BODY_MAX = 200000;
    public const AUDIENCES = ['public', 'members'];
    /** Art in translations */
    public const KIND = 'page';

    public function __construct(private readonly App $app)
    {
    }

    public function canManage(?User $viewer): bool
    {
        return $viewer !== null && $viewer->id > 0 && $viewer->can(Capability::ManagePages);
    }

    /** Darf $viewer (null = ohne Anmeldung) eine Seite mit dieser Zielgruppe lesen? */
    public function canRead(?User $viewer, string $audience): bool
    {
        if (!$this->app->features()->enabled(self::FEATURE)) {
            return false;
        }
        if ($this->canManage($viewer) || $audience === 'public') {
            return true;
        }
        return BoardService::isRecipient($viewer);
    }

    /**
     * Für Bilder der Seite (RichImageService): sieht $viewer die Seite und den Block, in dem das Bild steht? Ein Bild
     * nur in Blöcken für Mitglieder sehen auch auf einer öffentlichen Seite nur Mitglieder.
     */
    public function canSeeImage(?User $viewer, int $pageId, ?string $uid = null): bool
    {
        $page = $this->row($pageId);
        if ($page === null || !$this->canReadRow($viewer, $page)) {
            return false;
        }
        if ($uid === null) {
            return true;
        }
        // Das Bild kann auch in der Fassung einer weiteren Sprache stehen: dort gilt die Zielgruppe des Blocks ebenso.
        $all = $this->app->contentTranslations()->allBlocks(self::KIND, $pageId, self::published($page)['blocks']);
        // Bilder, die erst im Entwurf stehen, sieht nur, wer pflegt.
        if (in_array($uid, self::draftImages($page), true) && !in_array($uid, Blocks::imageUids($all), true)) {
            return $this->canManage($viewer);
        }
        if (!Blocks::imageOnlyForMembers($all, $uid)) {
            return true;
        }
        return $this->isMember($viewer);
    }

    /**
     * Darf $viewer die Seite lesen? Was nicht veröffentlicht ist, nur wer pflegt.
     *
     * @param array<string, mixed> $page
     */
    private function canReadRow(?User $viewer, array $page): bool
    {
        return $this->canRead($viewer, (string) $page['audience']) && ((int) $page['published'] === 1 || $this->canManage($viewer));
    }

    /** @param array<string, mixed> $page */
    private function inApp(array $page): bool
    {
        return (int) $page['in_app'] === 1 || !$this->app->website()->enabled();
    }

    /**
     * Die veröffentlichte Fassung.
     *
     * @param array<string, mixed> $page
     * @return Version
     */
    private static function published(array $page): array
    {
        return [
            'title' => (string) $page['title'],
            'audience' => (string) $page['audience'],
            'in_app' => (int) $page['in_app'] === 1,
            'blocks' => Blocks::decode($page['blocks'] ?? null, (string) ($page['body'] ?? '')),
        ];
    }

    /**
     * Der Entwurf; null ohne.
     *
     * @param array<string, mixed> $page
     * @return Version|null
     */
    private static function draft(array $page): ?array
    {
        $draft = is_string($page['draft'] ?? null) && $page['draft'] !== '' ? json_decode($page['draft'], true) : null;
        if (!is_array($draft)) {
            return null;
        }
        return [
            'title' => (string) ($draft['title'] ?? $page['title']),
            'audience' => ($draft['audience'] ?? '') === 'public' ? 'public' : 'members',
            'in_app' => ($draft['in_app'] ?? true) !== false,
            'blocks' => array_values(array_filter((array) ($draft['blocks'] ?? []), 'is_array')),
        ];
    }

    /**
     * @param array<string, mixed> $page
     * @return list<string>
     */
    private static function draftImages(array $page): array
    {
        return Blocks::imageUids(self::draft($page)['blocks'] ?? []);
    }

    /** Sieht $viewer Blöcke für Mitglieder? (Wer pflegt, sieht alles.) */
    private function isMember(?User $viewer): bool
    {
        return $this->canManage($viewer) || BoardService::isRecipient($viewer);
    }

    /**
     * Seiten für die Navigation der App (/config): veröffentlicht und nicht nur für die Webseite, auch für die Pflege.
     *
     * @return list<array<string, mixed>>
     */
    public function navigation(?User $viewer): array
    {
        return array_values(array_filter($this->list($viewer), static fn (array $p): bool => ($p['published'] ?? true) && ($p['in_app'] ?? true)));
    }

    /**
     * Sichtbare Seiten in ihrer Reihenfolge (ohne Text). Seiten nur für die Webseite und nicht veröffentlichte bekommt
     * nur, wer pflegt.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?User $viewer): array
    {
        if (!$this->app->features()->enabled(self::FEATURE)) {
            return [];
        }
        $manager = $this->canManage($viewer);
        $rows = $this->app->db->select('SELECT id, title, audience, sort, body, blocks, published, in_app, draft, updated_by, updated_at FROM {app_pages} ORDER BY sort ASC, id ASC');
        $content = $this->app->contentTranslations();
        $current = $content->current();
        $all = $content->ofMany(self::KIND, array_map(static fn (array $p): int => (int) $p['id'], $rows));
        $out = [];
        foreach ($rows as $p) {
            if (!$this->canReadRow($viewer, $p) || (!$manager && !$this->inApp($p))) {
                continue;
            }
            $id = (int) $p['id'];
            $title = (string) $p['title'];
            if ($current !== null && ($all[$id][$current]['title'] ?? '') !== '') {
                $title = $all[$id][$current]['title'];
            }
            // Titel je weiterer Sprache (die App wählt nach der Sprache des Geräts, /config kennt sie nicht)
            $titles = [];
            foreach ($all[$id] ?? [] as $locale => $fields) {
                if (($fields['title'] ?? '') !== '') {
                    $titles[$locale] = $fields['title'];
                }
            }
            $version = (int) $p['published'] === 1 ? self::published($p) : self::draft($p) ?? self::published($p);
            $row = ['id' => $id, 'title' => $title, 'audience' => $version['audience']] + ($titles !== [] ? ['title_i18n' => $titles] : []);
            if ($manager) {
                // Für die Pflege: In welchen weiteren Sprachen fehlt noch etwas? (Übersetzt wird, was veröffentlicht ist.)
                $missing = [];
                foreach ((int) $p['published'] === 1 ? $content->locales() : [] as $locale) {
                    [, , $total, $done] = $this->localized($p, $all[$id][$locale] ?? []);
                    if ($done < $total) {
                        $missing[] = $locale;
                    }
                }
                $row += ['in_app' => $version['in_app']] + $this->meta($p) + ['untranslated_locales' => $missing];
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Seite mit Text (Bilder als Adressen), in der Sprache der Anfrage (fehlt etwas: untranslated). Mit $source (nur wer
     * pflegt): die deutsche Fassung und dazu translations (Sprache => title, blocks) zum Bearbeiten. Mit $draft (nur wer
     * pflegt): der Entwurf, wenn es einen gibt; bei nicht veröffentlichten Seiten immer.
     *
     * @return array<string, mixed>
     */
    public function get(int $id, ?User $viewer, bool $source = false, bool $draft = false): array
    {
        $p = $this->row($id);
        if ($p === null || !$this->canReadRow($viewer, $p)) {
            // Für wen die Seite nicht gedacht ist, gibt es sie nicht (verrät auch nicht, dass sie existiert).
            throw ApiError::notFound(I18n::t('Seite nicht gefunden.'));
        }
        $manager = $this->canManage($viewer);
        $version = $manager && ($draft || (int) $p['published'] !== 1) ? self::draft($p) ?? self::published($p) : self::published($p);
        $body = Blocks::publicBody($version['blocks']);
        $content = $this->app->contentTranslations();
        $current = $source && $manager ? null : $content->current();
        $title = $version['title'];
        $blocks = $version['blocks'];
        $untranslated = null;
        if ($current !== null) {
            [$title, $blocks, $total, $done] = ContentTranslations::blocksIn($title, $blocks, $content->of(self::KIND, $id)[$current] ?? []);
            $untranslated = ContentTranslations::untranslated($total, $done);
        }
        $out = [
            'id' => (int) $p['id'],
            'title' => $title,
            'audience' => $version['audience'],
            'body' => $body === '' ? '' : $this->app->richImages()->render($body),
            'blocks' => $this->app->blocks()->forViewer($blocks, $viewer, $this->isMember($viewer), $manager),
        ] + ($untranslated !== null ? ['untranslated' => $untranslated] : []) + ($manager ? ['in_app' => $version['in_app']] + $this->meta($p) : []);
        if ($source && $manager) {
            $out['translations'] = $content->blocksSource(self::KIND, $id);
        }
        return $out;
    }

    /**
     * Titel und Blöcke in einer Fassung ($fields: title, blocks), dazu übersetzbare und übersetzte Felder.
     *
     * @param array<string, mixed> $p Zeile der Seite
     * @param array<string, string> $fields
     * @return array{0: string, 1: list<array<string, mixed>>, 2: int, 3: int}
     */
    private function localized(array $p, array $fields): array
    {
        return ContentTranslations::blocksIn((string) $p['title'], Blocks::decode($p['blocks'] ?? null, (string) ($p['body'] ?? '')), $fields);
    }

    /**
     * @param array<string, mixed> $in title (Pflicht), blocks (oder body: ein Textblock), audience, in_app; draft: true =
     *     noch nicht veröffentlichen
     * @return array<string, mixed>
     */
    public function create(array $in, User $actor): array
    {
        if (!array_key_exists('title', $in)) {
            throw ApiError::invalid(I18n::t('Bitte einen Titel für die Seite angeben.'));
        }
        $version = $this->merge(['title' => '', 'audience' => 'members', 'in_app' => true, 'blocks' => []], $in);
        $asDraft = self::flag($in, 'draft') === true;
        $db = $this->app->db;
        $id = $db->transaction(function () use ($db, $version, $asDraft, $actor): int {
            $sort = (int) $db->scalar('SELECT COALESCE(MAX(sort), 0) FROM {app_pages}') + 10;
            $id = $db->insert('app_pages', ['title' => $version['title'], 'body' => '', 'audience' => 'members', 'published' => $asDraft ? 0 : 1, 'sort' => $sort] + $this->stamp($actor));
            // Bilder der Textblöcke gehören danach der Seite (dafür braucht es ihre ID).
            $db->update('app_pages', $asDraft ? $this->draftColumns($version, $actor, $id, []) : $this->publishedColumns($version, $actor, $id, []), ['id' => $id]);
            return $id;
        });
        return $this->get($id, $actor);
    }

    /**
     * Ändern. Was mit den Angaben geschieht:
     * - draft: true: als Entwurf merken, die veröffentlichte Fassung bleibt; draft: false: Entwurf verwerfen
     * - published: true: veröffentlichen (Entwurf samt Angaben); published: false: zurückziehen, die Seite wird Entwurf
     * - weder noch (auch ältere Apps): die veröffentlichte Fassung ändern, ein Entwurf bleibt daneben stehen. Ist die
     *   Seite nicht veröffentlicht, den Entwurf; so geht nie versehentlich etwas online.
     *
     * @param array<string, mixed> $in wie create(), jeweils optional; updated_at: Stand, den die App geladen hat
     * @return array<string, mixed>
     */
    public function update(int $id, array $in, User $actor): array
    {
        $page = $this->row($id) ?? throw ApiError::notFound(I18n::t('Seite nicht gefunden.'));
        $loaded = $in['updated_at'] ?? null;
        if (is_string($loaded) && $loaded !== Time::utcToIso((string) $page['updated_at'])) {
            $by = $page['updated_by'] !== null ? $this->app->users->find((int) $page['updated_by'])?->name : null;
            throw new ApiError(409, 'conflict', $by !== null
                ? I18n::t('{name} hat die Seite inzwischen geändert. Bitte die Seite neu laden und deine Änderungen noch einmal eintragen.', ['name' => $by])
                : I18n::t('Jemand hat die Seite inzwischen geändert. Bitte die Seite neu laden und deine Änderungen noch einmal eintragen.'));
        }
        $wasPublished = (int) $page['published'] === 1;
        $live = self::published($page);
        $draft = self::draft($page);
        $asDraft = self::flag($in, 'draft');
        $publish = self::flag($in, 'published');
        if ($asDraft === false && $publish !== true && !$wasPublished) {
            throw ApiError::invalid(I18n::t('Diese Seite ist noch nicht veröffentlicht. Zum Verwerfen bitte die Seite löschen.'));
        }
        if ($publish === false && $wasPublished && $draft !== null) {
            // Sonst ginge die veröffentlichte Fassung verloren: Zurückgezogen gibt es nur noch eine.
            throw ApiError::invalid(I18n::t('Zu dieser Seite gibt es noch einen Entwurf. Bitte ihn erst veröffentlichen oder verwerfen.'));
        }
        $online = $publish ?? $wasPublished;
        // Welche Fassung ändern die Angaben?
        $toDraft = $publish !== true && ($asDraft === true || !$online);
        if ($toDraft) {
            $draft = $this->merge($draft ?? $live, $in);
        } elseif ($publish === true && ($asDraft !== false || !$wasPublished)) {
            $live = $this->merge($draft ?? $live, $in);
            $draft = null;
        } else {
            $live = $this->merge($live, $in);
            $draft = $asDraft === false ? null : $draft;
        }

        $content = $this->app->contentTranslations();
        $given = $content->input($in['translations'] ?? null);
        // Fassungen prüfen (gegen die deutschen Blöcke nach dieser Änderung), Bilder darin gehören der Seite.
        $german = $online ? $live['blocks'] : ($draft ?? $live)['blocks'];
        $translations = [];
        foreach ($given as $locale => $fields) {
            $translations[$locale] = $content->blocksInput($fields, $german, $actor, RichImageService::OWNER_PAGE, $id, self::TITLE_MAX, self::BODY_MAX);
        }
        $this->app->db->transaction(function () use ($id, $live, $draft, $online, $translations, $content, $actor): void {
            foreach ($translations as $locale => $fields) {
                $content->save(self::KIND, $id, $locale, $fields, $actor->id);
            }
            // Bilder, die in keiner Fassung mehr stehen, werden gelöscht (es gibt keinen Verlauf): beim ersten Speichern
            // bleiben deshalb die Bilder der anderen.
            $keep = $content->blockImages(self::KIND, $id);
            $data = $online
                ? $this->publishedColumns($live, $actor, $id, [...$keep, ...Blocks::imageUids($draft['blocks'] ?? [])])
                : ['title' => $draft['title'] ?? $live['title'], 'audience' => 'members', 'in_app' => 1, 'blocks' => null, 'body' => '', 'draft' => null];
            if ($draft !== null) {
                $data = $this->draftColumns($draft, $actor, $id, [...$keep, ...($online ? Blocks::imageUids($live['blocks']) : [])]) + ['title' => $online ? $live['title'] : $draft['title']] + $data;
            }
            $this->app->db->update('app_pages', $data + ['published' => $online ? 1 : 0] + $this->stamp($actor), ['id' => $id]);
        });
        if ($translations !== []) {
            $this->app->website()->keepAddresses($id);
        }
        return $this->get($id, $actor, $translations !== [], $toDraft);
    }

    /**
     * Fassung mit den Angaben aus der App.
     *
     * @param Version $version
     * @param array<string, mixed> $in
     * @return Version
     */
    private function merge(array $version, array $in): array
    {
        [$data, $blocks] = $this->validate($in);
        $version = $data + $version;
        if (!$version['in_app'] && $version['audience'] !== 'public') {
            if (($data['in_app'] ?? null) === false) {
                throw ApiError::invalid(I18n::t('Eine Seite nur für die Webseite muss für alle sichtbar sein.'));
            }
            $version['in_app'] = true;
        }
        $version['blocks'] = $blocks ?? $version['blocks'];
        return $version;
    }

    /**
     * Angabe ja/nein; null, wenn sie fehlt.
     *
     * @param array<string, mixed> $in
     */
    private static function flag(array $in, string $key): ?bool
    {
        return isset($in[$key]) ? Input::bool($in[$key]) : null;
    }

    /** @return array{updated_by: int, updated_at: string} */
    private function stamp(User $actor): array
    {
        return ['updated_by' => $actor->id, 'updated_at' => $this->app->time()->nowUtc()];
    }

    /**
     * Spalten der veröffentlichten Fassung (Bilder gehören danach der Seite), ohne Entwurf.
     *
     * @param Version $version
     * @param list<string> $keep Bilder der anderen Fassungen
     * @return array<string, mixed>
     */
    private function publishedColumns(array $version, User $actor, int $id, array $keep): array
    {
        return ['title' => $version['title'], 'audience' => $version['audience'], 'in_app' => $version['in_app'] ? 1 : 0, 'draft' => null]
            + $this->app->blocks()->columns($version['blocks'], $actor, RichImageService::OWNER_PAGE, $id, true, $keep);
    }

    /**
     * Spalte draft (Bilder gehören danach der Seite).
     *
     * @param Version $version
     * @param list<string> $keep Bilder der anderen Fassungen
     * @return array{draft: string}
     */
    private function draftColumns(array $version, User $actor, int $id, array $keep): array
    {
        $version['blocks'] = $this->app->blocks()->claim($version['blocks'], $actor, RichImageService::OWNER_PAGE, $id, true, $keep);
        return ['draft' => (string) json_encode($version, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    public function delete(int $id): void
    {
        $this->row($id) ?? throw ApiError::notFound(I18n::t('Seite nicht gefunden.'));
        $this->app->db->transaction(function () use ($id): void {
            $this->app->db->execute('DELETE FROM {app_pages} WHERE id = ?', [$id]);
            $this->app->richImages()->deleteOwner(RichImageService::OWNER_PAGE, $id);
            $this->app->contentTranslations()->delete(self::KIND, $id);
        });
        $this->app->navigation()->removeTarget(NavigationService::PAGE_PREFIX . $id);
    }

    /** @return list<array<string, mixed>> */
    public function reorder(mixed $ids, User $actor): array
    {
        $known = array_map(static fn (array $r): int => (int) $r['id'], $this->app->db->select('SELECT id FROM {app_pages}'));
        $order = is_array($ids) ? array_map(static fn (mixed $v): ?int => Input::integer($v), array_values($ids)) : [];
        $given = $order;
        sort($given);
        sort($known);
        if ($given !== $known) {
            throw ApiError::invalid(I18n::t('Bitte die Reihenfolge aller Seiten angeben.'));
        }
        foreach ($order as $i => $id) {
            $this->app->db->update('app_pages', ['sort' => ($i + 1) * 10], ['id' => (int) $id]);
        }
        return $this->list($actor);
    }

    /** @return array<string, mixed>|null */
    private function row(int $id): ?array
    {
        return $this->app->db->selectOne('SELECT * FROM {app_pages} WHERE id = ?', [$id]);
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private function meta(array $p): array
    {
        $by = $p['updated_by'] !== null ? $this->app->users->find((int) $p['updated_by']) : null;
        return [
            'published' => (int) $p['published'] === 1,
            'draft' => self::draft($p) !== null,
            'updated_at' => Time::utcToIso((string) $p['updated_at']),
            'updated_by_name' => $by?->name,
        ];
    }

    /**
     * Weitere Fassungen für das Änderungsprotokoll (Subjects): „Titel (en)“, „Inhalt (en)“, „Titel (Entwurf)“,
     * „Inhalt (Entwurf)“.
     *
     * @param array<string, mixed> $p Zeile der Seite
     * @return array<string, string|null>
     */
    public function logFields(array $p): array
    {
        $draft = self::draft($p);
        $text = $draft === null ? '' : trim((string) preg_replace('/\s+/u', ' ', $this->app->blocks()->plain($draft['blocks'], true)));
        return ['Titel (Entwurf)' => $draft['title'] ?? null, 'Inhalt (Entwurf)' => $text !== '' ? $text : null] + $this->app->contentTranslations()->blocksLog(self::KIND, (int) $p['id'], Blocks::decode($p['blocks'] ?? null, (string) ($p['body'] ?? '')));
    }

    /**
     * Geprüfte Angaben (title, audience, in_app) und die Blöcke (null: Inhalt nicht angegeben). blocks hat Vorrang; nur body
     * (ältere App) ergibt einen Textblock.
     *
     * @param array<string, mixed> $in
     * @return array{0: array{title?: string, audience?: string, in_app?: bool}, 1: list<array<string, mixed>>|null}
     */
    private function validate(array $in): array
    {
        $data = [];
        if (array_key_exists('title', $in)) {
            $title = Text::line(is_string($in['title']) ? $in['title'] : '', self::TITLE_MAX + 1);
            if ($title === '') {
                throw ApiError::invalid(I18n::t('Bitte einen Titel für die Seite angeben.'));
            }
            if (mb_strlen($title) > self::TITLE_MAX) {
                throw ApiError::invalid(I18n::t('Der Titel darf höchstens {max} Zeichen lang sein.', ['max' => self::TITLE_MAX]));
            }
            $data['title'] = $title;
        }
        if (array_key_exists('audience', $in)) {
            if (!in_array($in['audience'], self::AUDIENCES, true)) {
                throw ApiError::invalid(I18n::t('Für wen ist die Seite? Erlaubt sind public (alle) und members (Mitglieder).'));
            }
            $data['audience'] = $in['audience'];
        }
        if (array_key_exists('in_app', $in)) {
            $data['in_app'] = Input::bool($in['in_app']);
        }
        $blocks = $this->app->blocks()->fromInput($in, self::BODY_MAX);
        return [$data, $blocks];
    }
}
