<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\Blocks\Blocks;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Infra\RemoteNewsSource;
use KompanieApp\Core\Port\NewsEditor;
use KompanieApp\Core\Port\NewsSource;
use KompanieApp\Core\Push\PushService;

/**
 * Woher die News kommen und News in der App (Einstellung news_source).
 *
 * - Quelle des Adapters ($app->news): im WordPress-Plugin die Beiträge der eigenen Seite („site“), in der
 *   eigenständigen App eine fremde WordPress-Seite oder ein Feed (RemoteNewsSource: none, wordpress, rss).
 * - Quelle „app“: Beiträge werden in der App geschrieben (Tabelle app_news, AppNewsSource), aus Blöcken wie eigene
 *   Seiten (Domain\Blocks\Blocks: Text mit Bildern in rich_images, Besitzer news; Countdown …; je Block für alle oder
 *   nur Mitglieder). body enthält den Text der Textblöcke für alle. Vorschaubild der Liste ist das Titelbild (cover,
 *   Issue #351, Bild in rich_images wie die des Textes), sonst das erste Bild im Text.
 * - Ist die eigenständige App mit WordPress verbunden (RemoteNewsSource::linkedSite), kommt „site“ als Quelle dazu.
 * - Entweder oder, kein Mischen: Eine Quelle bestimmt, was in der Liste steht. Beim Wechsel bleiben die Beiträge der
 *   App erhalten (nur nicht sichtbar), die Einstellungen eines Feeds ebenso; zurückwechseln zeigt sie wieder.
 * - Lesen wie bisher mit view_news (auch ohne Anmeldung, wenn Gast das Recht hat). Schreiben, ändern und löschen mit
 *   manage_news, nur mit der Quelle „app“. Die Standardrolle „News verwalten“ entsteht beim Wechsel auf „app“
 *   (Features::roleOf) und verschwindet beim Wechsel weg, wenn niemand sie hat.
 * - Beiträge der eigenen WordPress-Seite („site“) schreibt man im Editor von WordPress: Die Quelle des Adapters ist dann
 *   ein Port\NewsEditor, die App öffnet seine Adressen (newUrl, editUrl). Wer das darf, sagt canEditSite (manage_news);
 *   der Adapter gibt diesen Konten in WordPress die Rechte für Beiträge (alle Beiträge, keine Seiten). Auch mit dieser
 *   Quelle gibt es die Standardrolle „News verwalten“ (managedType).
 * - Benachrichtigungen wie bei jeder Quelle über PushTriggers::checkNews (nach dem Schreiben sofort angestoßen).
 */
final class NewsService
{
    public const SOURCE_SETTING = 'news_source';
    public const SOURCE_APP = 'app';
    /** Beiträge der eigenen WordPress-Seite (WordPress-Plugin oder verbundene Webseite). */
    public const SOURCE_SITE = 'site';
    public const TITLE_MAX = 150;
    public const BODY_MAX = 200000;
    /** Rechte der Standardrolle „News verwalten“ (nur mit der Quelle app). */
    public const ROLE = ['member', 'manage_news'];
    /** Gesetzt, sobald die Standardrolle auch für die Quelle site angelegt wurde (initialize). */
    public const SITE_ROLE_SETTING = 'news_site_role_done';

    private ?AppNewsSource $appSource = null;

    public function __construct(private readonly App $app)
    {
    }

    /** Läuft die App mit einer Quelle, die eine Adresse braucht (eigenständige Version)? */
    public function remote(): bool
    {
        return $this->app->news instanceof RemoteNewsSource;
    }

    /** @return list<string> mögliche Werte für news_source in dieser Installation */
    public function sources(): array
    {
        if (!$this->app->news instanceof RemoteNewsSource) {
            return [self::SOURCE_SITE, self::SOURCE_APP];
        }
        return [...RemoteNewsSource::SOURCES, ...($this->app->news->linkedSite() !== null ? [self::SOURCE_SITE] : []), self::SOURCE_APP];
    }

    public function inApp(): bool
    {
        return $this->app->settings->get(self::SOURCE_SETTING, '') === self::SOURCE_APP;
    }

    /** Eingestellte Quelle: app, sonst site (WordPress) bzw. none, wordpress oder rss. */
    public function sourceType(): string
    {
        if ($this->inApp()) {
            return self::SOURCE_APP;
        }
        return $this->app->news instanceof RemoteNewsSource ? $this->app->news->type() : self::SOURCE_SITE;
    }

    /** Die Quelle, aus der die Liste gerade kommt. */
    public function source(): NewsSource
    {
        return $this->inApp() ? $this->appSource() : $this->app->news;
    }

    public function available(): bool
    {
        return $this->source()->available();
    }

    /** Lassen sich die Beiträge der Quelle des Adapters in seinem Editor schreiben (WordPress, Quelle site)? */
    public function editsSite(): bool
    {
        return !$this->inApp() && $this->editor() !== null;
    }

    /** Der Editor der Webseite: die Quelle des Adapters selbst oder die verbundene Webseite der eigenständigen App. */
    private function editor(): ?NewsEditor
    {
        $news = $this->app->news;
        return $news instanceof RemoteNewsSource ? $news->site() : ($news instanceof NewsEditor ? $news : null);
    }

    /** Gibt es mit der Quelle $type etwas zu pflegen (Standardrolle „News verwalten“)? */
    public function managedType(string $type): bool
    {
        return $type === self::SOURCE_APP || ($type === self::SOURCE_SITE && ($this->remote() || $this->app->news instanceof NewsEditor));
    }

    /** Darf $user die Beiträge der WordPress-Seite in deren Editor schreiben, ändern und löschen? */
    public function canEditSite(?User $user): bool
    {
        return $user !== null && $user->id > 0 && $this->editsSite() && $user->can(Capability::ManageNews)
            && $this->app->features()->enabled('news');
    }

    /** Adresse zum Schreiben eines neuen Beitrags im Editor der Webseite; null, wenn $viewer das nicht darf. */
    public function editorUrl(?User $viewer): ?string
    {
        return $this->canEditSite($viewer) ? $this->editor()?->newUrl() : null;
    }

    /**
     * Einmalig nach dem Update: Wer die News schon aus den Beiträgen der WordPress-Seite bezieht, bekommt die
     * Standardrolle „News verwalten“, die es bisher nur mit der Quelle „app“ gab.
     */
    public function initialize(): void
    {
        if ($this->app->settings->get(self::SITE_ROLE_SETTING, false) === true) {
            return;
        }
        $features = $this->app->features();
        if ($this->editsSite() && $features->enabled('news')) {
            $this->app->roles()->featureChanged('news', true, $features->roleLabel('news'), self::ROLE);
        }
        $this->app->settings->set(self::SITE_ROLE_SETTING, true);
    }

    public function canManage(?User $viewer): bool
    {
        return $viewer !== null && $viewer->id > 0 && $this->inApp() && $viewer->can(Capability::ManageNews)
            && $this->app->features()->enabled('news');
    }

    /**
     * Eine Seite der Liste aus der eingestellten Quelle.
     *
     * @return array{items: array<int, array<string, mixed>>, totalPages: int}
     */
    public function page(int $page, int $perPage): array
    {
        $source = $this->source();
        $out = $source->available() ? $source->page($page, $perPage) : ['items' => [], 'totalPages' => 0];
        if ($this->remoteGerman()) {
            foreach ($out['items'] as $i => $item) {
                $out['items'][$i] += ['untranslated' => ContentTranslations::NONE];
            }
        }
        return $out;
    }

    /**
     * Beiträge einer anderen WordPress-Seite oder eines RSS-Feeds gibt es nur auf Deutsch (Plan „Mehrsprachigkeit“,
     * PR 9f): In einer weiteren Sprache tragen sie den Hinweis „Nur auf Deutsch verfügbar“.
     */
    private function remoteGerman(): bool
    {
        return !$this->inApp() && $this->app->news instanceof RemoteNewsSource && $this->app->news->site() === null && $this->app->contentTranslations()->current() !== null;
    }

    /**
     * Ein Beitrag mit Inhalt; wer die News in der App pflegt, bekommt den Stand dazu (updated_at, für 409 conflict).
     *
     * @return array<string, mixed>
     */
    public function item(string $key, ?User $viewer, bool $source = false): array
    {
        $news = $this->source();
        $content = $this->app->contentTranslations();
        // Zum Bearbeiten (source, nur wer die News pflegt): die deutsche Fassung und alle Fassungen getrennt
        $german = $source && $this->inApp() && $this->canManage($viewer);
        $item = $news->available() ? ($german ? I18n::in(I18n::base(), static fn (): ?array => $news->item($key)) : $news->item($key)) : null;
        if ($item === null) {
            throw ApiError::notFound(I18n::t('Beitrag nicht gefunden.'));
        }
        if ($this->remoteGerman()) {
            $item += ['untranslated' => ContentTranslations::NONE];
        }
        if ($this->inApp()) {
            $row = $this->appSource()->row((int) $key) ?? [];
            $blocks = Blocks::decode($row['blocks'] ?? null, (string) ($row['body'] ?? ''));
            $current = $german ? null : $content->current();
            if ($current !== null) {
                [, $blocks, $total, $done] = $this->appSource()->localized($row, $content->of(AppNewsSource::KIND, (int) $key)[$current] ?? []);
                $untranslated = ContentTranslations::untranslated($total, $done);
                if ($untranslated !== null) {
                    $item['untranslated'] = $untranslated;
                }
            }
            $item['blocks'] = $this->app->blocks()->forViewer($blocks, $viewer, $this->isMember($viewer), $this->canManage($viewer));
            if ($german) {
                $item['translations'] = $content->blocksSource(AppNewsSource::KIND, (int) $key);
            }
        }
        if ($this->canManage($viewer)) {
            $item += $this->appSource()->meta((int) $key);
        }
        if ($this->canEditSite($viewer)) {
            $item['edit_url'] = $this->editor()?->editUrl($key);
        }
        return $item;
    }

    /** Sieht $viewer Blöcke nur für Mitglieder? (Wer die News pflegt, sieht alles.) */
    private function isMember(?User $viewer): bool
    {
        return $this->canManage($viewer) || BoardService::isRecipient($viewer);
    }

    /**
     * Für Bilder eines Beitrags (RichImageService): sieht $viewer (null = ohne Anmeldung) die News der App und den Block,
     * in dem das Bild steht?
     */
    public function canSeeImage(?User $viewer, int $newsId, ?string $uid = null): bool
    {
        if (!$this->inApp() || !$this->app->features()->enabled('news')) {
            return false;
        }
        $who = $viewer ?? $this->app->anonymous();
        if (!$who->can(Capability::ViewNews) && !$who->can(Capability::ManageNews)) {
            return false;
        }
        $row = $this->appSource()->row($newsId);
        if ($row === null) {
            return false;
        }
        $blocks = Blocks::decode($row['blocks'] ?? null, (string) ($row['body'] ?? ''));
        if ($uid !== null && Blocks::imageOnlyForMembers($this->app->contentTranslations()->allBlocks(AppNewsSource::KIND, $newsId, $blocks), $uid)) {
            return $this->isMember($viewer);
        }
        return true;
    }

    /**
     * @param array<string, mixed> $in title (Pflicht), blocks (oder body: ein Textblock)
     * @return array<string, mixed> der neue Beitrag wie item()
     */
    public function create(array $in, User $actor): array
    {
        $this->requireInApp();
        if (!array_key_exists('title', $in)) {
            throw ApiError::invalid(I18n::t('Bitte einen Titel für den Beitrag angeben.'));
        }
        [$data, $blocks] = $this->validate($in);
        $now = $this->app->time()->nowUtc();
        $db = $this->app->db;
        $id = $db->transaction(function () use ($db, $data, $blocks, $actor, $now, $in): int {
            $id = $db->insert('app_news', ['body' => ''] + $data + ['created_by' => $actor->id, 'created_at' => $now, 'updated_by' => $actor->id, 'updated_at' => $now]);
            // Bilder der Textblöcke gehören danach dem Beitrag (dafür braucht es seine ID).
            $columns = $blocks !== null ? $this->app->blocks()->columns($blocks, $actor, RichImageService::OWNER_NEWS, $id, false) : [];
            if (array_key_exists('cover', $in)) {
                $columns['cover'] = $this->claimCover($in['cover'], $actor, $id);
            }
            if ($columns !== []) {
                $db->update('app_news', $columns, ['id' => $id]);
            }
            $this->pruneImages($id);
            return $id;
        });
        return $this->item((string) $id, $actor);
    }

    /**
     * @param array<string, mixed> $in title, body (jeweils optional); updated_at: Stand, den die App geladen hat
     * @return array<string, mixed>
     */
    public function update(int $id, array $in, User $actor): array
    {
        $this->requireInApp();
        $row = $this->appSource()->row($id) ?? throw ApiError::notFound(I18n::t('Beitrag nicht gefunden.'));
        $loaded = $in['updated_at'] ?? null;
        if (is_string($loaded) && $loaded !== Time::utcToIso((string) $row['updated_at'])) {
            $by = $row['updated_by'] !== null ? $this->app->users->find((int) $row['updated_by'])?->name : null;
            throw new ApiError(409, 'conflict', $by !== null
                ? I18n::t('{name} hat den Beitrag inzwischen geändert. Bitte neu laden und deine Änderungen noch einmal eintragen.', ['name' => $by])
                : I18n::t('Jemand hat den Beitrag inzwischen geändert. Bitte neu laden und deine Änderungen noch einmal eintragen.'));
        }
        [$data, $blocks] = $this->validate($in);
        $content = $this->app->contentTranslations();
        // Fassungen in weiteren Sprachen (Plan „Mehrsprachigkeit“), geprüft gegen die deutschen Blöcke nach dieser Änderung
        $german = $blocks ?? Blocks::decode($row['blocks'] ?? null, (string) ($row['body'] ?? ''));
        $translations = [];
        foreach ($content->input($in['translations'] ?? null) as $locale => $fields) {
            $translations[$locale] = $content->blocksInput($fields, $german, $actor, RichImageService::OWNER_NEWS, $id, self::TITLE_MAX, self::BODY_MAX);
        }
        if ($blocks !== null) {
            $data += $this->app->blocks()->columns($blocks, $actor, RichImageService::OWNER_NEWS, $id, false);
        }
        if (array_key_exists('cover', $in)) {
            $data['cover'] = $this->claimCover($in['cover'], $actor, $id);
        }
        $this->app->db->transaction(function () use ($id, $data, $translations, $content, $actor): void {
            foreach ($translations as $locale => $fields) {
                $content->save(AppNewsSource::KIND, $id, $locale, $fields, $actor->id);
            }
            $this->app->db->update('app_news', $data + ['updated_by' => $actor->id, 'updated_at' => $this->app->time()->nowUtc()], ['id' => $id]);
        });
        // Bilder, die weder in einem Block noch als Titelbild stehen, werden gelöscht (es gibt keinen Verlauf).
        $this->pruneImages($id);
        return $this->item((string) $id, $actor, $translations !== []);
    }

    public function delete(int $id): void
    {
        $this->requireInApp();
        $this->appSource()->row($id) ?? throw ApiError::notFound(I18n::t('Beitrag nicht gefunden.'));
        $this->app->db->transaction(function () use ($id): void {
            $this->app->db->execute('DELETE FROM {app_news} WHERE id = ?', [$id]);
            $this->app->richImages()->deleteOwner(RichImageService::OWNER_NEWS, $id);
            $this->app->contentTranslations()->delete(AppNewsSource::KIND, $id);
        });
    }

    /**
     * Nach dem Wechsel der Quelle (SettingsService): Standardrolle anlegen bzw. entfernen und den Stand für
     * Benachrichtigungen neu beginnen, damit die Beiträge der anderen Quelle nicht auf einmal als neu gemeldet werden.
     */
    public function sourceChanged(string $before): void
    {
        $now = $this->sourceType();
        if ($now === $before) {
            return;
        }
        $features = $this->app->features();
        if ($features->enabled('news') && $this->managedType($now) !== $this->managedType($before)) {
            $this->app->roles()->featureChanged('news', $this->managedType($now), $features->roleLabel('news'), self::ROLE);
        }
        $this->app->settings->delete(PushService::NEWS_SETTING);
        if ($now === self::SOURCE_APP) {
            // Ohne Abruf von außen: gleich merken, was schon da ist; der nächste Beitrag wird dann gemeldet.
            $this->app->pushTriggers()->checkNews();
        }
    }

    /**
     * Titelbild übernehmen (Issue #351): ein hochgeladenes Bild (Entwurf von $actor, POST /rich-images) oder eines, das
     * der Beitrag schon hat. null oder leer: kein Titelbild.
     */
    private function claimCover(mixed $uid, User $actor, int $id): ?string
    {
        if ($uid === null || $uid === '') {
            return null;
        }
        if (!is_string($uid) || preg_match('/^[a-f0-9]{32}$/', $uid) !== 1) {
            throw ApiError::invalid(I18n::t('Das Titelbild ist ungültig.'));
        }
        $claimed = RichText::imageUids($this->app->richImages()->claim($actor, '<img data-image="' . $uid . '">', RichImageService::OWNER_NEWS, $id));
        return $claimed[0] ?? throw ApiError::invalid(I18n::t('Das Titelbild wurde nicht gefunden. Bitte noch einmal hochladen.'));
    }

    /** Bilder des Beitrags löschen, die weder in einem Block (Text oder Bild) noch als Titelbild stehen. */
    private function pruneImages(int $id): void
    {
        $row = $this->appSource()->row($id);
        if ($row === null) {
            return;
        }
        $keep = Blocks::imageUids(Blocks::decode($row['blocks'] ?? null, (string) ($row['body'] ?? '')));
        $cover = AppNewsSource::cover($row);
        if ($cover !== null) {
            $keep[] = $cover;
        }
        array_push($keep, ...$this->app->contentTranslations()->blockImages(AppNewsSource::KIND, $id));
        $this->app->richImages()->prune(RichImageService::OWNER_NEWS, $id, $keep);
    }

    public function appSource(): AppNewsSource
    {
        return $this->appSource ??= new AppNewsSource($this->app);
    }

    private function requireInApp(): void
    {
        if (!$this->inApp()) {
            throw new ApiError(409, 'not_in_app', I18n::t('Die Beiträge kommen hier nicht aus der App. Ein Admin kann das unter Einstellungen → Neuigkeiten ändern.'));
        }
    }

    /**
     * Geprüfter Titel und die Blöcke (null: Inhalt nicht angegeben).
     *
     * @param array<string, mixed> $in
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>|null}
     */
    private function validate(array $in): array
    {
        $data = [];
        if (array_key_exists('title', $in)) {
            $title = Text::line(is_string($in['title']) ? $in['title'] : '', self::TITLE_MAX + 1);
            if ($title === '') {
                throw ApiError::invalid(I18n::t('Bitte einen Titel für den Beitrag angeben.'));
            }
            if (mb_strlen($title) > self::TITLE_MAX) {
                throw ApiError::invalid(I18n::t('Der Titel darf höchstens {max} Zeichen lang sein.', ['max' => self::TITLE_MAX]));
            }
            $data['title'] = $title;
        }
        return [$data, $this->app->blocks()->fromInput($in, self::BODY_MAX)];
    }
}
