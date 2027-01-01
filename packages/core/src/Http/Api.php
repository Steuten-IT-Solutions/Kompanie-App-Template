<?php

declare(strict_types=1);

namespace KompanieApp\Core\Http;

use KompanieApp\Core\App;
use KompanieApp\Core\Auth\Capability as Cap;
use KompanieApp\Core\Auth\Preview;
use KompanieApp\Core\Auth\Roles;
use KompanieApp\Core\Auth\User;
use KompanieApp\Core\ChangeLog\Item;
use KompanieApp\Core\ChangeLog\Subject;
use KompanieApp\Core\ChangeLog\Subjects;
use KompanieApp\Core\Domain\AccessTokenService;
use KompanieApp\Core\Domain\BoardService;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Domain\PersonName;
use KompanieApp\Core\Domain\SignatureService;
use KompanieApp\Core\Domain\Text;
use KompanieApp\Core\Http\Routes\AccountRoutes;
use KompanieApp\Core\Http\Routes\BoardRoutes;
use KompanieApp\Core\Http\Routes\ContactRoutes;
use KompanieApp\Core\Http\Routes\DocumentRoutes;
use KompanieApp\Core\Http\Routes\EventRoutes;
use KompanieApp\Core\Http\Routes\GalleryRoutes;
use KompanieApp\Core\Http\Routes\InventoryRoutes;
use KompanieApp\Core\Http\Routes\MaintenanceRoutes;
use KompanieApp\Core\Http\Routes\MemberRoutes;
use KompanieApp\Core\Http\Routes\PageRoutes;
use KompanieApp\Core\Http\Routes\RankRoutes;
use KompanieApp\Core\Http\Routes\ScoreRoutes;
use KompanieApp\Core\Http\Routes\SettingsRoutes;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Mcp\Areas as McpAreas;
use KompanieApp\Core\Mcp\Tools as McpTools;
use KompanieApp\Core\Port\DeviceSessions;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Storage\Sql\DatabaseException;
use KompanieApp\Core\Telemetry\Code;
use KompanieApp\Core\Telemetry\Detail;

/**
 * Die Routentabelle der API (siehe api/openapi.yaml) und ihre Ausführung.
 * Beide Adapter lesen dieselbe Tabelle, damit sie sich nicht auseinanderentwickeln.
 *
 * Grundsätze:
 * - Die /me-Routen lesen die Benutzer-ID immer aus der Sitzung, nie aus der Anfrage.
 * - Ist ein Bereich ausgeschaltet (Domain\Features), antworten seine Routen mit 403 feature_disabled.
 */
final class Api
{
    use AccountRoutes;
    use ContactRoutes;
    use EventRoutes;
    use GalleryRoutes;
    use RankRoutes;
    use PageRoutes;
    use DocumentRoutes;
    use BoardRoutes;
    use InventoryRoutes;
    use MemberRoutes;
    use SettingsRoutes;
    use MaintenanceRoutes;
    use ScoreRoutes;

    public const NEWS_PER_PAGE = 10;
    /** Der Einrichtungsassistent wurde abgeschlossen oder übersprungen. */
    public const SETUP_SETTING = 'setup_done';
    /** Bleiben im Wartungsmodus für alle erreichbar: Konfiguration (zeigt die Wartung an) und Anmeldung für Admins. */
    /** MCP-Endpunkt (Mcp\McpServer): die Werkzeuge zählen und protokollieren je aufgerufener Route */
    public const MCP_PATH = '/mcp';
    private const MAINTENANCE_OPEN = ['/config', '/auth/login', '/auth/logout', '/auth/csrf'];
    /** In der Vorschau (Issue #63) trotz „nur ansehen“ erlaubt: Abmelden (die App beendet dabei auch die Vorschau). */
    public const PREVIEW_OPEN = ['/auth/logout'];
    /**
     * Zählen nicht als Nutzung (Issue #175): ruft die App von selbst auf (Konfiguration, Abgleich der Benachrichtigungen,
     * Formular zum Fehlermelden) oder ist Technik des Geräts (Push-Abo an- und abmelden, auch beim Abmelden vom Konto). Die
     * Anmeldung erfasst ihre Route selbst (Aktion login), die Abmeldung gar nicht.
     */
    private const NOT_TRACKED = ['/config', '/me/account/delete', '/auth/csrf', '/auth/login', '/auth/logout', '/auth/password-reset', '/auth/password-reset/confirm', '/push/status', '/me/push/status', '/push', '/me/push', '/reports/form', '/registration/form', self::MCP_PATH, '/oauth/protected-resource', '/.well-known/oauth-protected-resource', '/.well-known/oauth-authorization-server', '/.well-known/openid-configuration', '/oauth/authorize', '/oauth/token', '/oauth/register', '/oauth/requests/{key}'];

    /** @var Route[]|null */
    private ?array $routes = null;
    private ?Subjects $changeSubjects = null;
    /** Läuft gerade eine erfasste Anfrage (track() darin erfasst nichts zusätzlich) */
    private int $tracking = 0;

    public function __construct(private readonly App $app)
    {
    }

    /** Angemeldete Geräte; nicht in der Vorschau einer anderen Person und nur mit eigener Sitzungsverwaltung. */
    private function devices(): DeviceSessions
    {
        $devices = $this->app->preview()->active() ? null : $this->app->authenticator->devices();
        return $devices ?? throw ApiError::notFound(I18n::t('Angemeldete Geräte lassen sich hier nicht anzeigen.'));
    }

    /** @return Route[] */
    public function routes(): array
    {
        return $this->routes ??= $this->build();
    }

    /** Sucht die passende Route und führt sie aus. */
    public function handle(Request $request): Response
    {
        $path = '/' . trim($request->path, '/');
        $pathMatched = false;
        foreach ($this->routes() as $route) {
            $params = $route->match($request->method, $path);
            if ($params !== null) {
                $request->params = $params;
                return $this->dispatch($route, $request);
            }
            $pathMatched = $pathMatched || preg_match($route->regex(), $path) === 1;
        }
        return $pathMatched
            ? Response::error(new ApiError(405, 'method_not_allowed', I18n::t('Diese Aktion gibt es hier nicht.')))
            : Response::error(ApiError::notFound(I18n::t('Unbekannte Adresse.')));
    }

    /**
     * Prüft Bereich und Rechte und führt eine Route aus. Fehler werden zu Fehlerantworten.
     * Die Vorschau (Issue #63) gilt für genau diese Anfrage: aus dem Header bzw. ?vorschau=… gesetzt, danach wie vorher.
     */
    public function dispatch(Route $route, Request $request): Response
    {
        // Zugang für KI-Assistenten: Mit Token stellt die Person des Zugangs die Anfrage; eine Vorschau gilt dann nicht.
        $tokens = $this->app->tokenContext();
        $tokenState = $tokens->begin($request->bearer);
        $preview = $this->app->preview();
        $before = $preview->begin($tokens->active() ? null : Preview::valueFrom($request->preview, $request->query[Preview::QUERY] ?? null));
        // Sprache der Antwort (Meldungen): die der App, sonst die am Konto (LanguageService::resolve)
        $locale = I18n::locale();
        I18n::setLocale($this->app->languages()->resolve($request->locale, $this->app->authContext->currentUser()));
        try {
            return $this->run($route, $request);
        } finally {
            $preview->begin($before);
            $tokens->restore($tokenState);
            I18n::setLocale($locale);
        }
    }

    private function run(Route $route, Request $request): Response
    {
        try {
            if ($this->app->tokenContext()->active()) {
                $this->authorizeToken($route, $request);
            }
            // Vorschau: nur ansehen, auf dem Server erzwungen – auch bei ungültiger Vorschau oder ohne Admin.
            if ($this->app->preview()->requested() && !in_array($request->method, ['GET', 'HEAD'], true) && !in_array($route->path, self::PREVIEW_OPEN, true)) {
                throw Preview::readOnlyError();
            }
            if ($route->feature !== null && !$this->app->features()->enabled($route->feature)) {
                throw new ApiError(403, 'feature_disabled', I18n::t('Dieser Bereich ist ausgeschaltet.'));
            }
            // Wartungsmodus (Issue #42): vor allen Routen; Laufzeit-Konfiguration und Anmeldung bleiben erreichbar.
            if (!in_array($route->path, self::MAINTENANCE_OPEN, true) && $this->app->maintenance()->blocks($this->app->authContext->currentUser())) {
                throw $this->app->maintenance()->error();
            }
            $this->authorize($route);
            $changes = $this->routeChangesBefore($route, $request);
            $this->tracking++;
            try {
                $result = ($route->handler)($request);
            } finally {
                $this->tracking--;
            }
            $response = $result instanceof Response ? $result : new Response($result);
            if ($response->status < 400 && !in_array($route->path, self::NOT_TRACKED, true)) {
                $this->app->activity()->record($this->app->authContext->currentUser(), $route->feature ?? 'app', self::action($route));
            }
            if ($response->status < 400 && $changes !== null) {
                $this->changesAfter($changes, $response->data);
            }
            return $response;
        } catch (ApiError $e) {
            $res = Response::error($e);
            // RFC 6750: ungültiges oder abgelaufenes Zugriffstoken
            return $e->errorCode === self::INVALID_TOKEN ? new Response($res->data, $res->status, ['WWW-Authenticate' => $this->app->oauth()->challenge(true)]) : $res;
        } catch (\Throwable $e) {
            error_log('Kompanie-App: ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            // In der Statusmeldung nur Code und Ursache (Art des Fehlers und Route), der Text nur im Fehlerprotokoll.
            $db = $e instanceof \PDOException || $e instanceof DatabaseException;
            $kind = $e instanceof \PDOException ? 'sqlstate_' . (string) ($e->errorInfo[0] ?? $e->getCode()) : ($db ? 'wpdb' : Detail::className($e));
            $this->app->telemetry()->record($db ? Code::DbError : Code::ServerError, Detail::of($kind, $route->method, $route->path), Detail::describe($e));
            return Response::error(new ApiError(500, 'internal_error', I18n::t('Es ist ein Fehler aufgetreten. Bitte versuche es später erneut.')));
        }
    }

    /** Erfasste Routen des Änderungsprotokolls (ChangeLog\Subjects) */
    public function changeSubjects(): Subjects
    {
        return $this->changeSubjects ??= new Subjects($this->app, fn (string $path): mixed => $this->getResult($path));
    }

    /**
     * Änderung außerhalb einer Route erfassen (WordPress-Einstellungsseite, Rückkehr von Google, Kommandozeile, Aufgaben):
     * Stand wie bei $subject (Schlüssel „METHODE /pfad“ aus ChangeLog\Subjects oder ein Subject) vor und nach $fn.
     * $actor null: wer angemeldet ist (sonst nichts erfassen); Text: Urheber ohne Konto (ChangeLogService::SYSTEM, CLI).
     * Innerhalb einer schon erfassten Anfrage (z. B. WordPress-Hook beim Löschen über die App) entsteht kein zweiter Eintrag.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    public function track(string|Subject $subject, User|string|null $actor, \Closure $fn, ?Request $request = null, ?string $area = null): mixed
    {
        $state = $this->beginTrack($subject, $actor, $request, $area);
        $result = $fn();
        if ($state !== null) {
            $this->finishTrack($state, $result);
        }
        return $result;
    }

    /**
     * Stand vor einer Route (ChangeLog\Subjects); nicht bei GET und ohne Anmeldung.
     *
     * @return array{subject: Subject, user: User|string, before: array<string, Item|null>, all: list<string>|null, method: string, path: string, area: string, request: Request}|null
     */
    private function routeChangesBefore(Route $route, Request $request): ?array
    {
        if ($request->method === 'GET' || $request->method === 'HEAD') {
            return null;
        }
        $subject = $this->changeSubjects()->for($route->method, $route->path);
        $user = $this->app->authContext->currentUser();
        if ($subject === null || $user === null) {
            return null;
        }
        return $this->changesBefore($subject, $route->method, $route->path, $request, $user, $route->feature ?? 'app');
    }

    /**
     * Erster Teil von track(), wenn vorher und nachher in verschiedenen Aufrufen liegen (WordPress-Hooks).
     *
     * @return array{subject: Subject, user: User|string, before: array<string, Item|null>, all: list<string>|null, method: string, path: string, area: string, request: Request}|null
     */
    public function beginTrack(string|Subject $subject, User|string|null $actor, ?Request $request = null, ?string $area = null): ?array
    {
        $method = 'POST';
        $path = '';
        if (is_string($subject)) {
            [$method, $path] = explode(' ', $subject, 2) + [1 => ''];
        }
        $actor ??= $this->app->authContext->currentUser();
        if ($this->tracking > 0 || $actor === null) {
            return null;
        }
        $sub = is_string($subject) ? $this->changeSubjects()->for($method, $path) : $subject;
        if ($sub === null) {
            return null;
        }
        return $this->changesBefore($sub, $method, $path, $request ?? new Request($method, $path), $actor, $area ?? 'app');
    }

    /**
     * Zweiter Teil von track().
     *
     * @param array{subject: Subject, user: User|string, before: array<string, Item|null>, all: list<string>|null, method: string, path: string, area: string, request: Request} $state
     */
    public function finishTrack(array $state, mixed $result = null): void
    {
        $this->changesAfter($state, $result);
    }

    /**
     * Änderungsprotokoll: Stand der betroffenen Einträge vor dem Ausführen. null, wenn das Protokoll aus ist oder in der
     * Vorschau. Fehler hier halten die Anfrage nicht auf.
     *
     * @return array{subject: Subject, user: User|string, before: array<string, Item|null>, all: list<string>|null, method: string, path: string, area: string, request: Request}|null
     */
    private function changesBefore(Subject $subject, string $method, string $path, Request $request, User|string $user, string $area): ?array
    {
        try {
            // Auch das Einschalten des Protokolls selbst kommt hinein.
            if (($user instanceof User && $user->preview) || (!$this->app->changeLog()->enabled() && $path !== '/admin/changes/settings')) {
                return null;
            }
            $this->changeSubjects()->reset();
            $before = $subject->loadAll(array_values(array_unique(array_map('strval', ($subject->ids)($request, null)))));
            $all = $subject->all !== null ? ($subject->all)() : null;
            return ['subject' => $subject, 'user' => $user, 'before' => $before, 'all' => $all, 'method' => $method, 'path' => $path, 'area' => $area, 'request' => $request];
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Stand für das Änderungsprotokoll nicht gelesen: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Änderungsprotokoll nach dem Ausführen: Stand danach laden und je Eintrag festhalten (angelegt, geändert, gelöscht).
     *
     * @param array{subject: Subject, user: User|string, before: array<string, Item|null>, all: list<string>|null, method: string, path: string, area: string, request: Request} $state
     */
    private function changesAfter(array $state, mixed $result): void
    {
        try {
            $subject = $state['subject'];
            $request = $state['request'];
            $ids = [...array_keys($state['before']), ...($subject->ids)($request, $result)];
            if ($state['all'] !== null && $subject->all !== null) {
                $ids = [...$ids, ...array_diff(($subject->all)(), $state['all'])];
            }
            // Ein Platzhalter am Ende der Adresse ({id}, {key}): DELETE löscht den Eintrag (auch wenn er nur als gelöscht
            // markiert bleibt); DELETE auf einen Teil (…/{id}/photo) ändert ihn.
            $whole = preg_match('#/\{[a-z]+\}$#', $state['path']) === 1;
            $ids = array_values(array_unique(array_map('strval', $ids)));
            $this->changeSubjects()->reset();
            $afters = $subject->event === 'delete' ? [] : $subject->loadAll($ids);
            $changes = [];
            foreach ($ids as $id) {
                $before = $state['before'][$id] ?? null;
                $after = $afters[$id] ?? null;
                if ($subject->secretField !== null && $before !== null && $after !== null) {
                    $before = new Item($before->type, $before->id, $before->label, $before->fields + [$subject->secretField => '0'], $before->personal, [...$before->secret, $subject->secretField], $before->subject);
                    $after = new Item($after->type, $after->id, $after->label, $after->fields + [$subject->secretField => '1'], $after->personal, [...$after->secret, $subject->secretField], $after->subject);
                }
                $action = $subject->event ?? match (true) {
                    $before === null => 'create',
                    $after === null, $state['method'] === 'DELETE' && $whole => 'delete',
                    default => 'update',
                };
                $changes[] = [$action, $before, $after, $subject->event !== null];
            }
            $this->app->changeLog()->recordMany($state['user'], $state['area'], $changes);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Änderung nicht protokolliert: ' . $e->getMessage());
        }
    }

    /** Antwort einer GET-Route ohne Prüfung und Erfassung (Stand von Einstellungen für das Änderungsprotokoll). */
    private function getResult(string $path): mixed
    {
        foreach ($this->routes() as $route) {
            if ($route->method === 'GET' && $route->path === $path) {
                $result = ($route->handler)(new Request('GET', $path));
                return $result instanceof Response ? $result->data : $result;
            }
        }
        return null;
    }

    /** Art der Nutzung einer Route für die Nutzungsauswertung (Domain\ActivityService::ACTIONS). */
    private static function action(Route $route): string
    {
        if (str_ends_with($route->path, '/vote')) {
            return 'vote';
        }
        return match ($route->method) {
            'POST' => 'create',
            'PUT', 'PATCH' => 'update',
            'DELETE' => 'delete',
            default => 'view',
        };
    }

    /**
     * Folgen einer Aktion (z. B. Benachrichtigungen) dürfen sie nie scheitern lassen.
     *
     * @param \Closure(): mixed $fn
     */
    private function notify(\Closure $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Benachrichtigung nicht eingereiht: ' . $e->getMessage());
        }
    }

    /**
     * Verfügbare Typen und das Abo dieses Geräts (Endpoint im Inhalt, nicht in der Adresse).
     *
     * @return array<string, mixed>
     */
    private function pushStatus(Request $r, ?User $user): array
    {
        $push = $this->app->push();
        $sub = null;
        if ($r->input('endpoint') !== null) {
            // Die App fragt beim Start nach: Abos eines Kontos, das hier nicht mehr angemeldet ist, fallen dann weg.
            $push->releaseForeign($user, $r->input('endpoint'), $r->input('auth'));
            if ($user !== null) {
                // Nach einer neuen Anmeldung: vorgemerktes Abo desselben Kontos auf diesem Gerät zurückholen.
                $push->restoreParked($user, $r->input('endpoint'), $r->input('auth'));
            }
            try {
                $sub = $push->own($user, $r->input('endpoint'), $user === null ? $r->input('auth') : null);
                $push->seen($sub); // Die App wird auf dem Gerät noch genutzt: Gast-Abo verfällt nicht.
                $sub = $push->addNewTypesTo($sub, $user); // neu angebotene Arten gleich einschalten
            } catch (ApiError) {
                $sub = null;
            }
        }
        $labels = $push->types();
        return [
            'supported' => $push->supported(),
            'publicKey' => $push->publicKey(),
            'types' => array_map(static fn (string $k): array => ['key' => $k, 'label' => $labels[$k]['label']], $push->availableTypes($user)),
            'subscription' => PushService::formatSubscription($sub),
        ];
    }

    public const BULK_MAX = 50;

    /**
     * Mehrere Konten anlegen: alle Einträge vorab prüfen (Namen, Benutzernamen und E-Mail auch untereinander,
     * Anfangspunkte, Dienstgrad); bei einem Fehler wird keiner angelegt und die Meldung nennt die Zeile. Scheitert danach
     * doch eines (z. B. Datenbank), steht es mit Grund im Ergebnis. Mit no_access je Person ohne Zugang (kein
     * Startpasswort, im Ergebnis no_access statt password; MemberService::insert). Rolle und Zusatzrollen gelten für alle.
     *
     * @return list<array<string, mixed>>
     */
    private function createUsers(mixed $level, mixed $people, mixed $extraRoles = null): array
    {
        $level = $level ?? Roles::MEMBER;
        if (!is_array($people) || $people === []) {
            throw ApiError::invalid(I18n::t('Bitte mindestens eine Person eintragen.'));
        }
        if (count($people) > self::BULK_MAX) {
            throw ApiError::invalid(I18n::t('Höchstens {max} Personen auf einmal.', ['max' => self::BULK_MAX]));
        }
        $taken = [];
        $plans = [];
        foreach (array_values($people) as $i => $p) {
            $p = is_array($p) ? $p : [];
            try {
                $prepared = $this->app->members()->prepare(['level' => $level, 'extra_roles' => $extraRoles] + $p, $taken, $this->user());
                $initial = $this->app->ranks()->prepareInitial($this->user(), $p);
                if (($initial['points'] > 0 || $initial['rank'] !== null) && $level !== Roles::MEMBER) {
                    throw ApiError::invalid(I18n::t('Anfangspunkte und Dienstgrad gibt es nur für Mitglieder.'));
                }
                $birthday = $this->birthdayInput($p['birthday'] ?? null);
                $photo = $this->photoInput($p['photo'] ?? null);
            } catch (ApiError $e) {
                $label = PersonName::join(Text::line($p['first_name'] ?? '', PersonName::MAX), Text::line($p['last_name'] ?? '', PersonName::MAX));
                $label = $label !== '' ? $label : Text::line($p['name'] ?? '', PersonName::MAX);
                $message = $label !== ''
                    ? I18n::t('Zeile {row} ({name}): {message}', ['row' => $i + 1, 'name' => $label, 'message' => $e->getMessage()])
                    : I18n::t('Zeile {row}: {message}', ['row' => $i + 1, 'message' => $e->getMessage()]);
                throw new ApiError($e->status, $e->errorCode, $message);
            }
            $plans[] = [$prepared, $initial, $birthday, $photo, Input::bool($p['no_access'] ?? null), Input::bool($p['guest_hidden'] ?? null)];
        }
        $out = [];
        foreach ($plans as [$prepared, $initial, $birthday, $photo, $noAccess, $hidden]) {
            try {
                $created = $this->app->members()->insert($prepared, $noAccess);
            } catch (\Throwable $e) {
                $out[] = ['name' => $prepared['name'], 'username' => $prepared['login'], 'error' => $e instanceof ApiError ? $e->getMessage() : I18n::t('Konnte nicht angelegt werden.')];
                continue;
            }
            $this->storeGuestHidden((int) $created['id'], $hidden, $created);
            try {
                $this->app->ranks()->applyInitial($this->user(), (int) $created['id'], $initial);
            } catch (\Throwable $e) {
                error_log('Kompanie-App: Anfangsstand nicht übernommen: ' . $e->getMessage());
                $created['warning'] = trim(($created['warning'] ?? '') . ' ' . I18n::t('Anfangspunkte bzw. Dienstgrad fehlen noch. Bitte in den Mitgliedsdetails nachtragen.'));
            }
            $this->storeBirthday((int) $created['id'], $birthday, $created);
            $this->storePhoto((int) $created['id'], $photo, $created);
            $out[] = $created;
        }
        return $out;
    }

    /**
     * Geburtstag beim Anlegen (Issue #1): „JJJJ-MM-TT“ oder „MM-TT“, vorab geprüft; nur mit eingeschaltetem Bereich.
     *
     * @return array{month: int, day: int, year: int|null}|null
     */
    private function birthdayInput(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!$this->app->features()->enabled('birthdays')) {
            throw ApiError::invalid(I18n::t('Der Bereich Geburtstage ist ausgeschaltet.'));
        }
        return $this->app->birthdays()->parse($value);
    }

    /**
     * @param array{month: int, day: int, year: int|null}|null $birthday
     * @param array<string, mixed> $created
     */
    private function storeBirthday(int $userId, ?array $birthday, array &$created): void
    {
        if ($birthday === null) {
            return;
        }
        try {
            $this->app->birthdays()->store($this->user(), $userId, $birthday);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Geburtstag nicht übernommen: ' . $e->getMessage());
            $created['warning'] = trim(($created['warning'] ?? '') . ' ' . I18n::t('Der Geburtstag fehlt noch. Bitte in den Mitgliedsdetails nachtragen.'));
        }
    }

    /**
     * Foto beim Anlegen: {name, data (Base64)}, vorab geprüft (MemberPhotoService::parse).
     *
     * @return array{bytes: string, ext: string}|null
     */
    private function photoInput(mixed $value): ?array
    {
        return $value === null || $value === '' ? null : $this->app->memberPhotos()->parse($value);
    }

    /**
     * @param array{bytes: string, ext: string}|null $photo
     * @param array<string, mixed> $created
     */
    private function storePhoto(int $userId, ?array $photo, array &$created): void
    {
        $created['photo_url'] = null;
        if ($photo === null) {
            return;
        }
        try {
            $this->app->memberPhotos()->store($this->user(), $userId, $photo);
            $created['photo_url'] = $this->app->memberPhotos()->url($userId);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: Foto nicht übernommen: ' . $e->getMessage());
            $created['warning'] = trim(($created['warning'] ?? '') . ' ' . I18n::t('Das Foto fehlt noch. Bitte in den Mitgliedsdetails nachtragen.'));
        }
    }

    /**
     * „Für Gäste ausblenden“ beim Anlegen (guest_hidden), gleich nach dem Konto; ohne den Haken bleibt alles, wie es ist.
     *
     * @param array<string, mixed> $created
     */
    private function storeGuestHidden(int $userId, bool $hidden, array &$created): void
    {
        if (!$hidden) {
            return;
        }
        try {
            $this->app->guestHidden()->store($this->user(), $userId, true);
        } catch (\Throwable $e) {
            error_log('Kompanie-App: „Für Gäste ausblenden“ nicht übernommen: ' . $e->getMessage());
            $created['warning'] = trim(($created['warning'] ?? '') . ' ' . I18n::t('„Für Gäste ausblenden“ konnte nicht gespeichert werden, Gäste sehen die Person. Bitte in den Mitgliedsdetails nachtragen.'));
        }
    }

    /**
     * Dienstgrad in den Mitgliedsdetails: Bezeichnung und Abzeichen wie in der Mitgliederliste für alle mit Zugang;
     * Stand und Verlauf nur, wer Dienstgrade verwaltet.
     *
     * @return array<string, mixed>
     */
    private function memberRank(int $userId): array
    {
        if (!$this->app->features()->enabled('ranks')) {
            return [];
        }
        $full = $this->showRanks() ? $this->app->ranks()->statusAndHistory($userId) : null;
        $status = $full['status'] ?? null;
        $rank = $status !== null ? $status['rank'] : $this->app->ranks()->current($userId);
        return ['rank_id' => $rank['id'] ?? null, 'rank_title' => $rank['title'] ?? null, 'rank_badge_url' => $rank['badge_url'] ?? null]
            + ($full !== null ? ['rank' => $full['status'], 'rank_history' => $full['history']] : []);
    }

    /**
     * Rollen für Einstellungen → Rollen, je Rolle mit den Angaben zur Aufnahme (AdmissionService::describeRole).
     *
     * @return list<array<string, mixed>>
     */
    private function roles(): array
    {
        $admissions = $this->app->admissions();
        return array_values(array_map(static fn (array $r): array => $r + $admissions->describeRole((string) $r['key']), $this->app->roles()->describe()));
    }

    /** Höchstzahl Personen je GET /members/details. */
    public const MEMBER_DETAILS_MAX = 25;

    /**
     * Seite eines Mitglieds in der Verwaltung (GET /members/{id}, auch je Person in GET /members/details).
     *
     * @return array<string, mixed>
     */
    private function memberDetail(int $id): array
    {
        $a = $this->app;
        $detail = $a->members()->detail($id, $this->user());
        return $detail
            // Foto: sehen alle hier; ändern nur, wer das Konto verwalten darf
            + ['photo_url' => $a->memberPhotos()->url($id), 'photo_editable' => $a->memberPhotos()->canEdit($this->user(), $id)]
            + ($this->user()->can(Cap::ViewAccounts) || $this->user()->can(Cap::ManageFormer) ? ['guest_hidden' => $a->guestHidden()->isHidden($id)] : [])
            + $this->memberRank($id)
            // Zweiter Faktor eingerichtet: nur für Admins, die ihn zurücksetzen dürfen
            + ($this->user()->isAdmin() && $a->secondFactor()->available() ? ['second_factor' => $a->secondFactor()->required($id)] : [])
            + ($this->showTitles() ? ['titles' => $a->titles()->of($id)] : [])
            + ($this->showCompanies() ? ['companies' => $a->companies()->of($id)] : [])
            // Persönliche Angaben (E-Mail, Handynummer, Adresse) und Geburtstag mit Jahr und Schaltern (Issue #1) nur mit
            // view_personal: Wer etwa nur Punkte verwaltet oder Konten anlegt, sieht kein Geburtsdatum, auch kein verborgenes
            + ($this->user()->can(Cap::ViewPersonal) ? ['personal' => $a->members()->personal($id), 'email_editable' => $a->members()->canEditEmail($this->user(), $id)] : [])
            + ($a->features()->enabled('birthdays') && $this->user()->can(Cap::ViewPersonal) ? ['birthday' => $a->birthdays()->of($id)] : [])
            // Eintritt: öffentlich wie in der Mitgliederliste (ändern mit create_users)
            + ['join_year' => $a->joinYears()->of($id)]
            // Aufnahme als Mitglied: Anwärter-Rolle, „Anwärter seit“ und Stand der Voraussetzung (null, wenn kein Anwärter)
            + ($this->user()->can(Cap::ViewAccounts) ? ['admission' => $a->admissions()->statusOf($id)] : [])
            // Anwesenheit (gespeicherte Einträge und Summen) mit Bereich und Recht view_attendance
            + ($a->features()->enabled('attendance') && $this->user()->can(Cap::ViewAttendance) ? ['attendance' => $a->attendance()->ofMember($id)] : [])
            // Ehemalig: Grund, Eintritt, Ausscheiden (sonst null)
            + ['former' => $a->formerMembers()->of($id)];
    }

    /**
     * Ids aus der Adresse („1,2,3“ oder als Liste): nur positive ganze Zahlen, jede einmal, in der angegebenen
     * Reihenfolge; anderes Format ergibt eine leere Liste.
     *
     * @return list<int>
     */
    private static function idList(mixed $raw): array
    {
        $parts = is_array($raw) ? $raw : (is_string($raw) ? explode(',', $raw) : []);
        $ids = [];
        foreach ($parts as $p) {
            if (!is_string($p) && !is_int($p)) {
                return [];
            }
            $p = trim((string) $p);
            if (!ctype_digit($p) || (int) $p <= 0) {
                return [];
            }
            $ids[(int) $p] = true;
        }
        return array_keys($ids);
    }

    /**
     * Mitgliederliste für alle (auch ohne Anmeldung): Namen und Fotos der Mitglieder und Anwärter, mit den Bereichen auch
     * Dienstgrad (mit Abzeichen) und Titel, bei Anwärtern der Name ihrer Rolle (candidate_role). Sonst keine Rollen,
     * Punkte, Strafen oder Kontodaten. Geburtstag (mit dem Bereich Geburtstage) nur, soweit die Person ihn dem
     * Betrachter zeigt (ProfileVisibility), sonst null; Eintritt (join_year, join_date) für alle, null ohne Eintrag. Mit $entries dieselben Angaben zu anderen Personen (Ehemalige, ohne Geburtstag und Eintritt: Sie haben
     * ihre eigenen Daten). Für Gäste ausgeblendete Personen fehlen, wenn der Betrachter Gast ist (GuestHiddenService).
     * Öffentlich, damit der Shortcode [kompanie_mitglieder] dieselbe Liste zeigt.
     *
     * @param list<array<string, mixed>>|null $entries
     * @return list<array<string, mixed>>
     */
    public function directory(?array $entries = null): array
    {
        $a = $this->app;
        $photos = $a->memberPhotos()->urls();
        $ranks = $a->features()->enabled('ranks') ? $a->ranks()->assigned() : null;
        $titles = $a->features()->enabled('titles') ? $a->titles()->byUser() : null;
        $viewer = $a->authContext->currentUser();
        // Kompanien (Issue #280): mit dem Bereich und dem Recht, sie zu sehen; zum Filtern in der Mitgliederliste
        $companies = $a->features()->enabled('companies') && ($viewer ?? $a->anonymous())->can(Cap::ViewCompanies) ? $a->companies()->byUser() : null;
        $birthdays = $entries === null && $a->features()->enabled('birthdays') ? $a->birthdays()->shownTo($viewer) : null;
        $joined = $entries === null ? $a->joinYears()->repository()->all() : null;
        return array_map(static fn (array $m): array => $m
            + ['photo_url' => $photos[$m['id']] ?? null]
            + ($ranks !== null ? ['rank_id' => $ranks[$m['id']]['id'] ?? null, 'rank_title' => $ranks[$m['id']]['title'] ?? null, 'rank_badge_url' => $ranks[$m['id']]['badge_url'] ?? null] : [])
            + ($titles !== null ? ['titles' => $titles[$m['id']] ?? []] : [])
            + ($companies !== null ? ['companies' => $companies[$m['id']] ?? []] : [])
            + ($birthdays !== null ? ['birthday' => $birthdays[$m['id']] ?? null] : [])
            + ($joined !== null ? ['join_year' => $joined[$m['id']]['year'] ?? null, 'join_date' => $joined[$m['id']]['date'] ?? null] : []), $a->guestHidden()->filter($viewer, $entries ?? $a->members()->directory()));
    }

    /**
     * Kompanien (Issue #280) mit ihren Mitgliedern wie in der Mitgliederliste: Foto, Titel und Dienstgrad dazu (ohne
     * Geburtstag und Eintritt). Wer die Namen sieht, regelt CompanyService::list (Bereich directory
     * und view_directory).
     *
     * @return list<array<string, mixed>>
     */
    private function companies(): array
    {
        $list = $this->app->companies()->list($this->app->authContext->currentUser());
        $ids = [];
        foreach ($list as $c) {
            foreach ($c['members'] ?? [] as $m) {
                $ids[$m['id']] = true;
            }
        }
        if ($ids === []) {
            return $list;
        }
        $entries = [];
        foreach ($this->directory(array_values(array_filter($this->app->members()->directory(), static fn (array $m): bool => isset($ids[$m['id']])))) as $e) {
            unset($e['companies']);
            $entries[$e['id']] = $e;
        }
        return array_map(static function (array $c) use ($entries): array {
            if (isset($c['members'])) {
                $c['members'] = array_map(static fn (array $m): array => $entries[$m['id']] ?? $m, $c['members']);
            }
            return $c;
        }, $list);
    }

    /** Stand, Verlauf und frühere Mitglieder mit Dienstgrad in Mitgliederliste und -details: Bereich an und Recht, sie zu sehen. */
    private function showRanks(): bool
    {
        return $this->app->features()->enabled('ranks') && $this->can(Cap::ViewPromotions);
    }

    /** Auskunft als Datei (meine-daten-… bzw. daten-<id>-…), nie zwischengespeichert. */
    private function personalData(int $userId): Response
    {
        $a = $this->app;
        $data = $a->personalData()->export($this->user(), $userId);
        $date = $a->time()->format($a->time()->timestamp(), 'Y-m-d');
        $name = $this->user()->id === $userId ? 'meine-daten-' . $date . '.json' : 'daten-' . $userId . '-' . $date . '.json';
        return Response::attachment($data, $name);
    }

    /** Kompanien in den Mitgliedsdetails der Verwaltung: Bereich an und Recht, die Zuordnung zu sehen (Issue #280). */
    private function showCompanies(): bool
    {
        return $this->app->features()->enabled('companies') && $this->can(Cap::ViewCompanyMembers);
    }

    /** Titel in Mitgliederliste und -details: Bereich an und Recht, sie zu sehen. */
    private function showTitles(): bool
    {
        return $this->app->features()->enabled('titles') && $this->can(Cap::ViewTitles);
    }

    /** Fehlercode für ein ungültiges, abgelaufenes oder widerrufenes Zugriffstoken (401 mit WWW-Authenticate) */
    public const INVALID_TOKEN = 'invalid_token';

    /**
     * Anfrage mit Zugriffstoken für KI-Assistenten (Domain\AccessTokenService): Das Token muss gelten, die Route muss
     * Tokens annehmen (Route::$token), und mit dem Umfang read sind nur lesende Anfragen erlaubt (wie bei der Vorschau).
     */
    private function authorizeToken(Route $route, Request $request): void
    {
        $tokens = $this->app->tokenContext();
        // Ausgeschaltet: den MCP-Endpunkt gibt es nicht (Plan: 404), andere Routen lehnen das Token ab (401).
        if ($route->path === self::MCP_PATH && !$this->app->accessTokens()->enabled()) {
            throw ApiError::notFound(I18n::t('Unbekannte Adresse.'));
        }
        if ($tokens->currentUser() === null) {
            throw new ApiError(401, self::INVALID_TOKEN, I18n::t('Der Zugang ist abgelaufen oder wurde widerrufen. Bitte neu verbinden.'));
        }
        if (!$route->token && !McpTools::covers($route->method, $route->path)) {
            throw new ApiError(403, 'token_not_allowed', I18n::t('Das geht mit einem Zugang für KI-Assistenten nicht.'));
        }
        // Nur in Bereichen, die die Person beim Verbinden angehakt hat (Mcp\Areas)
        $tool = $route->token ? null : McpTools::forRoute($route->method, $route->path);
        $areas = new McpAreas($this->app);
        if ($tool !== null && !$areas->granted($areas->of($tool))) {
            throw new ApiError(403, 'token_area', I18n::t('Auf diesen Bereich darf dieser Zugang nicht zugreifen.'));
        }
        // Der MCP-Endpunkt nimmt jede Anfrage per POST an; ob ein Werkzeug ändern darf, prüft die Route, die es aufruft.
        if ($route->path !== self::MCP_PATH && $tokens->scope() !== AccessTokenService::WRITE && !in_array($request->method, ['GET', 'HEAD'], true)) {
            throw new ApiError(403, 'token_readonly', I18n::t('Dieser Zugang darf nur lesen.'));
        }
    }

    /** Route mit dieser Methode und diesem Pfad (mit Platzhaltern, z. B. „/events/{id}“); null, wenn es keine gibt. */
    public function routeFor(string $method, string $path): ?Route
    {
        foreach ($this->routes() as $route) {
            if ($route->method === $method && $route->path === $path) {
                return $route;
            }
        }
        return null;
    }

    /** Dürfte die laufende Anfrage die Route aufrufen (Bereich an und Recht vorhanden)? Wie run() und authorize(), ohne Fehler. */
    public function permits(Route $route): bool
    {
        if ($route->feature !== null && !$this->app->features()->enabled($route->feature)) {
            return false;
        }
        try {
            $this->authorize($route);
            return true;
        } catch (ApiError) {
            return false;
        }
    }

    private function authorize(Route $route): void
    {
        if ($route->access === Route::PUBLIC) {
            return;
        }
        $user = $this->app->authContext->currentUser();
        $needed = $route->access instanceof Cap ? [$route->access] : (is_array($route->access) ? $route->access : []);
        // Ohne Anmeldung gelten die Rechte von Gast (App::viewer); was Gast nicht sieht, braucht eine Anmeldung.
        $viewer = $user ?? $this->app->viewer();
        $allowed = array_filter($needed, static fn (Cap $c): bool => $viewer->can($c)) !== [];
        if ($user === null && !($needed !== [] && $allowed)) {
            throw ApiError::notLoggedIn();
        }
        if ($needed !== [] && !$allowed) {
            throw ApiError::forbidden($route->denyMessage());
        }
    }

    /**
     * Konto für die Signatur: null (bzw. 403 mit $require), wenn es keine einrichten kann.
     */
    private function signatureUser(bool $require = false): ?User
    {
        $user = $this->user();
        if (SignatureService::allowed($user)) {
            return $user;
        }
        if ($require) {
            throw ApiError::forbidden(I18n::t('Eine Signatur können Mitglieder und Anwärter einrichten.'));
        }
        return null;
    }

    /**
     * Mails vom Brett (gewünscht, möglich, Adresse hinterlegt) und Benachrichtigungen per Mail (Arten, gewählte).
     *
     * @return array{board: bool, available: bool, email: bool, notifications: array{available: bool, types: list<array{key: string, label: string}>, selected: list<string>}}
     */
    private function mailSettings(): array
    {
        $user = $this->user();
        $recipient = BoardService::isRecipient($user);
        return [
            'board' => $recipient && $this->app->boardMail()->wants($user->id),
            'available' => $recipient && $this->app->boardMail()->available(),
            'email' => trim((string) ($this->app->users->profile($user->id)['email'] ?? '')) !== '',
            'notifications' => $this->app->notificationMails()->settings($user),
        ];
    }

    /**
     * Zugang für KI-Assistenten: Schalter, Adresse des MCP-Endpunkts (zum Eintragen im KI-Assistenten), ob die Anmeldung
     * per OAuth möglich ist, und die Zugänge (einer Person bzw. aller bei null).
     *
     * @return array<string, mixed>
     */
    private function aiAccess(?int $userId): array
    {
        $a = $this->app;
        return [
            'enabled' => $a->accessTokens()->enabled(),
            'mcp_url' => $a->oauth()->resource(),
            'oauth' => $a->oauth()->available(),
            'tokens' => $a->accessTokens()->list($userId),
        ];
    }

    private function user(): User
    {
        return $this->app->authContext->currentUser() ?? throw ApiError::notLoggedIn();
    }

    /** Recht dessen, der die Anfrage stellt; ohne Anmeldung das von Gast (App::can). */
    private function can(Cap $cap): bool
    {
        return $this->app->can($cap);
    }

    /** Laufzeit-Konfiguration für die App. */
    public function config(): array
    {
        $a = $this->app;
        // Für die App: an und eingerichtet (ein Kalender ohne Adresse hätte nichts zu zeigen).
        $features = [];
        foreach ($a->features()->all() as $key => $on) {
            $features[$key] = $on && $a->features()->configured($key);
        }
        $user = $a->authContext->currentUser();
        // Kachel „Aufnahmen“: erfüllt und bald erfüllt (eine Auswertung für beide Zahlen)
        $admissionCounts = $user !== null && $this->can(Cap::ViewAccounts) && ($features['attendance'] ?? false) ? $a->admissions()->counts() : null;
        return [
            'apiBase' => $a->env->apiBase(),
            'appUrl' => $a->env->appUrl(),
            'swUrl' => $a->env->serviceWorkerUrl(),
            'siteUrl' => $a->env->siteUrl(),
            'variant' => $a->env->variant(),
            'version' => $a->env->version(),
            'csrf' => [
                'header' => $a->authenticator->csrfHeader(),
                'token' => $a->authenticator->csrfToken(),
                'expiresAt' => $a->authenticator->csrfExpiresAt(),
                'refreshUrl' => $a->authenticator->csrfRefreshUrl(),
            ],
            // Daten der App auf dem Gerät zurücksetzen, wenn die Anmeldung dort nicht ankommt (Http\DeviceReset)
            'resetUrl' => $a->env->resetUrl(),
            'auth' => [
                'mode' => $a->authenticator->mode(),
                'loginUrl' => $a->authenticator->loginUrl(),
                'logoutUrl' => $a->authenticator->logoutUrl(),
                // Angemeldete Geräte unter Meins → Konto
                'devices' => !$a->preview()->active() && $a->authenticator->devices() !== null,
                // Zweiter Faktor unter Meins → Konto
                'secondFactor' => $user !== null && !$a->preview()->active() && $a->secondFactor()->available(),
            ],
            'features' => $features,
            // Nur die Webseite gebucht (Features::websiteOnly): Die App ist dann bloß ihre Verwaltung
            'websiteOnly' => $a->features()->websiteOnly(),
            // Fehlermeldungen (Issue #64): gehen zuerst an die Admins, darum immer möglich (Knopf „Fehler melden“);
            // openReports: offene Meldungen für alle mit view_reports (Zähler in der Verwaltung), sonst null
            'reports' => true,
            'openReports' => $user !== null && $this->can(Cap::ViewReports) ? $a->bugReports()->openCount() : null,
            // Zugang beantragen (Issue #314): Link „Zugang beantragen“ für Gäste; pendingRegistrations: offene Anfragen
            // für alle, die freigeben (Zähler in der Verwaltung), sonst null
            'registration' => $a->registrations()->enabled(),
            // „Passwort vergessen“ per E-Mail möglich: Link im Anmeldeformular
            'passwordReset' => $a->passwordResets()->enabled(),
            'pendingRegistrations' => $user !== null && $this->can(Cap::ViewAccounts) ? $a->registrations()->countPending() : null,
            // Einreichen von Bildern und Videos erlaubt (Einstellungen → Galerie): sonst kein Knopf „einreichen“
            'gallerySubmissions' => ($features['gallery'] ?? false) && $a->gallerySubmissions()->enabled(),
            // Zu- und Absagen bei Terminen eingeschaltet (Einstellungen → Kalender, Vorgabe aus)
            'eventResponses' => ($features['calendar'] ?? false) && $a->eventResponses()->enabled(),
            // Terminarten (Einstellungen → Kalender), z. B. Versammlung: zur Auswahl am Termin und an Anwesenheitslisten
            'eventKinds' => ($features['calendar'] ?? false) || ($features['attendance'] ?? false) ? $a->eventKinds()->options() : [],
            // Terminarten ohne Schild neben dem Titel des Termins (Einstellungen → Kalender, Vorgabe: keine)
            'eventKindsHidden' => ($features['calendar'] ?? false) || ($features['attendance'] ?? false) ? $a->eventKinds()->hiddenTags() : [],
            // admissionsDue: Anwärter, die die Voraussetzung für die Aufnahme erfüllen (Kachel „Aufnahmen“), für create_users
            // mit dem Bereich Anwesenheit (auch ohne Anwärter-Rolle: die Seite erklärt dann, wie man sie einrichtet); sonst null
            // (keine Kachel)
            'admissionsDue' => $admissionCounts['due'] ?? null,
            // admissionsSoon: Anwärter kurz vor der Aufnahme (noch nicht erfüllt; zweiter Kreis an der Kachel), sonst wie oben null
            'admissionsSoon' => $admissionCounts['soon'] ?? null,
            // jubileesDue: Jubiläen im laufenden Jahr, die noch nicht als geehrt abgehakt sind (Kachel „Jubiläen“), mit
            // view_jubilees; sonst null (keine Kachel)
            'jubileesDue' => $this->can(Cap::ViewJubilees) ? $a->jubilees()->due() : null,
            // myEquipment: wie viel Ausrüstung die angemeldete Person hat (Summe der Mengen, Issue #575; Karte „Meine
            // Ausrüstung“ unter Meins nur, wenn größer 0); null ohne Anmeldung oder ohne Bereich Inventar
            'myEquipment' => $user !== null && !$user->preview && ($features['inventory'] ?? false) ? $a->inventory()->issuedTo($user->id) : null,
            // myReservations: wie viele Vormerkungen aus dem Inventar für die Person noch abzuholen sind (Menüpunkt „Meine
            // Ausrüstung“ auch dann); null wie bei myEquipment
            'myReservations' => $user !== null && !$user->preview && ($features['inventory'] ?? false) ? $a->inventoryReservations()->openCount($user->id) : null,
            // listsToFill: Listen zum Ausfüllen (Issue #572) für die Kachel Listen unter Intern: wie viele freigegebene Listen die
            // Person sieht (Kachel nur, wenn größer 0) und bei wie vielen noch etwas offen ist (Zahl im Kreis); null ohne Anmeldung
            // oder ohne Bereich Listen
            'listsToFill' => $user !== null && ($features['lists'] ?? false) ? $a->lists()->counts($user) : null,
            // workDuties: Arbeitsdienste für die Kachel unter Intern: wie viele kommende Dienste die Person hat (Zahl im Kreis);
            // null ohne Anmeldung oder ohne Bereich Arbeitsdienste
            'workDuties' => $user !== null && ($features['work_duties'] ?? false) ? $a->workDuties()->counts($user) : null,
            // Impressum und Datenschutzerklärung der Kompanie (Einstellungen → Impressum und Datenschutz): für alle, auch Gäste
            'legal' => self::legalLinks($a->settingsService()->legal()),
            // Handbuch auf GitHub Pages der Kompanie: neben updates.json (Issue #12)
            'handbookUrl' => self::handbookUrl((string) ($a->packageConfig['updatesUrl'] ?? '')),
            // Bezeichnungen und Punktefaktor der Rollen (vom Admin in der App festgelegt)
            // Bezeichnungen in der Sprache der Anfrage (eingetragen, sonst übersetzte Vorgabe, sonst deutsch)
            'roles' => array_map(static fn (array $r): array => ['label' => $a->translations()->name('role', $r['key'], $r['label'])] + $r, $a->roles()->publicList()),
            // Sprachen, die die App anbietet (die Basissprache zuerst; nur sie = kein Umschalter)
            'languages' => $a->languages()->enabled(),
            // Basissprache der Kompanie (kompanie.json „language“): Sprache der Inhalte und eigenen Namen
            'base_language' => I18n::base(),
            // level ist die Grundrolle; extra_roles die Zusatzrollen (Issue #66), capabilities alle Rechte zusammen
            // photo_url: eigenes Foto (Konto), null ohne; create_roles bzw. create_extra_roles: Grund- bzw. Zusatzrollen, die
            // die Person beim Anlegen vergeben darf (RoleService::canCreateAs, creatableExtraRoles), nur mit create_users
            // locale: Sprache am Konto (null = nichts gewählt)
            'user' => $user !== null ? $user->toArray() + ['extra_roles' => $a->roles()->extraRolesOf($user), 'photo_url' => $a->memberPhotos()->url($user->id), 'locale' => $a->languages()->ofUser($user->id)]
                + ($this->can(Cap::CreateUsers) ? ['create_roles' => $a->roles()->creatableRoles($user), 'create_extra_roles' => $a->roles()->creatableExtraRoles($user)] : []) : null,
            // Rechte ohne Anmeldung (die der Rolle Gast): Was die App dann zeigt
            'guestCapabilities' => array_map(static fn (Cap $c): string => $c->value, $a->roles()->guestCapabilities()),
            // Nur für Admins: Einrichtungsassistent beim ersten Öffnen anbieten.
            'maintenance' => self::maintenanceInfo($a->maintenance()->state()),
            // Eigener Name, Texte und Logo (Einstellungen → Aussehen), gehen vor denen aus dem Paket; null = keine
            'branding' => $a->branding()->forConfig(),
            // Testkopie der echten App: Hinweis auf jeder Seite
            'testCopy' => $a->testCopy,
            // Einrichtbare Navigation (Issue #277): null = Standardnavigation; nur Darstellung, die Rechte prüfen die Routen
            'navigation' => $a->navigation()->get(),
            // Eigene Leiste für Gäste (ohne Anmeldung oder mit Grundrolle Gast); null = dieselbe wie für Angemeldete
            'navigation_guest' => $a->navigation()->guest(),
            // Eigene Namen, Symbole und Startseiten (Issue #362); section_labels = die Namen als Abschnitte (brand.labels.sections)
            'navigation_names' => self::jsonObject($a->navigation()->names()),
            'navigation_start' => self::jsonObject($a->navigation()->start()),
            'navigation_labels' => $a->navigation()->showLabels(),
            // Reihenfolge der Kacheln in „Intern“ der Standardnavigation und in der Verwaltung; leer = Standard
            'navigation_intern_order' => $a->navigation()->internOrder(),
            'admin_order' => self::jsonObject($a->navigation()->adminOrder()),
            // Persönliche Anordnung der Kacheln (Seite => Spaltenzahl => Kacheln), nur angemeldet; in der Vorschau null, damit
            // sie die Vorgabe zeigt (die Identität bleibt die des Admins)
            // Vorgabe des Admins für die Anordnung der Kacheln (gilt ohne eigene Anordnung und in der Vorschau)
            'tile_defaults' => self::jsonObject(array_map(self::jsonObject(...), $a->tileLayouts()->defaults())),
            'tile_layouts' => $user !== null && !$a->preview()->active() ? self::jsonObject(array_map(self::jsonObject(...), $a->tileLayouts()->all($user->id))) : null,
            'section_labels' => self::jsonObject($a->navigation()->sectionOverrides($a->features()->enabled('directory'), $a->features()->enabled('offices'))),
            // Dieselben Namen in jeder weiteren eingeschalteten Sprache (Plan „Mehrsprachigkeit“): eingetragen, sonst deutsch
            'section_labels_i18n' => self::jsonObject($this->sectionLabelsByLocale()),
            // Eigene Namen je weiterer Sprache: Sprache => Art (nav, role) => Kennung => Feld => Text (TranslationService)
            'name_translations' => self::jsonObject($a->translations()->all()),
            // News in der App geschrieben (Quelle „app“): Wer manage_news hat, sieht dort Knöpfe zum Schreiben und Ändern
            'newsInApp' => ($features['news'] ?? false) && $a->newsService()->inApp(),
            // Beiträge der WordPress-Seite im Editor von WordPress schreiben (Quelle site, manage_news): Adresse für „Neuer Beitrag“
            'newsEditorUrl' => ($features['news'] ?? false) ? $a->newsService()->editorUrl($user) : null,
            // Interner Kalender in der App gepflegt (Quelle „app“): Wer manage_calendar hat, sieht bei den Terminen den Knopf dafür
            'calendarInApp' => ($features['calendar'] ?? false) && $a->calendar()->inApp(),
            // Kalender-Abo (Issue #571): Knopf „Kalender abonnieren“ bei den Terminen und Karte unter Meins → Konto; nicht in
            // der Vorschau (die Identität bleibt die des Admins, die Adresse wäre seine)
            'calendarFeed' => !$a->preview()->active() && $a->calendarFeed()->available($user),
            // Eigene Seiten (Issue #287), die die Person lesen darf: für die Kacheln unter „Seiten“ (ohne Text)
            'pages' => array_map(static fn (array $p): array => ['id' => $p['id'], 'title' => $p['title']] + (isset($p['title_i18n']) ? ['title_i18n' => $p['title_i18n']] : []), $a->pages()->navigation($user)),
            'setupPending' => $this->can(Cap::ManageSettings) && !(bool) $a->settings->get(self::SETUP_SETTING, false),
            // Die Einrichtung fragt auch Sprache, Name, Logo und Farben ab (neutrales Paket, ADR 0012)
            'setupBranding' => $this->can(Cap::ManageSettings) && $a->setupBranding(),
            // Datensicherung als Datei herunterladen (Domain\BackupDownload); nur für Admins, nicht in der Vorschau
            'backupUrl' => $a->backup !== null && $this->can(Cap::ManageSettings) && !$a->preview()->active() ? $a->env->backupUrl() : null,
            // Vorschau „App als Rolle ansehen“ (Issue #63): {role, label}, null ohne (gültige) Vorschau
            'preview' => $a->preview()->info(),
            // Passive (Bereich passive): wie viele die Person betreut (Punkt „Meine Passiven“ unter Meins); 0 ohne
            'caredPassives' => $a->passives()->countMine($user),
            // Geburtstage (Issue #1): Vorlauf der Karte „Anstehende Geburtstage“ in Tagen; null ohne den Bereich
            'birthdays' => ($features['birthdays'] ?? false) ? ['upcomingDays' => $a->birthdays()->upcomingDays()] : null,
        ];
    }

    /**
     * @param array{on: bool, reason: string, since: int, by: int} $state
     * @return array{on: bool, reason: string, since: int}
     */
    private static function maintenanceInfo(array $state): array
    {
        return ['on' => $state['on'], 'reason' => $state['reason'], 'since' => $state['since']];
    }

    /**
     * @param array{imprint_url: string, privacy_url: string} $legal
     * @return array{imprint: string|null, privacy: string|null}
     */
    private static function legalLinks(array $legal): array
    {
        return [
            'imprint' => $legal['imprint_url'] !== '' ? $legal['imprint_url'] : null,
            'privacy' => $legal['privacy_url'] !== '' ? $legal['privacy_url'] : null,
        ];
    }

    /**
     * Leere Zuordnung als JSON-Objekt ({}) statt Liste ([]), wie in api/openapi.yaml.
     *
     * @param array<mixed> $map
     * @return array<mixed>|\stdClass
     */
    /**
     * Eigene Namen der Bereiche (section_labels) in jeder weiteren eingeschalteten Sprache.
     *
     * @return array<string, array<string, string>|\stdClass>
     */
    private function sectionLabelsByLocale(): array
    {
        $a = $this->app;
        $out = [];
        foreach (array_diff($a->languages()->enabled(), [I18n::base()]) as $locale) {
            $out[$locale] = self::jsonObject($a->navigation()->sectionOverrides($a->features()->enabled('directory'), $a->features()->enabled('offices'), $locale));
        }
        return $out;
    }

    private static function jsonObject(array $map): array|\stdClass
    {
        return $map === [] ? new \stdClass() : $map;
    }

    /** https://…/updates.json → https://…/handbuch/ (dort liegt die Seite der Kompanie); sonst null. */
    public static function handbookUrl(string $updatesUrl): ?string
    {
        return preg_match('#^(https://[^?\#]+/)updates\.json$#', trim($updatesUrl), $m) ? $m[1] . 'handbuch/' : null;
    }

    /** @return Route[] */
    private function build(): array
    {
        // Je Thema eine Datei unter Http/Routes/. Die Reihenfolge zählt: Es gilt die erste Route, die passt.
        return [
            ...$this->accountRoutes(),
            ...$this->contactRoutes(),
            ...$this->eventRoutes(),
            ...$this->galleryRoutes(),
            ...$this->rankRoutes(),
            ...$this->pageRoutes(),
            ...$this->documentRoutes(),
            ...$this->boardRoutes(),
            ...$this->inventoryRoutes(),
            ...$this->memberRoutes(),
            ...$this->settingsRoutes(),
            ...$this->maintenanceRoutes(),
            ...$this->scoreRoutes(),
        ];
    }
}
