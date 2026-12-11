<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain\Blocks;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Domain\RichText;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;

/**
 * Countdown bis zu einem Zeitpunkt: freies Datum (source date) oder ein Termin aus dem Bereich Termine (source event).
 *
 * - Datum und Uhrzeit gelten in der Zeitzone der Installation (Clock::timezone()); ausgegeben werden starts_at und
 *   ends_at in UTC, damit jedes Gerät gleich zählt, dazu timezone (Name der Zeitzone). Die App zählt damit nach
 *   Kalender in dieser Zeitzone: Eine Zeitumstellung bis zum Beginn ändert die angezeigte Restzeit nicht.
 *   Ohne Uhrzeit: 0:00 Uhr; Ende nur mit Datum: Ende dieses Tages.
 * - Zwischen Beginn und Ende steht running_text („läuft“), danach after_text oder (after hide) nichts mehr.
 * - Bei einem Termin kommen Beginn und Ende aus dem Termin; verschoben zählt der Countdown mit. Gelöscht oder für den
 *   Lesenden nicht sichtbar (Bereich events, view_events): wie nach dem Ende.
 * - design bestimmt nur das Aussehen (card wie bisher, boxes, sheet, line, flip, rings). Ältere Blöcke ohne design
 *   zeigen card.
 * - Bei rings leert sich der Ring der größten Angabe vom Startzeitpunkt (from_date, from_time; Pflicht bei rings, im
 *   Editor mit dem Zeitpunkt des Anlegens vorbelegt) bis zum Beginn; ring each = ein Ring je Angabe, one = ein Ring
 *   für alles. from_at wird wie starts_at in UTC ausgegeben.
 * - units: gewählte Angaben (day, hour, minute, second) in fester Reihenfolge; null (oder fehlt) = automatisch wie
 *   bisher, immer zwei passende Angaben. Welche Angaben gerade null sind und ausgeblendet werden, rechnet die App.
 * - banner zeigt die Zahlen auf einem Foto: entweder hochgeladen (image, Bildspeicher wie beim Bild-Block, Blocks::claim)
 *   oder aus der Galerie (photo_id). image_url gibt es nur, wenn der Lesende das Foto sehen darf (Galerie: Rechte wie
 *   beim Album-Block, interne Fotos nur mit view_gallery_internal); sonst null und die App zeigt die Hauptfarbe.
 *   Andere Designs speichern kein Foto.
 */
final class CountdownBlock implements BlockType
{
    public const TYPE = 'countdown';
    public const TITLE_MAX = 100;
    public const TEXT_MAX = 200;
    public const SOURCES = ['date', 'event'];
    public const AFTER = ['text', 'hide'];
    public const DESIGNS = ['card', 'boxes', 'sheet', 'line', 'flip', 'rings', 'banner'];
    public const RINGS = ['each', 'one'];
    public const UNITS = ['day', 'hour', 'minute', 'second'];

    public function __construct(private readonly App $app)
    {
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function validate(array $in): array
    {
        $source = $in['source'] ?? 'date';
        if (!in_array($source, self::SOURCES, true)) {
            throw ApiError::invalid(I18n::t('Worauf soll der Countdown zählen? Erlaubt sind date (Datum) und event (Termin).'));
        }
        $after = $in['after'] ?? 'text';
        if (!in_array($after, self::AFTER, true)) {
            throw ApiError::invalid(I18n::t('Was soll nach dem Countdown passieren? Erlaubt sind text und hide.'));
        }
        $design = $in['design'] ?? 'card';
        if (!in_array($design, self::DESIGNS, true)) {
            throw ApiError::invalid(I18n::t('Unbekanntes Design für den Countdown. Erlaubt sind {designs}.', ['designs' => implode(', ', self::DESIGNS)]));
        }
        $out = [
            'title' => Field::line($in['title'] ?? '', self::TITLE_MAX, I18n::t('Die Überschrift des Countdowns')),
            'source' => $source,
            'design' => $design,
            'units' => self::units($in['units'] ?? null),
        ];
        $ring = $in['ring'] ?? 'each';
        if (!in_array($ring, self::RINGS, true)) {
            throw ApiError::invalid(I18n::t('Ungültige Art der Kreise: erlaubt sind each und one.'));
        }
        $fromDate = $in['from_date'] ?? null;
        if ($fromDate === '' || $fromDate === null) {
            $fromDate = null;
        } elseif (!Input::isDate($fromDate)) {
            throw ApiError::invalid(I18n::t('Ungültiger Startzeitpunkt der Kreise.'));
        }
        if ($design === 'rings' && $fromDate === null) {
            throw ApiError::invalid(I18n::t('Bitte einen Startzeitpunkt für die Kreise angeben.'));
        }
        [$out['image'], $out['photo_id']] = $design === 'banner' ? $this->bannerPhoto($in) : [null, null];
        $out['ring'] = $ring;
        $out['from_date'] = $fromDate === null ? null : (string) $fromDate;
        $out['from_time'] = $this->time($in['from_time'] ?? null);
        if ($source === 'event') {
            $id = Input::integer($in['event_id'] ?? null);
            if ($id === null || $id <= 0 || $this->app->events()->get($id) === null) {
                throw ApiError::invalid(I18n::t('Bitte einen Termin für den Countdown auswählen.'));
            }
            $out['event_id'] = $id;
        } else {
            $date = $in['date'] ?? null;
            if (!Input::isDate($date)) {
                throw ApiError::invalid(I18n::t('Bitte ein Datum für den Countdown angeben.'));
            }
            $out['date'] = (string) $date;
            $out['time'] = $this->time($in['time'] ?? null);
            $endDate = $in['end_date'] ?? null;
            if ($endDate !== null && $endDate !== '' && !Input::isDate($endDate)) {
                throw ApiError::invalid(I18n::t('Ungültiges Enddatum.'));
            }
            $out['end_date'] = $endDate === '' ? null : $endDate;
            $out['end_time'] = $this->time($in['end_time'] ?? null);
            [$start, $end] = $this->dateRange($out);
            if ($end !== null && $end <= $start) {
                throw ApiError::invalid(I18n::t('Das Ende des Countdowns muss nach dem Beginn liegen.'));
            }
        }
        if ($design === 'rings' && $source === 'date') {
            $from = $this->from($out);
            if ($from !== null && $from >= $this->dateRange($out)[0]) {
                throw ApiError::invalid(I18n::t('Der Startzeitpunkt der Kreise muss vor dem Ziel des Countdowns liegen.'));
            }
        }
        $out['running_text'] = Field::line($in['running_text'] ?? '', self::TEXT_MAX, I18n::t('Der Text, solange es läuft,'));
        $out['after'] = $after;
        $out['after_text'] = Field::line($in['after_text'] ?? '', self::TEXT_MAX, I18n::t('Der Text nach dem Ende'));
        return $out;
    }

    public function render(array $data, ?User $viewer, bool $manager): ?array
    {
        [$start, $end, $eventTitle] = $this->range($data, $viewer);
        $out = $data + [
            // Blöcke von vor den Designs: wie bisher
            'design' => 'card',
            'units' => null,
            'ring' => 'each',
            'from_date' => null,
            'from_time' => null,
            'from_at' => self::iso($this->from($data)),
            'image' => null,
            'photo_id' => null,
            'image_url' => ($data['design'] ?? 'card') === 'banner' ? $this->bannerUrl($data, $viewer) : null,
            'starts_at' => self::iso($start),
            'ends_at' => self::iso($end),
            'timezone' => $this->app->time()->timezone()->getName(),
        ];
        if (($data['source'] ?? '') === 'event') {
            $out['event_title'] = $eventTitle;
        }
        if (!$manager && ($data['after'] ?? 'text') === 'hide' && $this->phase($start, $end) === 'after') {
            return null;
        }
        return $out;
    }

    public function plain(array $data, ?User $viewer = null): string
    {
        [$start, $end, $eventTitle] = $this->range($data, $viewer);
        $title = (string) ($data['title'] ?? '') !== '' ? (string) $data['title'] : ($eventTitle ?? '');
        return match ($this->phase($start, $end)) {
            'before' => $title !== ''
                ? I18n::t('{title}: {when}', ['title' => $title, 'when' => $this->when($data, $start)])
                : I18n::t('Countdown bis {when}', ['when' => $this->when($data, $start)]),
            'running' => (string) ($data['running_text'] ?? '') !== '' ? (string) $data['running_text'] : $title,
            default => ($data['after'] ?? 'text') === 'text' ? (string) ($data['after_text'] ?? '') : '',
        };
    }

    /** before, running oder after (ohne Beginn: after). */
    private function phase(?\DateTimeImmutable $start, ?\DateTimeImmutable $end): string
    {
        if ($start === null) {
            return 'after';
        }
        $now = $this->app->time()->timestamp();
        if ($now < $start->getTimestamp()) {
            return 'before';
        }
        return $end !== null && $now < $end->getTimestamp() ? 'running' : 'after';
    }

    /**
     * Beginn, Ende und (bei einem Termin) dessen Titel für $viewer.
     *
     * @param array<string, mixed> $data
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable, 2: ?string}
     */
    private function range(array $data, ?User $viewer): array
    {
        if (($data['source'] ?? '') !== 'event') {
            [$start, $end] = $this->dateRange($data);
            return [$start, $end, null];
        }
        $who = $viewer ?? $this->app->anonymous();
        $visible = $this->app->features()->enabled('events') && ($who->can(Capability::ViewEvents) || $who->can(Capability::ManageEvents));
        $event = $visible ? $this->app->events()->get((int) ($data['event_id'] ?? 0)) : null;
        if ($event === null) {
            return [null, null, null];
        }
        $tz = $this->app->time()->timezone();
        $start = new \DateTimeImmutable((string) $event['start'], $tz);
        $end = new \DateTimeImmutable((string) $event['end'], $tz);
        return [$start, $end > $start ? $end : null, (string) $event['title']];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: \DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private function dateRange(array $data): array
    {
        $tz = $this->app->time()->timezone();
        $start = new \DateTimeImmutable($data['date'] . ' ' . ($data['time'] ?? '00:00'), $tz);
        $endDate = $data['end_date'] ?? null;
        $endTime = $data['end_time'] ?? null;
        if ($endDate === null && $endTime === null) {
            return [$start, null];
        }
        if ($endTime === null) {
            // Nur ein Enddatum: bis zum Ende dieses Tages
            return [$start, (new \DateTimeImmutable((string) $endDate, $tz))->modify('+1 day')];
        }
        return [$start, new \DateTimeImmutable(($endDate ?? $data['date']) . ' ' . $endTime, $tz)];
    }

    /**
     * Startzeitpunkt der Kreise in der Zeitzone der Installation (ohne Uhrzeit: 0:00 Uhr); null ohne Datum.
     *
     * @param array<string, mixed> $data
     */
    private function from(array $data): ?\DateTimeImmutable
    {
        $date = $data['from_date'] ?? null;
        if (!is_string($date) || !Input::isDate($date)) {
            return null;
        }
        $time = is_string($data['from_time'] ?? null) ? $data['from_time'] : '00:00';
        return new \DateTimeImmutable($date . ' ' . $time, $this->app->time()->timezone());
    }

    /**
     * Foto des Banners: hochgeladen (image) oder aus der Galerie (photo_id), eines davon ist Pflicht; mit beiden zählt das
     * hochgeladene.
     *
     * @param array<string, mixed> $in
     * @return array{0: ?string, 1: ?int}
     */
    private function bannerPhoto(array $in): array
    {
        $uid = is_string($in['image'] ?? null) ? strtolower(trim($in['image'])) : '';
        if ($uid !== '') {
            if (preg_match(RichText::IMAGE_UID, $uid) !== 1 || $this->app->richImages()->repository()->find($uid) === null) {
                throw ApiError::invalid(I18n::t('Das Foto für das Banner wurde nicht gefunden. Bitte noch einmal hochladen.'));
            }
            return [$uid, null];
        }
        $id = Input::integer($in['photo_id'] ?? null);
        if ($id !== null && $id > 0 && $this->app->gallery()->bannerUrl($id, true) !== null) {
            return [null, $id];
        }
        throw ApiError::invalid(I18n::t('Bitte für das Banner ein Foto hochladen oder aus der Galerie wählen.'));
    }

    /**
     * Adresse des Banner-Fotos für $viewer; null, wenn es fehlt oder er es nicht sehen darf (dann die Hauptfarbe).
     *
     * @param array<string, mixed> $data
     */
    private function bannerUrl(array $data, ?User $viewer): ?string
    {
        $uid = (string) ($data['image'] ?? '');
        if ($uid !== '') {
            return preg_match(RichText::IMAGE_UID, $uid) === 1 && $this->app->richImages()->repository()->find($uid) !== null
                ? $this->app->env->richImageUrl($uid) : null;
        }
        $id = (int) ($data['photo_id'] ?? 0);
        $who = $viewer ?? $this->app->anonymous();
        $internal = $who->can(Capability::ViewGalleryInternal);
        if ($id <= 0 || !$this->app->features()->enabled('gallery') || !($internal || $who->can(Capability::ViewGallery))) {
            return null;
        }
        return $this->app->gallery()->bannerUrl($id, $internal);
    }

    /** @param array<string, mixed> $data */
    private function when(array $data, \DateTimeImmutable $start): string
    {
        $local = $start->setTimezone($this->app->time()->timezone());
        $withTime = ($data['source'] ?? '') === 'event' ? $local->format('H:i') !== '00:00' : ($data['time'] ?? null) !== null;
        return $withTime ? I18n::t('{date}, {time} Uhr', ['date' => $local->format('d.m.Y'), 'time' => $local->format('H:i')]) : $local->format('d.m.Y');
    }

    /**
     * Gewählte Angaben in fester Reihenfolge (Tage vor Stunden …); null oder leer: automatisch.
     *
     * @return list<string>|null
     */
    private static function units(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $known = is_array($value) && $value !== [];
        foreach (is_array($value) ? $value : [] as $unit) {
            $known = $known && in_array($unit, self::UNITS, true);
        }
        if (!$known) {
            throw ApiError::invalid(I18n::t('Bitte mindestens eine Angabe wählen: day, hour, minute oder second (oder null für automatisch).'));
        }
        return array_values(array_intersect(self::UNITS, $value));
    }

    private function time(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            throw ApiError::invalid(I18n::t('Ungültige Uhrzeit (Format HH:MM).'));
        }
        return $value;
    }

    private static function iso(?\DateTimeImmutable $dt): ?string
    {
        return $dt?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
