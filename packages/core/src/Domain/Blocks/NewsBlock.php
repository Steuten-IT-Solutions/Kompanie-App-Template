<?php

declare(strict_types=1);

namespace KompanieApp\Core\Domain\Blocks;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\Http\ApiError;
use KompanieApp\Core\I18n\I18n;

/**
 * Neueste Beiträge aus dem Bereich News: die letzten count (1 bis MAX), immer aktuell, gleich aus welcher Quelle. Ist der
 * Bereich aus, fällt der Block weg (außer für die Pflege); wer die News nicht sehen darf (view_news) oder solange eine
 * fremde Quelle nicht erreichbar ist, bekommt eine leere Liste.
 */
final class NewsBlock implements BlockType
{
    public const TYPE = 'news';
    public const TITLE_MAX = 100;
    public const MAX = 10;
    public const DEFAULT = 3;

    public function __construct(private readonly App $app)
    {
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function validate(array $in): array
    {
        return [
            'title' => Field::line($in['title'] ?? '', self::TITLE_MAX, I18n::t('Die Überschrift der Beiträge')),
            'count' => Field::int($in['count'] ?? null, 1, self::MAX, self::DEFAULT, I18n::t('Wie viele Beiträge')),
        ];
    }

    public function render(array $data, ?User $viewer, bool $manager): ?array
    {
        if (!$manager && !$this->app->features()->enabled('news')) {
            return null;
        }
        $news = array_map(static fn (array $n): array => [
            'id' => (string) $n['id'],
            'title' => (string) $n['title'],
            'date' => (string) $n['date'],
            'excerpt' => (string) $n['excerpt'],
            'image' => $n['image'] ?? null,
            'link' => (string) ($n['link'] ?? ''),
        ], $this->news($data, $viewer));
        return ['title' => (string) ($data['title'] ?? ''), 'count' => (int) ($data['count'] ?? self::DEFAULT), 'news' => $news];
    }

    /** Je Beitrag eine Zeile „TT.MM.JJJJ: Titel“, mit der Überschrift davor. */
    public function plain(array $data, ?User $viewer = null): string
    {
        $lines = [];
        foreach ($this->news($data, $viewer) as $n) {
            $date = $this->app->time()->local((string) $n['date']);
            $lines[] = ($date !== null ? $date->format('d.m.Y') . ': ' : '') . $n['title'];
        }
        if ($lines === []) {
            return '';
        }
        $title = (string) ($data['title'] ?? '');
        return ($title !== '' ? $title . "\n" : '') . implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    private function news(array $data, ?User $viewer): array
    {
        $who = $viewer ?? $this->app->anonymous();
        if (!$this->app->features()->enabled('news') || !($who->can(Capability::ViewNews) || $who->can(Capability::ManageNews))) {
            return [];
        }
        try {
            return array_values($this->app->newsService()->page(1, max(1, min(self::MAX, (int) ($data['count'] ?? self::DEFAULT))))['items']);
        } catch (ApiError) {
            // Fremde Webseite oder Feed gerade nicht erreichbar: Die Seite mit dem Block soll trotzdem erscheinen.
            return [];
        }
    }
}
