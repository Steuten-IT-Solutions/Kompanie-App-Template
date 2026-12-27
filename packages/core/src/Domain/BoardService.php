<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\Blocks\Blocks;
use KompanieApp\Core\Domain\Blocks\TextBlock;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Storage\BoardRepository;

/**
 * Schwarzes Brett (Issue #5, Umbau #172): dringende Nachrichten für alle Mitglieder und Anwärter, auf Wunsch auch öffentlich.
 *
 * - Jede Nachricht ist intern (audience members: wer das Brett liest, isRecipient) oder öffentlich (audience public:
 *   alle, auch ohne Anmeldung, wie bei eigenen Seiten). Das wählt, wer schreibt; ändern lässt es sich, solange sie gilt.
 *   Bestehende Nachrichten sind intern. Öffentlich sichtbar sind nur Titel, Inhalt, Anhänge, Zeiten und der Name des
 *   Verfassers; wer zuletzt geändert hat, der Mailversand und der Verlauf bleiben bei post_board.
 * - Enger als intern: nur für bestimmte Kompanien (audience company: wer das Brett liest und einer davon angehört,
 *   Kompanieliste) oder für bestimmte Personen (audience person: nur diese, sofern sie das Brett lesen). Die IDs stehen in
 *   audience_ids (mindestens eine). Alle mit post_board sehen auch diese Nachrichten (sie dürfen sie ändern und löschen).
 *   Benachrichtigung und Mail gehen nur an die, die die Nachricht lesen dürfen (readerIds).
 *
 * - Schreiben, ändern und vorzeitig löschen darf, wer das Recht post_board hat (nicht nur, wer sie geschrieben hat).
 * - Jede Nachricht hat einen Titel (reiner Text, ohne Längengrenze; Banner, Push und Betreff der Mail) und formatierten
 *   Inhalt (RichText, bereinigt nach Allowlist, mit Bildern über RichImageService; ohne Längengrenze), dazu beliebige
 *   Dateianhänge (AttachmentService), die alle sehen, die die Nachricht sehen, und die an der Mail hängen.
 * - Sichtbar bis zu einem frei wählbaren Enddatum (expires_at, UTC), standardmäßig LIFETIME Sekunden ab dem Schreiben;
 *   es muss nur in der Zukunft liegen und lässt sich ändern (verlängern und verkürzen), solange die Nachricht gilt.
 *   Danach liefert die API sie nicht mehr.
 * - Ändern sich Titel oder Inhalt, bekommt die Nachricht ein späteres updated_at (sie erscheint auf Geräten wieder, die
 *   sie ausgeblendet hatten, Issue #68); ändert sich nur das Enddatum, bleibt updated_at.
 * - Änderungsverfolgung: Erstellen, jede Änderung von Titel, Inhalt, Anhängen und Enddatum, der Mailversand und das vorzeitige
 *   Löschen werden mit Konto und Zeitpunkt (UTC) samt vorherigem und neuem Stand erfasst (board_message_revisions).
 *   Sichtbar nur mit post_board. Abgelaufene und gelöschte Nachrichten bleiben mit ihrem Verlauf HISTORY_KEEP_DAYS
 *   einsehbar; dann entfernt die Aufgabe board_cleanup sie samt Verlauf, Mailprotokoll und Bildern endgültig.
 * - Beim Schreiben bekommen alle Empfänger auf Wunsch eine Benachrichtigung (PushTriggers::boardPosted) und eine Mail
 *   (BoardMailService), beim Ändern nicht. Bei öffentlichen Nachrichten kommen zur Benachrichtigung die Geräte ohne
 *   Brett dazu (Gäste und Konten ohne view_board, Art board_public); die Mail geht weiter nur an die Empfänger.
 * - Inhalte je Sprache (Plan „Mehrsprachigkeit“, PR 9c, ContentTranslations): je weitere eingeschaltete Sprache ein
 *   eigener Titel und eigene Texte der Blöcke (Art KIND), beim Schreiben und Ändern über translations. Leser bekommen
 *   die Fassung ihrer Sprache (fehlt etwas: Deutsch und untranslated), Benachrichtigung und Mail gehen in der Sprache
 *   der Empfänger. Wer ans Brett schreibt, bekommt dazu source (deutsch, wenn die App in einer anderen Sprache läuft)
 *   und translations zum Bearbeiten. Änderungen der Fassungen stehen im Verlauf (REV_TRANSLATION).
 * - Lesebestätigung (Issue #576): Bei jeder neuen Nachricht hält die App fest, wer sie wann gelesen hat (markRead, die App
 *   meldet es, sobald die ganze Nachricht auf der Seite des Bretts zu sehen war). Gezählt werden alle mit Konto, die sie
 *   lesen dürfen (recipientIds), ohne den Verfasser. Zahl und Namen sehen nur der Verfasser und alle mit post_board
 *   (canSeeReads). Optional einmal eine Erinnerung nach 1–23 Stunden oder 1–30 Tagen (reminder_hours, vor dem Enddatum)
 *   an alle, die noch nicht gelesen haben (Aufgabe board_reminders, Art board_reminder). Ältere Nachrichten haben keine
 *   Lesedaten (reads_tracked).
 * - Die Liste besteht aus Einträgen mit kind: „message“ und für Mitglieder „poll“ (laufende Umfragen, Issue #4,
 *   PollService::boardItems); Clients überspringen unbekannte Arten.
 *
 * @phpstan-import-type BoardMessage from BoardRepository
 * @phpstan-import-type BoardRevision from BoardRepository
 * @phpstan-type BoardItem array<string, mixed>
 */
final class BoardService
{
    public const LIFETIME = 86400;
    public const HISTORY_KEEP_DAYS = 30;
    /** Höchstlänge des Texts aller Textblöcke zusammen (Bytes; mit Blöcken, Domain\Blocks\Blocks). */
    public const BODY_MAX = 1000000;
    public const TASK = 'board_cleanup';
    /** Erinnerungen an ungelesene Nachrichten (Issue #576): alle 15 Minuten prüfen */
    public const REMIND_TASK = 'board_reminders';
    public const REMIND_INTERVAL = 900;
    /** Erinnerung höchstens nach so vielen Tagen; darunter 1–23 Stunden */
    public const REMIND_MAX_DAYS = 30;
    public const KIND_MESSAGE = 'message';
    public const AUDIENCE_PUBLIC = 'public';
    public const AUDIENCE_MEMBERS = 'members';
    public const AUDIENCE_COMPANY = 'company';
    public const AUDIENCE_PERSON = 'person';
    public const AUDIENCES = [self::AUDIENCE_MEMBERS, self::AUDIENCE_PUBLIC, self::AUDIENCE_COMPANY, self::AUDIENCE_PERSON];
    /** Sichtbarkeiten mit ausgewählten Kompanien bzw. Personen (audience_ids) */
    public const TARGETED = [self::AUDIENCE_COMPANY, self::AUDIENCE_PERSON];

    public const REV_CREATED = 'created';
    public const REV_TITLE = 'title';
    public const REV_CONTENT = 'content';
    public const REV_EXPIRES = 'expires';
    public const REV_DELETED = 'deleted';
    public const REV_MAILED = 'mailed';
    public const REV_ATTACHMENTS = 'attachments';
    public const REV_AUDIENCE = 'audience';
    public const REV_TRANSLATION = 'translation';
    /** Erinnerung eingestellt, geändert oder entfernt (vorher/nachher: Zeitpunkt UTC oder null) */
    public const REV_REMINDER = 'reminder';
    /** Erinnerung verschickt (nachher: {recipients: Zahl}) */
    public const REV_REMINDED = 'reminded';
    /** Art in translations */
    public const KIND = 'board';
    /** Titel einer Fassung (der deutsche hat keine Grenze; die Tabelle translations schon) */
    public const TRANSLATION_TITLE_MAX = 1000;

    private ?BoardRepository $repo = null;
    /** @var array<int, list<int>> Konto => Kompanien (für canRead, je Anfrage einmal gelesen) */
    private array $companiesOf = [];
    /** @var list<int>|null alle Konten, die das Brett lesen (isRecipient), je Anfrage einmal gelesen */
    private ?array $recipients = null;

    public function __construct(private readonly App $app)
    {
    }

    public function repository(): BoardRepository
    {
        return $this->repo ??= new BoardRepository($this->app->db);
    }

    /**
     * Wer das Brett sieht und Benachrichtigungen dazu bekommt: alle mit view_board und einem Konto (anfangs Mitglieder
     * und Anwärter). Die einzige Stelle für diese Regel (API, Push, Mail, Typen der Benachrichtigungen).
     */
    public static function isRecipient(?User $user): bool
    {
        return $user !== null && $user->id > 0 && $user->can(Capability::ViewBoard);
    }

    /**
     * Darf $viewer (null = ohne Anmeldung) diese Nachricht lesen? Öffentliche alle, interne die Empfänger (isRecipient),
     * die für Kompanien die Empfänger, die einer davon angehören, die für Personen nur diese (sofern Empfänger); alle mit
     * post_board ohnehin. Die einzige Stelle für diese Regel (Liste, Bilder, Anhänge).
     *
     * @param array{audience: string, audience_ids: list<int>} $message
     */
    public function canRead(?User $viewer, array $message): bool
    {
        if ($message['audience'] === self::AUDIENCE_PUBLIC || self::seesAll($viewer)) {
            return true;
        }
        if (!self::isRecipient($viewer)) {
            return false;
        }
        /** @var User $viewer */
        return match ($message['audience']) {
            self::AUDIENCE_PERSON => in_array($viewer->id, $message['audience_ids'], true),
            self::AUDIENCE_COMPANY => array_intersect($message['audience_ids'], $this->companiesOf[$viewer->id] ??= $this->app->companies()->repository()->companyIdsOf($viewer->id)) !== [],
            default => true,
        };
    }

    /**
     * Alle Nachrichten sehen, mit letzter Änderung, Stand des Mailversands und Verlauf (view_board_history; post_board
     * setzt es voraus, Capability::READ_OF).
     */
    public static function seesAll(?User $viewer): bool
    {
        return $viewer !== null && $viewer->can(Capability::ViewBoardHistory);
    }

    /**
     * Wer eine Nachricht für Kompanien oder Personen bekommt (Benachrichtigung, Mail): Konto-IDs vor der Prüfung auf
     * isRecipient, die Push und Mail ohnehin machen; null bei intern und öffentlich (keine Einschränkung).
     *
     * @param array{audience: string, audience_ids: list<int>} $message
     * @return list<int>|null
     */
    public function readerIds(array $message): ?array
    {
        return match ($message['audience']) {
            self::AUDIENCE_PERSON => $message['audience_ids'],
            self::AUDIENCE_COMPANY => array_values(array_unique(array_merge([], ...array_map(fn (int $id): array => $this->app->companies()->repository()->memberIdsOf($id), $message['audience_ids'])))),
            default => null,
        };
    }

    /** readerIds einer gültigen Nachricht über ihre ID (null auch, wenn es sie nicht mehr gibt). @return list<int>|null */
    public function readerIdsOf(int $id): ?array
    {
        $message = $this->repository()->find($id);
        return $message === null ? null : $this->readerIds($message);
    }

    /**
     * Auswahl beim Schreiben (GET /board/audiences, post_board): Kompanien (nur bei eingeschaltetem Bereich Kompanien,
     * ohne aufgelöste) und Personen, die das Brett lesen (isRecipient), nach Namen.
     *
     * @return array{companies: list<array{id: int, name: string, short_name: string}>, people: list<array{id: int, name: string}>}
     */
    public function audiences(): array
    {
        $companies = [];
        if ($this->app->features()->enabled(CompanyService::FEATURE)) {
            foreach ($this->app->companies()->repository()->all() as $c) {
                if ($c['active']) {
                    $companies[] = ['id' => $c['id'], 'name' => $c['name'], 'short_name' => $c['short_name']];
                }
            }
        }
        $people = [];
        foreach ($this->app->users->list(false) as $u) {
            if (self::isRecipient($u)) {
                $people[] = ['id' => $u->id, 'name' => $u->name];
            }
        }
        return ['companies' => $companies, 'people' => $people];
    }

    /**
     * Gültige Nachrichten, die $viewer lesen darf (canRead; ohne Anmeldung nur öffentliche), neueste zuerst; danach für Mitglieder die laufenden Umfragen (Issue #4, kind „poll“, mit
     * has_voted), sofern der Bereich Umfragen an ist. Mit view_board_history zusätzlich, wer zuletzt geändert hat, und der
     * Stand des Mailversands.
     *
     * @return array{items: list<array<string, mixed>>}
     */
    public function list(?User $viewer = null): array
    {
        $active = array_values(array_filter($this->repository()->active($this->app->time()->nowUtc()), fn (array $m): bool => $this->canRead($viewer, $m)));
        $all = self::seesAll($viewer);
        $ids = array_column($active, 'id');
        $edits = $all ? $this->repository()->lastEdits($ids) : [];
        $mails = $all ? $this->app->boardMail()->summaries($ids) : [];
        $names = (new UserNames($this->app->users))->prime([...array_column($active, 'author_id'), ...array_column($edits, 'user_id')]);
        $files = $this->app->attachments()->many(AttachmentService::OWNER_BOARD, $ids);
        $targets = $this->targetNames($active, $names);
        $content = $this->app->contentTranslations();
        $tr = $content->locales() === [] ? [] : $content->ofMany(self::KIND, $ids);
        $reads = $this->readInfo($active, $viewer);
        $messages = array_map(fn (array $m): array => $this->format($m, $names, $all, $edits[$m['id']] ?? null, $mails[$m['id']] ?? null, $files[$m['id']] ?? [], $targets, $viewer, $tr[$m['id']] ?? []) + ($reads[$m['id']] ?? []), $active);
        return ['items' => [...$messages, ...$this->app->polls()->boardItems($viewer)]];
    }

    /**
     * Neue Nachricht.
     *
     * @param array<string, mixed> $in title, blocks (Inhalt aus Blöcken, Domain\Blocks\Blocks) oder text (formatierter
     *                                 Inhalt, ältere App), expires_at (optional, ISO 8601), audience (members Standard,
     *                                 public, company oder person), audience_ids (bei company und person),
     *                                 translations (Sprache => title, blocks: Kennung => Feld => Text; optional)
     * @return BoardItem
     */
    public function create(User $author, array $in): array
    {
        $given = $this->app->contentTranslations()->input($in['translations'] ?? null);
        $title = self::validTitle($in['title'] ?? null);
        $blocks = $this->validContent($in);
        $audience = self::validAudience($in['audience'] ?? self::AUDIENCE_MEMBERS);
        $audienceIds = $this->validTargets($audience, $in['audience_ids'] ?? null);
        $nowTs = $this->app->time()->timestamp();
        $now = gmdate('Y-m-d H:i:s', $nowTs);
        $expires = array_key_exists('expires_at', $in) && $in['expires_at'] !== null && $in['expires_at'] !== ''
            ? $this->validExpires($in['expires_at'])
            : gmdate('Y-m-d H:i:s', $nowTs + self::LIFETIME);
        $remindAt = $this->validReminder($in['reminder_hours'] ?? null, $nowTs, $expires);
        $files = $this->app->attachments()->resolve($author, $in['attachments'] ?? null, AttachmentService::OWNER_BOARD);
        $id = $this->app->db->transaction(function () use ($author, $title, $blocks, $now, $expires, $files, $audience, $audienceIds, $given, $remindAt): int {
            $id = $this->repository()->insert($title, Blocks::publicBody($blocks), $author->id, $now, $expires, $audience, $audienceIds, null, $remindAt);
            $columns = $this->app->blocks()->columns($blocks, $author, RichImageService::OWNER_BOARD, $id, false);
            $this->repository()->update($id, $columns);
            $this->app->attachments()->assign($files, AttachmentService::OWNER_BOARD, $id);
            $snapshot = ['title' => $title, 'body' => self::contentValue($columns), 'expires_at' => $expires, 'audience' => $audience];
            if ($audienceIds !== []) {
                $snapshot['audience_ids'] = $audienceIds;
            }
            if ($files !== []) {
                $snapshot['attachments'] = array_map(static fn (array $f): string => (string) $f['name'], $files);
            }
            if ($remindAt !== null) {
                $snapshot['remind_at'] = $remindAt;
            }
            $this->repository()->addRevision($id, $author->id, $now, self::REV_CREATED, null, self::json($snapshot));
            $this->saveTranslations($id, $given, $blocks, $author, $now);
            return $id;
        });
        if ($remindAt !== null) {
            $this->offerReminders();
        }
        return $this->one($id, $author);
    }

    /**
     * Titel, Inhalt, Enddatum und/oder Sichtbarkeit (audience) ändern, solange die Nachricht gilt (einzeln oder zusammen). Unverändertes ändert
     * nichts. Geänderter Titel oder Inhalt bekommt immer ein späteres updated_at als vorher, auch innerhalb derselben
     * Sekunde (Issue #68): Ausgeblendet merkt sich die App die Fassung über updated_at. Nur ein neues Enddatum lässt
     * updated_at unverändert (ausgeblendet bleibt ausgeblendet), ebenso eine neue Sichtbarkeit. Eine Benachrichtigung
     * gibt es beim Ändern nie, auch nicht, wenn eine Nachricht öffentlich wird.
     *
     * @param array<string, mixed> $in title, blocks oder text, expires_at, audience, audience_ids (bei company und person; ohne
     *                                 audience für die bisherige), attachments (alle Anhänge danach: Kennungen),
     *                                 translations (wie bei create; nur die genannten Sprachen und Felder)
     * @return BoardItem
     */
    public function update(User $actor, int $id, array $in): array
    {
        $message = $this->active($id);
        $given = $this->app->contentTranslations()->input($in['translations'] ?? null);
        $values = [];
        $audienceIds = $message['audience_ids'];
        if (array_key_exists('title', $in)) {
            $title = self::validTitle($in['title']);
            if ($title !== $message['title']) {
                $values['title'] = $title;
            }
        }
        $content = array_key_exists('blocks', $in) || array_key_exists('text', $in);
        $contentBefore = null;
        $german = Blocks::decode($message['blocks'], $message['body']);
        if ($content) {
            // Bilder nicht mehr verwendeter Fassungen bleiben (Verlauf), bis die Nachricht gelöscht wird (cleanup).
            $columns = $this->app->blocks()->columns($this->validContent($in), $actor, RichImageService::OWNER_BOARD, $id, false);
            if (self::contentValue($columns) !== self::contentValue($message)) {
                $values['body'] = $columns['body'];
                $values['blocks'] = $columns['blocks'];
                $contentBefore = self::contentValue($message);
                $german = Blocks::decode($columns['blocks'], $columns['body']);
            }
        }
        if (array_key_exists('expires_at', $in)) {
            $expires = $this->validExpires($in['expires_at']);
            if ($expires !== $message['expires_at']) {
                $values['expires_at'] = $expires;
            }
        }
        // Erinnerung (Issue #576): neu gerechnet ab dem Schreiben; nach dem Versand nicht mehr änderbar. Liegt sie nach einem
        // früheren Enddatum, fällt sie weg.
        $expiresAfter = $values['expires_at'] ?? $message['expires_at'];
        $remindAt = $message['remind_at'];
        if (array_key_exists('reminder_hours', $in)) {
            if ($message['reminded_at'] !== null) {
                throw ApiError::invalid(I18n::t('Die Erinnerung ist schon verschickt.'));
            }
            $remindAt = $this->validReminder($in['reminder_hours'], (int) strtotime($message['created_at'] . ' UTC'), $expiresAfter, true);
            if ($remindAt !== null && !$message['reads_tracked']) {
                // Ohne Lesedaten (ältere Nachricht) bekämen sonst alle die Erinnerung.
                throw ApiError::invalid(I18n::t('Für diese Nachricht gibt es keine Lesebestätigung (älter als die Funktion).'));
            }
        } elseif ($remindAt !== null && $message['reminded_at'] === null && $remindAt >= $expiresAfter) {
            $remindAt = null;
        }
        if ($remindAt !== $message['remind_at']) {
            $values['remind_at'] = $remindAt;
        }
        if (array_key_exists('audience', $in) || array_key_exists('audience_ids', $in)) {
            $audience = array_key_exists('audience', $in) ? self::validAudience($in['audience']) : $message['audience'];
            // Gleiche Sichtbarkeit ohne neue Auswahl: die bisherigen Kompanien bzw. Personen bleiben.
            $ids = !array_key_exists('audience_ids', $in) && $audience === $message['audience'] ? $message['audience_ids'] : $this->validTargets($audience, $in['audience_ids'] ?? null);
            if ($audience !== $message['audience'] || $ids !== $message['audience_ids']) {
                $values['audience'] = $audience;
                $values['audience_ids'] = BoardRepository::ids($ids);
                $audienceIds = $ids;
            }
        }
        if (!array_key_exists('title', $in) && !$content && !array_key_exists('expires_at', $in) && !array_key_exists('attachments', $in) && !array_key_exists('audience', $in) && !array_key_exists('audience_ids', $in) && !array_key_exists('reminder_hours', $in) && $given === []) {
            throw ApiError::invalid(I18n::t('Bitte Titel, Inhalt, Anhänge, Enddatum, Sichtbarkeit oder Erinnerung angeben.'));
        }
        // Anhänge: die genannten Kennungen sind danach genau die Anhänge (neue Entwürfe kommen dazu, fehlende gehen).
        $files = null;
        $before = [];
        if (array_key_exists('attachments', $in)) {
            $files = $this->app->attachments()->resolve($actor, $in['attachments'], AttachmentService::OWNER_BOARD, $id);
            $current = $this->app->attachments()->of(AttachmentService::OWNER_BOARD, $id);
            $before = array_map(static fn (array $f): string => (string) $f['name'], $current);
            if (array_column($files, 'uid') === array_column($current, 'uid')) {
                $files = null;
            }
        }
        $translated = $given !== [] && $this->translationsChange($id, $given, $german, $actor);
        if ($values === [] && $files === null && !$translated) {
            return $this->one($id, $actor);
        }
        $now = $this->app->time()->nowUtc();
        if (isset($values['title']) || isset($values['body']) || $files !== null || $translated) {
            $updated = $now;
            if ($updated <= $message['updated_at']) {
                $updated = gmdate('Y-m-d H:i:s', (int) strtotime($message['updated_at'] . ' UTC') + 1);
            }
            $values['updated_at'] = $updated;
        }
        $this->app->db->transaction(function () use ($id, $values, $message, $actor, $now, $files, $before, $audienceIds, $contentBefore, $given, $german): void {
            if ($values !== []) {
                $this->repository()->update($id, $values);
            }
            if ($files !== null) {
                $this->app->attachments()->assign($files, AttachmentService::OWNER_BOARD, $id);
                $after = array_map(static fn (array $f): string => (string) $f['name'], $files);
                $this->repository()->addRevision($id, $actor->id, $now, self::REV_ATTACHMENTS, self::json($before), self::json($after));
            }
            if (isset($values['title'])) {
                $this->repository()->addRevision($id, $actor->id, $now, self::REV_TITLE, $message['title'], $values['title']);
            }
            if (isset($values['body'])) {
                $this->repository()->addRevision($id, $actor->id, $now, self::REV_CONTENT, $contentBefore, self::contentValue(['body' => (string) $values['body'], 'blocks' => $values['blocks'] ?? null]));
            }
            if (isset($values['expires_at'])) {
                $this->repository()->addRevision($id, $actor->id, $now, self::REV_EXPIRES, $message['expires_at'], $values['expires_at']);
            }
            if (isset($values['audience'])) {
                $after = ['audience' => (string) $values['audience'], 'audience_ids' => $audienceIds];
                $this->repository()->addRevision($id, $actor->id, $now, self::REV_AUDIENCE, self::audienceValue($message), self::audienceValue($after));
            }
            if (array_key_exists('remind_at', $values)) {
                $this->repository()->addRevision($id, $actor->id, $now, self::REV_REMINDER, $message['remind_at'], $values['remind_at']);
            }
            $this->saveTranslations($id, $given, $german, $actor, $now);
        });
        if (($values['remind_at'] ?? null) !== null) {
            $this->offerReminders();
        }
        return $this->one($id, $actor);
    }

    /** Vorzeitig löschen: mit Konto und Zeitpunkt im Verlauf; ausstehende Mails gehen nicht mehr raus. */
    public function delete(User $actor, int $id): void
    {
        $message = $this->active($id);
        $now = $this->app->time()->nowUtc();
        $this->app->db->transaction(function () use ($id, $actor, $now, $message): void {
            $this->repository()->markDeleted($id, $now, $actor->id);
            $this->repository()->addRevision($id, $actor->id, $now, self::REV_DELETED, self::json(['expires_at' => $message['expires_at']]), null);
        });
        $this->app->boardMail()->cancel($id);
    }

    /** Mailversand im Verlauf vermerken (BoardMailService::queue). */
    public function noteMailed(int $id, int $userId, int $recipients): void
    {
        $this->repository()->addRevision($id, $userId, $this->app->time()->nowUtc(), self::REV_MAILED, null, self::json(['recipients' => $recipients]));
    }

    /**
     * Verlauf einer Nachricht (auch abgelaufen oder gelöscht, solange aufbewahrt). Nur für view_board_history (Route).
     *
     * @return array{message: array<string, mixed>, revisions: list<array<string, mixed>>, mail: array<string, mixed>|null}
     */
    public function history(int $id, ?User $viewer = null): array
    {
        $message = $this->repository()->find($id) ?? throw ApiError::notFound(I18n::t('Diese Nachricht gibt es nicht mehr.'));
        $revisions = $this->repository()->revisions([$id])[$id] ?? [];
        $names = (new UserNames($this->app->users))->prime([$message['author_id'], $message['deleted_by'], ...array_column($revisions, 'user_id')]);
        // Namen auch für die Sichtbarkeiten im Verlauf
        $shown = [$message];
        foreach ($revisions as $r) {
            if ($r['action'] === self::REV_AUDIENCE) {
                $shown[] = self::parseAudience($r['before_value']);
                $shown[] = self::parseAudience($r['after_value']);
            } elseif ($r['action'] === self::REV_CREATED) {
                $created = json_decode((string) $r['after_value'], true);
                if (is_array($created) && is_string($created['audience'] ?? null) && is_array($created['audience_ids'] ?? null)) {
                    $shown[] = ['audience' => $created['audience'], 'audience_ids' => array_values(array_filter($created['audience_ids'], 'is_int'))];
                }
            }
        }
        $targets = $this->targetNames($shown, $names);
        return [
            'message' => $this->formatEnded($message, $names, null, $targets, $viewer),
            'revisions' => array_map(fn (array $r): array => $this->formatRevision($r, $names, $targets, $viewer), $revisions),
            'mail' => $this->app->boardMail()->summaries([$id])[$id] ?? null,
            'mail_log' => $this->app->boardMail()->log($id),
        ];
    }

    /**
     * Abgelaufene und gelöschte Nachrichten der letzten HISTORY_KEEP_DAYS Tage (Bereich „Verlauf“ auf der Seite des
     * Bretts), zuletzt beendete zuerst. Nur für view_board_history (Route).
     *
     * @return array{items: list<array<string, mixed>>, keep_days: int}
     */
    public function ended(?User $viewer = null): array
    {
        $nowTs = $this->app->time()->timestamp();
        $ended = $this->repository()->ended(gmdate('Y-m-d H:i:s', $nowTs), gmdate('Y-m-d H:i:s', $nowTs - self::HISTORY_KEEP_DAYS * 86400));
        $names = (new UserNames($this->app->users))->prime([...array_column($ended, 'author_id'), ...array_column($ended, 'deleted_by')]);
        $files = $this->app->attachments()->many(AttachmentService::OWNER_BOARD, array_column($ended, 'id'));
        $targets = $this->targetNames($ended, $names);
        return ['items' => array_map(fn (array $m): array => $this->formatEnded($m, $names, $files[$m['id']] ?? [], $targets, $viewer), $ended), 'keep_days' => self::HISTORY_KEEP_DAYS];
    }

    /**
     * Bild oder Anhang einer Nachricht ansehen (RichImageService::canView, AttachmentService::canView): solange sie gilt
     * wie die Nachricht selbst (öffentliche auch ohne Anmeldung, $viewer null), danach (im Verlauf) nur mit view_board_history.
     */
    public function canSeeImage(?User $viewer, int $messageId, ?string $uid = null): bool
    {
        if (!$this->app->features()->enabled('board')) {
            return false;
        }
        if (self::seesAll($viewer)) {
            return $this->repository()->find($messageId) !== null;
        }
        $message = $this->repository()->findActive($messageId, $this->app->time()->nowUtc());
        if ($message === null || !$this->canRead($viewer, $message)) {
            return false;
        }
        // Bilder in Blöcken nur für Mitglieder: auch bei öffentlichen Nachrichten nur für Empfänger
        return $uid === null || self::isRecipient($viewer) || !Blocks::imageOnlyForMembers($this->app->contentTranslations()->allBlocks(self::KIND, $messageId, Blocks::decode($message['blocks'], $message['body'])), $uid);
    }

    /**
     * Formatierter Inhalt einer Nachricht in einem Stück für die Mail an $recipient (alle Blöcke, auch die nur für
     * Mitglieder: Mails gehen nur an Empfänger, isRecipient), Bilder als data-image.
     *
     * @param array{body: string, blocks: string|null} $message
     */
    public function mailHtml(array $message, ?User $recipient = null): string
    {
        return $this->app->blocks()->html(Blocks::decode($message['blocks'], $message['body']), true, $recipient);
    }

    /**
     * Titel und Inhalt für die Mail in der Sprache der Anfrage (I18n::in mit der Sprache des Empfängers): die Fassung
     * dieser Sprache, fehlende Teile deutsch.
     *
     * @param BoardMessage $message
     * @param array<string, array<string, string>>|null $tr Fassungen (ContentTranslations::of), ohne Angabe gelesen
     * @return array{0: string, 1: string} Titel, formatierter Inhalt (Bilder als data-image)
     */
    public function mailParts(array $message, ?User $recipient = null, ?array $tr = null): array
    {
        [$title, $blocks] = $this->localized($message, $tr);
        return [$title, $this->app->blocks()->html($blocks, true, $recipient)];
    }

    /** Titel einer Nachricht in $locale (für die Benachrichtigung); fehlt die Fassung, der deutsche. */
    public function titleIn(int $id, string $title, string $locale): string
    {
        if ($locale === I18n::base()) {
            return $title;
        }
        $own = $this->app->contentTranslations()->of(self::KIND, $id)[$locale]['title'] ?? '';
        return $own !== '' ? $own : $title;
    }

    /**
     * Wie mailHtml für eine Anfrage vor dem Speichern (Prüfung der Mailgröße); null bei ungültigem Inhalt (den meldet
     * create).
     *
     * @param array<string, mixed> $in
     */
    public function inputMailHtml(array $in, User $author): ?string
    {
        try {
            return $this->app->blocks()->html($this->validContent($in), true, $author);
        } catch (ApiError) {
            return null;
        }
    }

    /**
     * Aufgabe board_cleanup: Nachrichten, die vor mehr als HISTORY_KEEP_DAYS Tagen endeten (abgelaufen oder gelöscht),
     * samt Verlauf, Mailprotokoll und Bildern endgültig löschen; dazu nie gespeicherte Bildentwürfe.
     */
    public function cleanup(): int
    {
        $before = gmdate('Y-m-d H:i:s', $this->app->time()->timestamp() - self::HISTORY_KEEP_DAYS * 86400);
        $ids = $this->repository()->endedBefore($before);
        $orphans = $this->repository()->deleteOrphanRevisions($before);
        $deleted = $this->repository()->deleteMany($ids);
        foreach (array_unique([...$ids, ...$orphans]) as $gone) {
            $this->app->contentTranslations()->delete(self::KIND, (int) $gone);
        }
        $this->app->richImages()->repository()->deleteOwners(RichImageService::OWNER_BOARD, array_values(array_unique([...$ids, ...$orphans])));
        $this->app->attachments()->deleteOwners(AttachmentService::OWNER_BOARD, array_values(array_unique([...$ids, ...$orphans])));
        $this->app->richImages()->cleanupDrafts();
        $this->app->attachments()->cleanupDrafts();
        return $deleted;
    }

    /* ---------------------------------------------------------------- */
    /* Lesebestätigung (Issue #576)                                      */
    /* ---------------------------------------------------------------- */

    /**
     * Zahl und Namen der Lesenden sehen: wer die Nachricht geschrieben hat und alle, die ans Brett schreiben.
     *
     * @param array{author_id: int} $message
     */
    public static function canSeeReads(?User $viewer, array $message): bool
    {
        return $viewer !== null && $viewer->id > 0 && ($viewer->id === $message['author_id'] || $viewer->can(Capability::PostBoard));
    }

    /**
     * Wer bei einer Nachricht zählt: alle mit Konto, die sie lesen dürfen (isRecipient, bei Kompanien und Personen nur
     * diese, readerIds), ohne den Verfasser.
     *
     * @param array{author_id: int, audience: string, audience_ids: list<int>} $message
     * @return list<int>
     */
    public function recipientIds(array $message): array
    {
        if ($this->recipients === null) {
            $this->recipients = [];
            foreach ($this->app->users->list(false) as $u) {
                if (self::isRecipient($u)) {
                    $this->recipients[] = $u->id;
                }
            }
        }
        $only = $this->readerIds($message);
        $ids = $only === null ? $this->recipients : array_values(array_intersect($this->recipients, $only));
        return array_values(array_filter($ids, static fn (int $id): bool => $id !== $message['author_id']));
    }

    /**
     * Angaben zum Lesen je Nachricht für $viewer: read (hat $viewer sie gelesen; nur, wer zählt), reads (gelesen/alle,
     * canSeeReads) und reminder (Erinnerung: Stunden nach dem Schreiben, Zeitpunkt, verschickt; canSeeReads).
     *
     * @param list<BoardMessage> $messages
     * @return array<int, array<string, mixed>>
     */
    private function readInfo(array $messages, ?User $viewer): array
    {
        if ($viewer === null || $viewer->id <= 0) {
            return [];
        }
        $tracked = array_values(array_filter($messages, static fn (array $m): bool => $m['reads_tracked']));
        $own = self::isRecipient($viewer) ? $this->repository()->readBy(array_column($tracked, 'id'), $viewer->id) : [];
        $managed = array_values(array_filter($tracked, static fn (array $m): bool => self::canSeeReads($viewer, $m)));
        $reads = $this->repository()->reads(array_column($managed, 'id'));
        $out = [];
        foreach ($messages as $m) {
            $info = [];
            if ($m['reads_tracked'] && self::isRecipient($viewer) && $viewer->id !== $m['author_id']) {
                $info['read'] = isset($own[$m['id']]);
            }
            if (self::canSeeReads($viewer, $m)) {
                if ($m['reads_tracked']) {
                    $ids = $this->recipientIds($m);
                    $info['reads'] = ['read' => count(array_intersect_key($reads[$m['id']] ?? [], array_flip($ids))), 'total' => count($ids)];
                }
                $info['reminder'] = $this->reminderInfo($m);
            }
            if ($info !== []) {
                $out[$m['id']] = $info;
            }
        }
        return $out;
    }

    /**
     * @param BoardMessage $m
     * @return array{hours: int, at: string|null, sent_at: string|null}|null
     */
    private function reminderInfo(array $m): ?array
    {
        $at = $m['reminded_at'] !== null ? null : $m['remind_at'];
        if ($at === null && $m['reminded_at'] === null) {
            return null;
        }
        $hours = $m['remind_at'] !== null ? (int) round(((int) strtotime($m['remind_at'] . ' UTC') - (int) strtotime($m['created_at'] . ' UTC')) / 3600) : 0;
        return ['hours' => $hours, 'at' => Time::utcToIso($at), 'sent_at' => Time::utcToIso($m['reminded_at'])];
    }

    /**
     * Gelesen (POST /board/read): die App meldet die Nachrichten, die $viewer ganz gesehen hat, auch gesammelt nach einer
     * Zeit ohne Netz. Unbekannte, abgelaufene, ältere (ohne Lesedaten), eigene und nicht lesbare werden übergangen.
     *
     * @return array{marked: int}
     */
    public function markRead(User $viewer, mixed $ids): array
    {
        if (!is_array($ids) || $ids === [] || count($ids) > 200) {
            throw ApiError::invalid(I18n::t('ids muss eine Liste von 1 bis 200 IDs sein.'));
        }
        if (!self::isRecipient($viewer)) {
            return ['marked' => 0];
        }
        $wanted = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw ApiError::invalid(I18n::t('ids muss eine Liste von 1 bis 200 IDs sein.'));
            }
            $wanted[$id] = true;
        }
        $valid = [];
        foreach ($this->repository()->active($this->app->time()->nowUtc()) as $m) {
            if (isset($wanted[$m['id']]) && $m['reads_tracked'] && $m['author_id'] !== $viewer->id && $this->canRead($viewer, $m)) {
                $valid[] = $m['id'];
            }
        }
        return ['marked' => $this->repository()->markRead($valid, $viewer->id, $this->app->time()->nowUtc())];
    }

    /**
     * Wer eine Nachricht gelesen hat und wer noch nicht (GET /board/{id}/reads): nur für den Verfasser und alle mit
     * post_board; auch im Verlauf (abgelaufen oder gelöscht), solange sie aufbewahrt wird.
     *
     * @return array{read: list<array{name: string|null, at: string|null}>, unread: list<array{name: string|null}>, reminder: array<string, mixed>|null}
     */
    public function readers(?User $viewer, int $id): array
    {
        $m = $this->repository()->find($id);
        if ($m === null || !self::canSeeReads($viewer, $m)) {
            throw ApiError::notFound(I18n::t('Diese Nachricht gibt es nicht mehr.'));
        }
        if (!$m['reads_tracked']) {
            throw ApiError::notFound(I18n::t('Für diese Nachricht gibt es keine Lesebestätigung (älter als die Funktion).'));
        }
        $ids = $this->recipientIds($m);
        $reads = $this->repository()->reads([$id])[$id] ?? [];
        $names = (new UserNames($this->app->users))->prime($ids);
        $read = [];
        $unread = [];
        foreach ($ids as $uid) {
            if (isset($reads[$uid])) {
                $read[] = ['name' => $names->name($uid), 'at' => Time::utcToIso($reads[$uid]), 'sort' => $reads[$uid]];
            } else {
                $unread[] = ['name' => $names->name($uid)];
            }
        }
        usort($read, static fn (array $a, array $b): int => strcmp($a['sort'], $b['sort']));
        usort($unread, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
        return [
            'read' => array_map(static fn (array $r): array => ['name' => $r['name'], 'at' => $r['at']], $read),
            'unread' => $unread,
            'reminder' => $this->reminderInfo($m),
        ];
    }

    /**
     * Aufgabe board_reminders: fällige Erinnerungen einmal an alle, die die Nachricht noch nicht gelesen haben (Art
     * board_reminder, Push und Mail), mit Vermerk im Verlauf. Gibt die Zahl der Nachrichten zurück.
     */
    public function sendReminders(): int
    {
        $now = $this->app->time()->nowUtc();
        $count = 0;
        foreach ($this->repository()->dueReminders($now) as $m) {
            if (!$this->repository()->claimReminder($m['id'], $now)) {
                continue;
            }
            $reads = $this->repository()->reads([$m['id']])[$m['id']] ?? [];
            $unread = array_values(array_filter($this->recipientIds($m), static fn (int $uid): bool => !isset($reads[$uid])));
            $this->repository()->addRevision($m['id'], $m['author_id'], $now, self::REV_REMINDED, null, self::json(['recipients' => count($unread)]));
            if ($unread !== []) {
                $this->app->pushTriggers()->boardReminder($m, $unread);
            }
            $count++;
        }
        return $count;
    }

    /** Die Art „Erinnerung an ungelesene Nachrichten“ beim ersten Mal allen bestehenden Abos anbieten (anfangs an). */
    private function offerReminders(): void
    {
        try {
            $this->app->push()->offerTypeToExisting(PushService::TYPE_BOARD_REMINDER);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Benachrichtigungen „board_reminder“ nicht eingeschaltet: ' . $e->getMessage());
        }
    }

    /**
     * Erinnerung: 1–23 Stunden oder 1–REMIND_MAX_DAYS ganze Tage (in Stunden) nach $fromTs, vor dem Enddatum; beim
     * Ändern ($future) auch nach jetzt. null/'' = keine.
     */
    private function validReminder(mixed $hours, int $fromTs, string $expires, bool $future = false): ?string
    {
        if ($hours === null || $hours === '' || $hours === 0) {
            return null;
        }
        if (!is_int($hours) || $hours < 1 || ($hours > 23 && ($hours % 24 !== 0 || $hours > self::REMIND_MAX_DAYS * 24))) {
            throw ApiError::invalid(I18n::t('Erinnerung: 1 bis 23 Stunden oder 1 bis {days} Tage.', ['days' => self::REMIND_MAX_DAYS]));
        }
        $at = gmdate('Y-m-d H:i:s', $fromTs + $hours * 3600);
        if ($at >= $expires) {
            throw ApiError::invalid(I18n::t('Die Erinnerung muss vor dem Ende der Nachricht liegen.'));
        }
        if ($future && $at <= $this->app->time()->nowUtc()) {
            throw ApiError::invalid(I18n::t('Dieser Zeitpunkt für die Erinnerung ist schon vorbei.'));
        }
        return $at;
    }

    /** @return BoardMessage */
    public function active(int $id): array
    {
        return $this->repository()->findActive($id, $this->app->time()->nowUtc())
            ?? throw ApiError::notFound(I18n::t('Diese Nachricht gibt es nicht mehr (abgelaufen oder gelöscht).'));
    }

    /** @return BoardItem */
    public function one(int $id, ?User $viewer = null): array
    {
        $all = self::seesAll($viewer);
        $edit = $all ? ($this->repository()->lastEdits([$id])[$id] ?? null) : null;
        $mail = $all ? ($this->app->boardMail()->summaries([$id])[$id] ?? null) : null;
        $message = $this->active($id);
        $names = new UserNames($this->app->users);
        $tr = $this->app->contentTranslations()->locales() === [] ? [] : $this->app->contentTranslations()->of(self::KIND, $id);
        return $this->format($message, $names, $all, $edit, $mail, $this->app->attachments()->of(AttachmentService::OWNER_BOARD, $id), $this->targetNames([$message], $names), $viewer, $tr)
            + ($this->readInfo([$message], $viewer)[$id] ?? []);
    }

    /**
     * Titel und Blöcke in der Sprache der Anfrage (ContentTranslations::current), dazu übersetzbare und übersetzte
     * Felder; auf Deutsch (oder ohne weitere Sprache) die deutsche Fassung mit 0, 0.
     *
     * @param BoardMessage $m
     * @param array<string, array<string, string>>|null $tr Fassungen (Sprache => Feld => Text), ohne Angabe gelesen
     * @return array{0: string, 1: list<array<string, mixed>>, 2: int, 3: int}
     */
    private function localized(array $m, ?array $tr = null): array
    {
        $german = Blocks::decode($m['blocks'], $m['body']);
        $current = $this->app->contentTranslations()->current();
        if ($current === null) {
            return [$m['title'], $german, 0, 0];
        }
        $tr ??= $this->app->contentTranslations()->of(self::KIND, $m['id']);
        return ContentTranslations::blocksIn($m['title'], $german, $tr[$current] ?? []);
    }

    /**
     * Ändern die gesendeten Fassungen etwas? Prüft sie dabei (wirft bei Fehlern), ohne Bilder zu übernehmen.
     *
     * @param array<string, array<string, mixed>> $given Sprache => title, blocks (ContentTranslations::input)
     * @param list<array<string, mixed>> $german
     */
    private function translationsChange(int $id, array $given, array $german, User $actor): bool
    {
        $stored = $this->app->contentTranslations()->of(self::KIND, $id);
        $blocks = $this->app->blocks();
        foreach ($given as $locale => $fields) {
            if (array_key_exists('title', $fields)) {
                $title = Text::line(is_string($fields['title']) ? $fields['title'] : '', self::TRANSLATION_TITLE_MAX + 1);
                if ($title !== ($stored[$locale]['title'] ?? '')) {
                    return true;
                }
            }
            if (array_key_exists('blocks', $fields)) {
                $tr = $blocks->validateTranslation($german, $fields['blocks'], self::BODY_MAX);
                if ($tr !== Blocks::decodeTranslation($stored[$locale]['blocks'] ?? null)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Fassungen speichern (Bilder darin gehören danach der Nachricht) und je Sprache mit vorher und nachher im Verlauf
     * vermerken, wenn sich etwas ändert.
     *
     * @param array<string, array<string, mixed>> $given Sprache => title, blocks (ContentTranslations::input)
     * @param list<array<string, mixed>> $german die deutschen Blöcke nach dieser Änderung
     */
    private function saveTranslations(int $id, array $given, array $german, User $actor, string $now): void
    {
        if ($given === []) {
            return;
        }
        $content = $this->app->contentTranslations();
        $stored = $content->of(self::KIND, $id);
        foreach ($given as $locale => $fields) {
            $save = $content->blocksInput($fields, $german, $actor, RichImageService::OWNER_BOARD, $id, self::TRANSLATION_TITLE_MAX, self::BODY_MAX);
            $before = $stored[$locale] ?? [];
            $after = array_filter(array_merge($before, $save), static fn (string $v): bool => $v !== '');
            if ($after == $before) {
                continue;
            }
            $content->save(self::KIND, $id, $locale, $save, $actor->id);
            $this->repository()->addRevision($id, $actor->id, $now, self::REV_TRANSLATION, $before === [] ? null : $this->translationValue($locale, $german, $before), $after === [] ? null : $this->translationValue($locale, $german, $after));
        }
    }

    /**
     * Fassung für den Verlauf: Sprache, Titel (leer: keiner) und Inhalt wie contentValue (fehlende Texte deutsch).
     *
     * @param list<array<string, mixed>> $german
     * @param array<string, string> $fields
     */
    private function translationValue(string $locale, array $german, array $fields): string
    {
        [, $blocks] = ContentTranslations::blocksIn('', $german, $fields);
        $body = Blocks::publicBody($blocks);
        return self::json(['locale' => $locale, 'title' => $fields['title'] ?? '', 'body' => self::contentValue(['body' => $body, 'blocks' => Blocks::encode($blocks, $body)])]);
    }

    /**
     * @param BoardMessage $m
     * @param array{user_id: int, created_at: string}|null $edit
     * @param array<string, mixed>|null $mail
     * @param list<array<string, mixed>> $files Anhänge
     * @param array{companies: array<int, string>} $targets Namen der Kompanien (targetNames)
     * @param array<string, array<string, string>> $tr Fassungen der Nachricht (Sprache => Feld => Text)
     * @return BoardItem
     */
    private function format(array $m, UserNames $names, bool $all = false, ?array $edit = null, ?array $mail = null, array $files = [], array $targets = ['companies' => []], ?User $viewer = null, array $tr = []): array
    {
        $member = $all || self::isRecipient($viewer);
        [$title, $blocks, $total, $done] = $this->localized($m, $tr);
        $untranslated = ContentTranslations::untranslated($total, $done);
        $out = [
            'kind' => self::KIND_MESSAGE,
            'id' => $m['id'],
            'title' => $title,
            // text: Textblöcke für alle (ältere App); blocks: alle Blöcke, die $viewer sieht
            'text' => $this->app->richImages()->render($total > 0 ? Blocks::publicBody($blocks) : $m['body']),
            'blocks' => $this->app->blocks()->forViewer($blocks, $viewer, $member, $all),
            'excerpt' => $this->app->blocks()->plain($blocks, $member, $viewer),
            'author_name' => $this->app->guestHidden()->hiddenFrom($viewer, $m['author_id']) ? GuestHiddenService::label() : $names->name($m['author_id']),
            'created_at' => Time::utcToIso($m['created_at']),
            'updated_at' => Time::utcToIso($m['updated_at']),
            'expires_at' => Time::utcToIso($m['expires_at']),
            'audience' => $m['audience'],
            'attachments' => array_map(fn (array $f): array => $this->app->attachments()->format($f), $files),
        ];
        if ($untranslated !== null) {
            $out['untranslated'] = $untranslated;
        }
        // Für wen: Kompanien sehen alle, die die Nachricht lesen; ausgewählte Personen nur view_board_history (Empfänger sehen nur,
        // dass sie für sie bestimmt ist).
        if ($m['audience'] === self::AUDIENCE_COMPANY || ($all && $m['audience'] === self::AUDIENCE_PERSON)) {
            $out['audience_names'] = $this->namesOf($m, $names, $targets);
        }
        if ($all && in_array($m['audience'], self::TARGETED, true)) {
            $out['audience_ids'] = $m['audience_ids'];
        }
        if ($all) {
            $out['last_edit'] = $edit === null ? null : ['name' => $names->name($edit['user_id']), 'at' => Time::utcToIso($edit['created_at'])];
            $out['mail'] = $mail;
            $content = $this->app->contentTranslations();
            if ($content->locales() !== []) {
                // Zum Bearbeiten: die deutsche Fassung (läuft die App in einer anderen Sprache) und alle Fassungen
                if ($content->current() !== null) {
                    $german = Blocks::decode($m['blocks'], $m['body']);
                    $out['source'] = ['title' => $m['title'], 'blocks' => $this->app->blocks()->forViewer($german, $viewer, true, true)];
                }
                $out['translations'] = $content->blocksSourceOf($tr);
            }
        }
        return $out;
    }

    /**
     * @param BoardMessage $m
     * @param list<array<string, mixed>>|null $files Anhänge (ohne Angabe gelesen)
     * @param array{companies: array<int, string>} $targets Namen der Kompanien (targetNames)
     * @return array<string, mixed>
     */
    private function formatEnded(array $m, UserNames $names, ?array $files = null, array $targets = ['companies' => []], ?User $viewer = null): array
    {
        $files ??= $this->app->attachments()->of(AttachmentService::OWNER_BOARD, $m['id']);
        $blocks = Blocks::decode($m['blocks'], $m['body']);
        $out = [
            'id' => $m['id'],
            'title' => $m['title'],
            'text' => $this->app->richImages()->render($m['body']),
            'blocks' => $this->app->blocks()->forViewer($blocks, $viewer, true, true),
            'excerpt' => $this->app->blocks()->plain($blocks, true, $viewer),
            'author_name' => $names->name($m['author_id']),
            'created_at' => Time::utcToIso($m['created_at']),
            'updated_at' => Time::utcToIso($m['updated_at']),
            'expires_at' => Time::utcToIso($m['expires_at']),
            'deleted_at' => Time::utcToIso($m['deleted_at']),
            'deleted_by_name' => $m['deleted_by'] !== null ? $names->name($m['deleted_by']) : null,
            'active' => $m['deleted_at'] === null && $m['expires_at'] > $this->app->time()->nowUtc(),
            'audience' => $m['audience'],
            'attachments' => array_map(fn (array $f): array => $this->app->attachments()->format($f), $files),
        ];
        // Nur für view_board_history (Verlauf)
        if (in_array($m['audience'], self::TARGETED, true)) {
            $out['audience_ids'] = $m['audience_ids'];
            $out['audience_names'] = $this->namesOf($m, $names, $targets);
        }
        return $out;
    }

    /**
     * Namen der Kompanien aus den Nachrichten in einer Abfrage (nur wenn eine für Kompanien dabei ist); die Namen der
     * Personen holt $names in einer Abfrage dazu.
     *
     * @param list<array{audience: string, audience_ids: list<int>}> $messages
     * @return array{companies: array<int, string>}
     */
    private function targetNames(array $messages, UserNames $names): array
    {
        $companies = false;
        $people = [];
        foreach ($messages as $m) {
            if ($m['audience'] === self::AUDIENCE_COMPANY) {
                $companies = true;
            } elseif ($m['audience'] === self::AUDIENCE_PERSON) {
                $people = [...$people, ...$m['audience_ids']];
            }
        }
        if ($people !== []) {
            $names->prime($people);
        }
        if (!$companies) {
            return ['companies' => []];
        }
        return ['companies' => array_column($this->app->companies()->repository()->all(), 'name', 'id')];
    }

    /**
     * Namen der ausgewählten Kompanien bzw. Personen (gelöschte fehlen).
     *
     * @param array{audience: string, audience_ids: list<int>} $m
     * @param array{companies: array<int, string>} $targets
     * @return list<string>
     */
    private function namesOf(array $m, UserNames $names, array $targets): array
    {
        $out = [];
        foreach ($m['audience_ids'] as $id) {
            $name = $m['audience'] === self::AUDIENCE_COMPANY ? ($targets['companies'][$id] ?? null) : $names->name($id);
            if ($name !== null && $name !== '') {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * Sichtbarkeit im Verlauf: members und public wie bisher, für Kompanien und Personen „company:1,2“ bzw. „person:5“.
     *
     * @param array{audience: string, audience_ids?: list<int>} $m
     */
    private static function audienceValue(array $m): string
    {
        $ids = $m['audience_ids'] ?? [];
        return in_array($m['audience'], self::TARGETED, true) ? $m['audience'] . ':' . implode(',', $ids) : $m['audience'];
    }

    /** @return array{audience: string, audience_ids: list<int>} Gegenstück zu audienceValue */
    private static function parseAudience(?string $value): array
    {
        [$audience, $ids] = array_pad(explode(':', (string) $value, 2), 2, '');
        return [
            'audience' => in_array($audience, self::AUDIENCES, true) ? $audience : self::AUDIENCE_MEMBERS,
            'audience_ids' => array_values(array_map('intval', array_filter(explode(',', $ids), static fn (string $v): bool => ctype_digit($v)))),
        ];
    }

    /**
     * Ein Verlaufseintrag für die App: Inhalte mit Bildadressen, Zeiten als ISO 8601.
     *
     * Sichtbarkeit (audience): members, public, company oder person; bei den beiden letzten mit den Namen dahinter
     * („company: Erste, Zweite“), damit der Verlauf auch nach dem Löschen einer Kompanie lesbar bleibt, solange es geht.
     *
     * @param BoardRevision $r
     * @param array{companies: array<int, string>} $targets
     * @return array<string, mixed>
     */
    private function formatRevision(array $r, UserNames $names, array $targets = ['companies' => []], ?User $viewer = null): array
    {
        $value = function (?string $v) use ($r, $names, $targets, $viewer): mixed {
            if ($v === null) {
                return null;
            }
            return match ($r['action']) {
                self::REV_CONTENT => $this->contentHtml($v, $viewer),
                self::REV_EXPIRES, self::REV_REMINDER => Time::utcToIso($v),
                self::REV_TITLE => $v,
                self::REV_AUDIENCE => $this->audienceText(self::parseAudience($v), $names, $targets),
                default => $this->decode($v, $names, $targets, $viewer),
            };
        };
        return [
            'id' => $r['id'],
            'action' => $r['action'],
            'user_name' => $names->name($r['user_id']),
            'at' => Time::utcToIso($r['created_at']),
            'before' => $value($r['before_value']),
            'after' => $value($r['after_value']),
        ];
    }

    /**
     * @param array{audience: string, audience_ids: list<int>} $m
     * @param array{companies: array<int, string>} $targets
     */
    private function audienceText(array $m, UserNames $names, array $targets): string
    {
        if (!in_array($m['audience'], self::TARGETED, true)) {
            return $m['audience'];
        }
        return $m['audience'] . ': ' . implode(', ', $this->namesOf($m, $names, $targets));
    }

    /**
     * @param array{companies: array<int, string>} $targets
     * @return array<string, mixed>|null JSON-Momentaufnahme (erstellt, gelöscht, versendet) für die App
     */
    private function decode(string $json, UserNames $names, array $targets, ?User $viewer = null): ?array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }
        if (is_string($data['audience'] ?? null) && in_array($data['audience'], self::TARGETED, true) && is_array($data['audience_ids'] ?? null)) {
            $data['audience_names'] = $this->namesOf(['audience' => $data['audience'], 'audience_ids' => array_values(array_filter($data['audience_ids'], 'is_int'))], $names, $targets);
        }
        if (isset($data['body']) && is_string($data['body'])) {
            $data['text'] = $this->contentHtml($data['body'], $viewer);
            unset($data['body']);
        }
        foreach (['expires_at', 'remind_at'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $data[$key] = Time::utcToIso($data[$key]);
            }
        }
        return $data;
    }

    /** @param array<mixed> $data */
    private static function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function validTitle(mixed $title): string
    {
        $title = is_string($title) ? Text::line($title) : '';
        if ($title === '') {
            throw ApiError::invalid(I18n::t('Bitte einen Titel eingeben.'));
        }
        return $title;
    }

    /**
     * Inhalt aus einer Anfrage: blocks (hat Vorrang) oder text (ältere App, ein Textblock); mindestens ein Block mit
     * Inhalt.
     *
     * @param array<string, mixed> $in
     * @return list<array<string, mixed>>
     */
    private function validContent(array $in): array
    {
        if (!array_key_exists('blocks', $in)) {
            return Blocks::fromBody(self::validBody($in['text'] ?? null));
        }
        $blocks = $this->app->blocks()->validate($in['blocks'], self::BODY_MAX);
        foreach ($blocks as $b) {
            if ($b['type'] !== TextBlock::TYPE || $b['html'] !== '') {
                return $blocks;
            }
        }
        throw ApiError::invalid(I18n::t('Bitte einen Text eingeben oder einen Block einfügen.'));
    }

    /**
     * Inhalt für den Verlauf (REV_CONTENT, Momentaufnahme bei REV_CREATED): nur ein Textblock für alle wie bisher als
     * formatierter Text, sonst die Blöcke (Blocks::encode).
     *
     * @param array{body: string, blocks: string|null} $m
     */
    private static function contentValue(array $m): string
    {
        $blocks = Blocks::decode($m['blocks'], $m['body']);
        return $blocks === Blocks::fromBody($m['body']) ? $m['body'] : Blocks::encode($blocks, $m['body']);
    }

    /** Inhalt aus dem Verlauf (contentValue) als formatierter Text mit Bildern. */
    private function contentHtml(string $value, ?User $viewer): string
    {
        $blocks = Blocks::stored($value);
        return $this->app->richImages()->render($blocks === null ? $value : $this->app->blocks()->html($blocks, true, $viewer, true));
    }

    private static function validBody(mixed $text): string
    {
        if (!is_string($text)) {
            throw ApiError::invalid(I18n::t('Bitte einen Text eingeben.'));
        }
        $body = RichText::sanitize($text);
        if (RichText::isEmpty($body)) {
            throw ApiError::invalid(I18n::t('Bitte einen Text eingeben.'));
        }
        return $body;
    }

    private static function validAudience(mixed $audience): string
    {
        if (!is_string($audience) || !in_array($audience, self::AUDIENCES, true)) {
            throw ApiError::invalid(I18n::t('Sichtbarkeit muss „members“ (intern), „public“ (öffentlich), „company“ (Kompanie) oder „person“ (einzeln) sein.'));
        }
        return $audience;
    }

    /**
     * Ausgewählte Kompanien (company: vorhanden, Bereich Kompanien an) bzw. Personen (person: lesen das Brett) als
     * sortierte, eindeutige Liste; bei intern und öffentlich immer leer (eine Angabe wird ignoriert).
     *
     * @return list<int>
     */
    private function validTargets(string $audience, mixed $ids): array
    {
        if (!in_array($audience, self::TARGETED, true)) {
            return [];
        }
        $company = $audience === self::AUDIENCE_COMPANY;
        if (!is_array($ids) || $ids === []) {
            throw ApiError::invalid($company ? I18n::t('Bitte mindestens eine Kompanie auswählen.') : I18n::t('Bitte mindestens eine Person auswählen.'));
        }
        $out = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw ApiError::invalid(I18n::t('audience_ids muss eine Liste von IDs sein.'));
            }
            $out[$id] = $id;
        }
        $out = array_values($out);
        sort($out);
        if ($company) {
            if (!$this->app->features()->enabled(CompanyService::FEATURE)) {
                throw ApiError::invalid(I18n::t('Der Bereich {section} ist ausgeschaltet.', ['section' => $this->app->config->sectionLabel('companies', I18n::t('Kompanien'))]));
            }
            $known = array_column($this->app->companies()->repository()->all(), 'id');
            if (array_diff($out, $known) !== []) {
                throw ApiError::invalid(I18n::t('Diese Kompanie gibt es nicht.'));
            }
        } else {
            $users = $this->app->users->findMany($out);
            foreach ($out as $id) {
                if (!self::isRecipient($users[$id] ?? null)) {
                    throw ApiError::invalid(I18n::t('Nachrichten am Brett lassen sich nur Personen freigeben, die das Brett lesen.'));
                }
            }
        }
        return $out;
    }

    /** Enddatum: gültiger Zeitpunkt (Time::parseToUtc) in der Zukunft; keine Obergrenze. */
    private function validExpires(mixed $value): string
    {
        $utc = $this->app->time()->parseToUtc($value);
        if ($utc === null) {
            throw ApiError::invalid(I18n::t('Ungültiges Enddatum (Datum und Uhrzeit erwartet).'));
        }
        if ($utc <= $this->app->time()->nowUtc()) {
            throw ApiError::invalid(I18n::t('Das Enddatum muss in der Zukunft liegen.'));
        }
        return $utc;
    }
}
