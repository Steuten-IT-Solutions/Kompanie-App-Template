<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Domain\MemberPhotoService;
use KompanieApp\Core\Http\ApiError;

/**
 * Inhalte der App für die verbundene WordPress-Webseite (Nachricht „content“, docs/verbindung-wordpress.md). Die App liefert
 * nur Daten, das Aussehen bestimmt das Plugin.
 *
 * Termine, Ämter und Mitglieder zeigen immer, was ein Gast sieht. Kalender und Galerie zählen für die Person, die auf der
 * Webseite angemeldet ist ($viewer); ihre Rechte prüft die App.
 */
final class WebsiteContent
{
    /** Bilder für Angemeldete: Der Browser hat auf der Webseite keine Sitzung der App, deshalb steckt der Zugang in der Adresse. */
    public const TICKET = 'zugang';
    private const DAY = 86400;

    public function __construct(private readonly App $app, private readonly string $secret)
    {
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>|null null: diesen Inhalt kennt die App nicht
     */
    public function block(string $block, ?User $viewer, array $params): ?array
    {
        $viewer ??= $this->app->anonymous();
        $data = match ($block) {
            'events' => $this->events($params),
            'calendar' => $this->calendar($viewer),
            'gallery' => $this->gallery($viewer),
            'album' => $this->album($viewer, is_int($params['id'] ?? null) ? $params['id'] : 0),
            'offices' => $this->offices(),
            'members' => $this->members($viewer),
            'rights' => ['visible' => true, 'edit_news' => $this->app->newsService()->canEditSite($viewer)],
            default => null,
        };
        return $data === null ? null : $data + ['colors' => ['primary' => $this->app->config->primaryColor(), 'accent' => $this->app->config->accentColor()]];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function events(array $params): array
    {
        if (!$this->open('events', $this->app->anonymous(), Capability::ViewEvents)) {
            return ['visible' => false];
        }
        $limit = is_int($params['limit'] ?? null) ? max(1, min(100, $params['limit'])) : 10;
        $fields = ['title' => 0, 'url' => 0, 'start_date' => 0, 'end_date' => 0, 'start_time' => 0, 'end_time' => 0, 'location' => 0, 'description' => 0];
        return ['visible' => true, 'events' => array_map(static fn (array $e): array => array_intersect_key($e, $fields), array_values($this->app->events()->upcoming($limit)))];
    }

    /** @return array<string, mixed> */
    private function calendar(User $viewer): array
    {
        if (!$this->app->features()->enabled('calendar')) {
            return ['visible' => false, 'enabled' => false];
        }
        if (!$viewer->can(Capability::Calendar)) {
            return ['visible' => false, 'enabled' => true];
        }
        try {
            $events = $this->app->calendar()->upcoming();
        } catch (ApiError) {
            return ['visible' => true, 'enabled' => true, 'available' => false];
        }
        $fields = ['title' => 0, 'url' => 0, 'start' => 0, 'end' => 0, 'all_day' => 0, 'location' => 0, 'description' => 0];
        return ['visible' => true, 'enabled' => true, 'available' => true, 'timezone' => $this->app->time()->timezone()->getName(), 'events' => array_map(static fn (array $e): array => array_intersect_key($e, $fields), $events)];
    }

    /** @return array<string, mixed> */
    private function gallery(User $viewer): array
    {
        $member = $viewer->can(Capability::ViewGalleryInternal);
        if (!$member && !$this->open('gallery', $viewer, Capability::ViewGallery) || !$this->app->features()->enabled('gallery')) {
            return ['visible' => false];
        }
        return ['visible' => true, 'years' => array_map(fn (array $year): array => [
            'year' => $year['year'],
            'albums' => array_map(fn (array $a): array => [
                'id' => $a['id'],
                'title' => $a['title'],
                'count' => $a['count'],
                'video_count' => $a['video_count'],
                'cover' => $a['cover'] !== null ? $this->ticket((string) $a['cover'], $viewer) : null,
            ], array_values($year['albums'])),
        ], $this->app->gallery()->overview($member))];
    }

    /** @return array<string, mixed> */
    private function album(User $viewer, int $id): array
    {
        $member = $viewer->can(Capability::ViewGalleryInternal);
        if (!$member && !$this->open('gallery', $viewer, Capability::ViewGallery) || !$this->app->features()->enabled('gallery')) {
            return ['visible' => false];
        }
        $album = $id > 0 ? $this->app->gallery()->album($id, $member) : null;
        if ($album === null) {
            return ['visible' => true, 'album' => null];
        }
        $photos = [];
        foreach ($album['photos'] as $p) {
            $photo = ['type' => $p['type'], 'thumb' => $this->ticket($p['thumb'], $viewer), 'large' => $this->ticket($p['large'], $viewer)];
            $photos[] = $photo + ($p['type'] === 'video'
                ? ['video' => $this->ticket($p['video'], $viewer), 'duration' => $p['duration']]
                : ['original' => $this->ticket($p['original'], $viewer)]);
        }
        return ['visible' => true, 'album' => ['title' => $album['title'], 'year' => $album['year'], 'photos' => $photos]];
    }

    /** @return array<string, mixed> */
    private function offices(): array
    {
        if (!$this->open('offices', $this->app->anonymous(), Capability::ViewOffices)) {
            return ['visible' => false];
        }
        // Immer die Sicht eines Gastes: Fotos nur von Personen, die auch in der öffentlichen Mitgliederliste stehen.
        $overview = $this->app->offices()->overview(null);
        $photos = $this->app->memberPhotos()->urls(480);
        $offices = [];
        foreach ($overview['offices'] as $o) {
            $terms = [];
            foreach ($o['terms'] as $t) {
                $terms[] = [
                    'kind' => $t['kind'],
                    'start_year' => $t['start_year'],
                    'end_year' => $t['end_year'],
                    'current' => $t['current'],
                    'note' => (string) $t['note'],
                    'holders' => array_map(static fn (array $h): array => [
                        'name' => $h['name'],
                        // Nur wer öffentlich ein Foto hat (photo_url), bekommt die größere Fassung (schärfer im Kreis).
                        'photo' => ($h['photo_url'] ?? null) !== null ? ($photos[$h['user_id'] ?? 0] ?? $h['photo_url']) : null,
                        'companions' => array_column($h['companions'] ?? [], 'name'),
                    ], $t['holders']),
                ];
            }
            $offices[] = ['title' => $o['title'], 'group_id' => $o['group_id'], 'terms' => $terms];
        }
        return ['visible' => true, 'groups' => array_map(static fn (array $g): array => ['id' => $g['id'], 'title' => $g['title']], $overview['groups']), 'offices' => $offices];
    }

    /** @return array<string, mixed> */
    private function members(User $viewer): array
    {
        if (!$this->open('directory', $this->app->anonymous(), Capability::ViewDirectory)) {
            return ['visible' => false];
        }
        // Nur Mitglieder (keine Anwärter), ohne Personen, die für Gäste ausgeblendet sind.
        $members = $this->app->guestHidden()->filter(null, $this->app->members()->directory(true));
        $photos = $this->app->memberPhotos();
        $medium = $photos->urls(480);
        $large = $photos->urls(1024);
        // Originalauflösung nur für Angemeldete, wie in der App
        $original = $viewer->id > 0 ? $photos->urls(MemberPhotoService::MAX_EDGE) : [];
        return ['visible' => true, 'members' => array_map(fn (array $m): array => [
            'name' => $m['name'],
            'medium' => $medium[$m['id']] ?? null,
            'large' => $large[$m['id']] ?? null,
            'original' => isset($original[$m['id']]) ? $this->ticket($original[$m['id']], $viewer) : null,
        ], array_values($members))];
    }

    private function open(string $feature, User $viewer, Capability $capability): bool
    {
        return $this->app->features()->enabled($feature) && $viewer->can($capability);
    }

    /**
     * Adresse eines Bildes mit Zugang für diese Person: gilt nur für genau diese Datei und ein bis zwei Tage (den Tag über
     * dieselbe Adresse, damit der Browser das Bild behält). Was die Person sehen darf, prüft die App erst beim Abruf.
     */
    private function ticket(string $url, User $viewer): string
    {
        $file = self::file($url);
        if ($viewer->id <= 0 || $file === null) {
            return $url;
        }
        $until = (intdiv(time(), self::DAY) + 2) * self::DAY;
        return $url . (str_contains($url, '?') ? '&' : '?') . self::TICKET . '=' . $viewer->id . '.' . $until . '.' . $this->sign($file, $viewer->id, $until);
    }

    /** Konto, für das die Adresse ausgestellt ist; null ohne gültigen Zugang. $path wie Kernel::requestPath(). */
    public function ticketHolder(string $path, mixed $ticket): ?int
    {
        $file = self::file($path);
        if ($file === null || !is_string($ticket) || preg_match('/^([1-9]\d{0,9})\.(\d{1,10})\.([a-f0-9]{64})$/', $ticket, $m) !== 1 || (int) $m[2] < time()) {
            return null;
        }
        return hash_equals($this->sign($file, (int) $m[1], (int) $m[2]), $m[3]) ? (int) $m[1] : null;
    }

    private function sign(string $file, int $userId, int $until): string
    {
        return hash_hmac('sha256', 'website-media|' . $file . '|' . $userId . '|' . $until, $this->secret);
    }

    /** foto/12/large bzw. mitgliedsfoto/7; öffentliche Dateien unter media/ brauchen keinen Zugang. */
    private static function file(string $url): ?string
    {
        return preg_match('#/(foto/\d+/(?:thumb|large|original|video)|mitgliedsfoto/\d+)(?:[?&]|$)#', $url, $m) === 1 ? $m[1] : null;
    }
}
