<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\ChangeLog\Subject;
use KompanieApp\Core\Http\Request;
use KompanieApp\Core\I18n\I18n;

/**
 * Was das Plugin im Namen eines Benutzers der Webseite in der App tut: einzelne Adressen der API für seine
 * Einstellungsseite und das Benutzerprofil. Rechte und Änderungsprotokoll gelten wie bei der Person selbst.
 */
final class LinkedApi
{
    private const ROUTES = [
        'GET /admin/settings', 'PATCH /admin/settings',
        'GET /admin/maintenance', 'POST /admin/maintenance',
        'GET /admin/features', 'PUT /admin/features',
        'POST /admin/calendar/test', 'POST /admin/gallery/sync', 'POST /admin/google/disconnect',
        'PATCH /members/{target}/role',
    ];

    public function __construct(
        private readonly App $app,
        private readonly SessionAuth $auth,
        private readonly PdoUsers $users,
        private readonly WordPressSync $sync,
    ) {
    }

    /**
     * @param array<mixed> $d account, method, path, body, target
     * @return array{status: int, data: mixed}
     */
    public function call(array $d): array
    {
        $this->actFor($d);
        $method = is_string($d['method'] ?? null) ? $d['method'] : '';
        $path = is_string($d['path'] ?? null) ? $d['path'] : '';
        if (!in_array("$method $path", self::ROUTES, true)) {
            throw new \DomainException('Diese Anfrage nimmt die App vom Plugin nicht an.');
        }
        if (str_contains($path, '{target}')) {
            $path = str_replace('{target}', (string) ($this->target($d)), $path);
        }
        $res = $this->app->api()->handle(new Request($method, $path, [], is_array($d['body'] ?? null) ? $d['body'] : []));
        return ['status' => $res->status, 'data' => $res->data];
    }

    /**
     * Rollen für das Benutzerprofil: die aktuelle und alle, die die Person vergeben darf.
     *
     * @param array<mixed> $d account, target
     * @return array{current: string, label: string, admin: bool, editable: bool, roles: array<string, string>}
     */
    public function roles(array $d): array
    {
        $actor = $this->actFor($d);
        $target = $this->users->find($this->target($d)) ?? throw self::unknown();
        $roles = $this->app->roles();
        $editable = $roles->canHandleUser($actor, $target);
        $options = [];
        foreach ($editable ? $roles->all() : [] as $key => $role) {
            if ($key !== Roles::ADMIN && ($key === $target->role || $roles->canHandle($actor, (string) $key))) {
                $options[(string) $key] = (string) $role['label'];
            }
        }
        return ['current' => $target->role, 'label' => $roles->label($target->role), 'admin' => $target->isAdmin(), 'editable' => $editable, 'roles' => $options];
    }

    /**
     * Konten übernehmen oder löschen, die jemand auf der Webseite geändert hat, mit Eintrag im Änderungsprotokoll.
     *
     * @template T
     * @param int|null $actor Benutzer der Webseite; null (Abgleich, Selbstregistrierung): kein Eintrag
     * @param int $external betroffenes Konto
     * @param \Closure(): T $fn
     * @return T
     */
    public function logged(?int $actor, int $external, \Closure $fn): mixed
    {
        $id = $actor !== null ? $this->sync->localId($actor) : null;
        $user = $id !== null ? $this->users->find($id) : null;
        $members = $user !== null ? $this->app->api()->changeSubjects()->for('POST', '/users') : null;
        if ($user === null || $members === null) {
            return $fn();
        }
        $target = $this->sync->localId($external);
        return $this->app->api()->track(new Subject($members->load, static fn (): array => $target !== null ? [(string) $target] : [], $members->all), $user, $fn);
    }

    /** @param array<mixed> $d */
    private function actFor(array $d): \KompanieApp\Core\Auth\User
    {
        $id = is_int($d['account'] ?? null) ? $this->sync->localId($d['account']) : null;
        $user = $id !== null ? $this->users->find($id) : null;
        if ($user === null) {
            throw self::unknown();
        }
        $this->auth->actAs($user);
        return $user;
    }

    /** @param array<mixed> $d */
    private function target(array $d): int
    {
        return (is_int($d['target'] ?? null) ? $this->sync->localId($d['target']) : null) ?? throw self::unknown();
    }

    private static function unknown(): \DomainException
    {
        return new \DomainException(I18n::t('Dieses Konto kennt die App noch nicht. Bitte im Plugin „Jetzt abgleichen“ wählen.'));
    }
}
