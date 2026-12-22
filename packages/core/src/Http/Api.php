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
use KompanieApp\Core\Domain\TranslationOverview;
use KompanieApp\Core\Domain\TranslationService;
use KompanieApp\Core\Domain\AdmissionService;
use KompanieApp\Core\Domain\AttachmentService;
use KompanieApp\Core\Domain\BoardService;
use KompanieApp\Core\Domain\EventService;
use KompanieApp\Core\Domain\Input;
use KompanieApp\Core\Domain\PersonName;
use KompanieApp\Core\Domain\ReportService;
use KompanieApp\Core\Domain\SignatureService;
use KompanieApp\Core\Domain\StatusService;
use KompanieApp\Core\Domain\Text;
use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Mcp\Areas as McpAreas;
use KompanieApp\Core\Mcp\Tools as McpTools;
use KompanieApp\Core\Port\DeviceSessions;
use KompanieApp\Core\Push\PushService;
use KompanieApp\Core\Storage\BackupCrypto;
use KompanieApp\Core\Storage\Sql\DatabaseException;
use KompanieApp\Core\Telemetry\Code;
use KompanieApp\Core\Telemetry\Detail;
use KompanieApp\Core\Update\StatusReporter;
use KompanieApp\Core\Update\UpdateService;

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
    private const NOT_TRACKED = ['/config', '/auth/csrf', '/auth/login', '/auth/logout', '/auth/password-reset', '/auth/password-reset/confirm', '/push/status', '/me/push/status', '/push', '/me/push', '/reports/form', '/registration/form', self::MCP_PATH, '/oauth/protected-resource', '/.well-known/oauth-protected-resource', '/.well-known/oauth-authorization-server', '/.well-known/openid-configuration', '/oauth/authorize', '/oauth/token', '/oauth/register', '/oauth/requests/{key}'];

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
            $plans[] = [$prepared, $initial, $birthday, $photo, Input::bool($p['no_access'] ?? null)];
        }
        $out = [];
        foreach ($plans as [$prepared, $initial, $birthday, $photo, $noAccess]) {
            try {
                $created = $this->app->members()->insert($prepared, $noAccess);
            } catch (\Throwable $e) {
                $out[] = ['name' => $prepared['name'], 'username' => $prepared['login'], 'error' => $e instanceof ApiError ? $e->getMessage() : I18n::t('Konnte nicht angelegt werden.')];
                continue;
            }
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
        $status = $this->showRanks() ? $this->app->ranks()->status($userId) : null;
        $rank = $status !== null ? $status['rank'] : $this->app->ranks()->current($userId);
        return ['rank_id' => $rank['id'] ?? null, 'rank_title' => $rank['title'] ?? null, 'rank_badge_url' => $rank['badge_url'] ?? null]
            + ($status !== null ? ['rank' => $status, 'rank_history' => $this->app->ranks()->history($userId)] : []);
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

    /**
     * Eintritt je Person für die Mitgliederliste der Verwaltung: mit view_accounts alle eingetragenen, sonst nur die, welche
     * die Person dem Betrachter auf ihrer Seite zeigt (Mitgliedern bzw. öffentlich), wie in der Mitgliederliste unter „Intern“.
     *
     * @return array<int, string> Benutzer-ID => Eintritt (JJJJ-MM-TT oder JJJJ)
     */
    private function joinedShown(): array
    {
        $joinYears = $this->app->joinYears();
        if ($this->user()->can(Cap::ViewAccounts)) {
            return $joinYears->repository()->all();
        }
        return array_map(static fn (array $j): string => $j['date'], $joinYears->shownTo($this->user()));
    }

    /**
     * Eintritt einer Person in ihren Details (Verwaltung): mit view_accounts samt Anzeige, sonst nur, soweit sie ihn dem
     * Betrachter zeigt (ohne die Anzeige); null ohne (sichtbaren) Eintrag.
     *
     * @return array{year: int, date: string, profile?: string}|null
     */
    private function joinYearShown(int $id): ?array
    {
        $joinYears = $this->app->joinYears();
        if ($this->user()->can(Cap::ViewAccounts)) {
            return $joinYears->of($id);
        }
        return $joinYears->shownTo($this->user())[$id] ?? null;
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
            + $this->memberRank($id)
            // Zweiter Faktor eingerichtet: nur für Admins, die ihn zurücksetzen dürfen
            + ($this->user()->isAdmin() && $a->secondFactor()->available() ? ['second_factor' => $detail['level'] === Roles::ADMIN && $a->secondFactor()->required($id)] : [])
            + ($this->showTitles() ? ['titles' => $a->titles()->of($id)] : [])
            + ($this->showCompanies() ? ['companies' => $a->companies()->of($id)] : [])
            // Persönliche Angaben (E-Mail, Handynummer, Adresse) und Geburtstag mit Jahr und Schaltern (Issue #1) nur mit
            // view_personal: Wer etwa nur Punkte verwaltet oder Konten anlegt, sieht kein Geburtsdatum, auch kein verborgenes
            + ($this->user()->can(Cap::ViewPersonal) ? ['personal' => $a->members()->personal($id)] : [])
            + ($a->features()->enabled('birthdays') && $this->user()->can(Cap::ViewPersonal) ? ['birthday' => $a->birthdays()->of($id)] : [])
            // Eintritt: mit view_accounts jeder eingetragene samt Anzeige (ändern mit create_users, setzt view_accounts voraus),
            // sonst nur, soweit die Person ihn auf ihrer Seite in der Mitgliederliste zeigt (ohne die Anzeige)
            + ['join_year' => $this->joinYearShown($id)]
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
     * Punkte, Strafen oder Kontodaten. Geburtstag (mit dem Bereich Geburtstage) und Eintritt (join_year, join_date) nur,
     * soweit die Person sie dem Betrachter zeigt (ProfileVisibility), sonst null. Mit $entries dieselben Angaben zu anderen Personen (Ehemalige, ohne Geburtstag und Eintritt: Sie haben
     * ihre eigenen Daten).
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
        $joined = $entries === null ? $a->joinYears()->shownTo($viewer) : null;
        return array_map(static fn (array $m): array => $m
            + ['photo_url' => $photos[$m['id']] ?? null]
            + ($ranks !== null ? ['rank_id' => $ranks[$m['id']]['id'] ?? null, 'rank_title' => $ranks[$m['id']]['title'] ?? null, 'rank_badge_url' => $ranks[$m['id']]['badge_url'] ?? null] : [])
            + ($titles !== null ? ['titles' => $titles[$m['id']] ?? []] : [])
            + ($companies !== null ? ['companies' => $companies[$m['id']] ?? []] : [])
            + ($birthdays !== null ? ['birthday' => $birthdays[$m['id']] ?? null] : [])
            + ($joined !== null ? ['join_year' => $joined[$m['id']]['year'] ?? null, 'join_date' => $joined[$m['id']]['date'] ?? null] : []), $entries ?? $a->members()->directory());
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
                'secondFactor' => $user !== null && $user->isAdmin() && !$a->preview()->active() && $a->secondFactor()->available(),
            ],
            'features' => $features,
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
            'pages' => array_map(static fn (array $p): array => ['id' => $p['id'], 'title' => $p['title']] + (isset($p['title_i18n']) ? ['title_i18n' => $p['title_i18n']] : []), $a->pages()->list($user)),
            'setupPending' => $this->can(Cap::ManageSettings) && !(bool) $a->settings->get(self::SETUP_SETTING, false),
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
        $a = $this->app;
        $P = Route::PUBLIC;
        $L = Route::LOGIN;
        $denyMember = static fn (): string => I18n::t('Dieser Bereich ist nur für Mitglieder.');
        $denyView = static fn (): string => I18n::t('Diesen Bereich darfst du nicht sehen.');
        $denyCalendar = static fn (): string => I18n::t('Der interne Kalender ist nur für Mitglieder und Rollen mit dem internen Kalender (z. B. Anwärter).');
        $denyManage = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyEvents = static fn (): string => I18n::t('Nur Administratoren dürfen öffentliche Termine pflegen.');
        $denyUsers = static fn (): string => I18n::t('Nur Administratoren dürfen Mitglieder anlegen.');
        $denyFormer = static fn (): string => I18n::t('Ehemalige verwaltet nur, wer das Recht dazu hat.');
        $denyRoles = static fn (): string => I18n::t('Nur Administratoren dürfen Rollen ändern.');
        $denyRights = static fn (): string => I18n::t('Dafür fehlen dir die Rechte.');
        $denyPolls = static fn (): string => I18n::t('An Umfragen darfst du nicht teilnehmen.');
        $denyRespond = static fn (): string => I18n::t('Bei Terminen zu- oder absagen darfst du nicht.');
        $denyBirthdays = static fn (): string => I18n::t('Geburtstage sind nur für Mitglieder.');
        $denyPersonal = static fn (): string => I18n::t('Persönliche Angaben anderer pflegt nur, wer das Recht dazu hat.');
        // Mitgliederliste: wer Punkte oder Strafen vergibt, Dienstgrade, Titel oder die Anwesenheit pflegt, Mitglieder anlegt oder Rollen vergibt
        // (Punkte bzw. offene Beträge nur mit dem jeweiligen Recht, siehe MemberService)
        $manage = Cap::memberList();
        $denySettings = static fn (): string => I18n::t('Nur Administratoren dürfen Einstellungen ändern.');

        return [
            // App und Anmeldung
            new Route('GET', '/config', $P, fn () => $this->config()),
            new Route('GET', '/auth/csrf', $L, fn () => ['token' => $a->authenticator->csrfToken(), 'expiresAt' => $a->authenticator->csrfExpiresAt()]),
            new Route('POST', '/auth/login', $P, function (Request $r) use ($a) {
                $username = is_string($r->input('username')) ? trim($r->input('username')) : '';
                $password = is_string($r->input('password')) ? $r->input('password') : '';
                try {
                    $user = $a->authenticator->login($username, $password, $r->input('remember') === null ? true : Input::bool($r->input('remember')), is_string($r->input('code')) ? $r->input('code') : '');
                } catch (ApiError $e) {
                    // Selbstregistrierung (Issue #314): Wer noch auf die Freigabe wartet, erfährt das hier (nur mit dem
                    // Passwort aus der Anfrage).
                    if ($e->errorCode === 'login_failed') {
                        throw $a->registrations()->loginHint($username, $password) ?? $e;
                    }
                    throw $e;
                }
                $a->activity()->record($user, 'login', 'login');
                return $this->config();
            }),
            // „Passwort vergessen“ per E-Mail (eigenständige Version mit eingerichtetem Mailversand)
            new Route('POST', '/auth/password-reset', $P, fn (Request $r) => $a->passwordResets()->request($r->input('username'), $r->client)),
            new Route('POST', '/auth/password-reset/confirm', $P, fn (Request $r) => $a->passwordResets()->confirm($r->input('token'), $r->input('password'))),
            new Route('POST', '/auth/logout', $L, function () use ($a) {
                $a->authenticator->logout();
                return ['logged_out' => true];
            }),

            // Eigene Daten
            // Punkte und offene Strafen einmal (me()); vom Dienstgrad nur die Bezeichnung, ohne die Buchungen für den
            // Fortschritt erneut zu lesen (der steht unter /me/rank).
            new Route('GET', '/me/data', $L, fn () => $this->personalData($this->user()->id)),
            new Route('GET', '/me', $L, fn () => $a->members()->me($this->user())
                + ($a->features()->enabled('ranks') && $this->user()->isMember() && $this->can(Cap::ViewOwnRank) ? ['rank' => $a->ranks()->current($this->user()->id)] : [])
                + ($a->features()->enabled('titles') && $this->user()->isMember() && $this->can(Cap::ViewOwnRank) ? ['titles' => $a->titles()->of($this->user()->id)] : []), token: true),
            // Dienstgrade (Issue #9): eigener Stand und Verlauf, die Liste mit Schwellen (mit Punkten)
            new Route('GET', '/me/rank', Cap::ViewOwnRank, fn () => $a->ranks()->status($this->user()->id)
                + ['ranks' => $a->ranks()->list(false), 'history' => $a->ranks()->history($this->user()->id)], 'ranks', $denyMember),
            // Aufnahme: eigener Stand als Anwärter (Regel und was fehlt), null für alle anderen; nie der Stand anderer
            new Route('GET', '/me/admission', $L, fn () => ['admission' => $a->features()->enabled('attendance') ? $a->admissions()->statusOf($this->user()->id) : null]),
            // Meine Ausrüstung (Issue #575): nur lesen, auch ohne Recht für das Inventar
            new Route('GET', '/me/equipment', $L, fn () => $a->inventory()->issues($this->user()->id), 'inventory'),
            // Für mich vorgemerkt: nur, was noch abzuholen ist, nur lesen
            new Route('GET', '/me/inventory-reservations', $L, fn () => $a->inventoryReservations()->list($this->user()->id, true), 'inventory'),
            new Route('GET', '/me/attendance', Cap::ViewOwnAttendance, fn () => $a->attendance()->mine($this->user()->id), 'attendance', $denyMember),
            new Route('GET', '/me/points', Cap::ViewOwnPoints, fn () => $a->scores()->pointsFor($this->user()->id), 'points', $denyMember),
            // Meins → Meine Passiven: die Passiven, die die Person betreut, mit allen Angaben (bewusst auch ohne view_personal,
            // nur lesen; Entscheidung vom 16.11.2026)
            new Route('GET', '/me/passive-members', Cap::Member, fn () => $a->passives()->mine($this->user()), 'passive', $denyMember),
            new Route('GET', '/me/penalties', Cap::ViewOwnPenalties, fn () => $a->scores()->penaltiesFor($this->user()->id), 'penalties', $denyMember),
            // Geburtstage (Issue #1): eigener mit Jahr und Schaltern
            new Route('GET', '/me/birthday', Cap::Member, fn () => ['birthday' => $a->birthdays()->of($this->user()->id)], 'birthdays', $denyBirthdays),
            new Route('PUT', '/me/birthday', Cap::Member, fn (Request $r) => ['birthday' => $a->birthdays()->saveOwn($this->user(), $r->body)], 'birthdays', $denyBirthdays),
            new Route('DELETE', '/me/birthday', Cap::Member, function () use ($a) {
                $a->birthdays()->remove($this->user()->id);
                return ['birthday' => null];
            }, 'birthdays', $denyBirthdays),
            // Eigene E-Mail-Adresse und Handynummer (Meins → Konto); eine neue E-Mail-Adresse nur mit dem aktuellen Passwort.
            new Route('GET', '/me/account', $L, fn () => $a->members()->ownAccount($this->user())),
            // Sprache am Konto (Plan „Mehrsprachigkeit“): gilt auf allen Geräten, für Mails und Push; null löscht die Wahl
            new Route('PUT', '/me/locale', $L, fn (Request $r) => ['locale' => $a->languages()->saveForUser($this->user(), $r->input('locale'))]),
            new Route('PATCH', '/me/account', $L, fn (Request $r) => $a->members()->updateOwnAccount($this->user(), $r->body)),
            // Eintrittsjahr mit der Anzeige auf der eigenen Seite in der Mitgliederliste
            new Route('GET', '/me/join-year', Cap::Member, fn () => ['join_year' => $a->joinYears()->of($this->user()->id)], null, $denyMember),
            new Route('PUT', '/me/join-year', Cap::Member, fn (Request $r) => ['join_year' => $a->joinYears()->saveOwn($this->user(), $r->body)], null, $denyMember),
            new Route('DELETE', '/me/join-year', Cap::Member, function () use ($a) {
                $a->joinYears()->remove($this->user()->id);
                return ['join_year' => null];
            }, null, $denyMember),
            // Persönliche Anordnung der Kacheln (Verwaltung, Einrichtungen, Untermenüs, Einstellungen): je Seite und Spaltenzahl;
            // die App bekommt alle mit /config (tile_layouts). Zurücksetzen löscht alle Spaltenzahlen der Seite.
            new Route('PUT', '/me/tiles', $L, fn (Request $r) => ['page' => $r->input('page'), 'layouts' => self::jsonObject($a->tileLayouts()->save($this->user()->id, $r->body))]),
            new Route('DELETE', '/me/tiles', $L, function (Request $r) use ($a) {
                $a->tileLayouts()->reset($this->user()->id, $r->query['page'] ?? null);
                return ['page' => $r->query['page'], 'layouts' => new \stdClass()];
            }),
            new Route('POST', '/me/password', $L, function (Request $r) use ($a) {
                $a->members()->changeOwnPassword($this->user(), $r->input('current_password'), $r->input('new_password'));
                // Ein neues Passwort beendet auch die Zugänge für KI-Assistenten (wie die anderen Sitzungen) und die Adresse des
                // Kalender-Abos.
                $a->accessTokens()->revokeAllFor($this->user()->id);
                $a->calendarFeed()->revokeAll($this->user()->id);
                $a->passwordResets()->forget($this->user()->id);
                return ['changed' => true];
            }),
            // Kalender-Abo (Issue #571): eigene Adresse ansehen und durch eine neue ersetzen (die alte gilt danach nicht mehr)
            new Route('GET', '/me/calendar-feed', $L, fn () => $a->calendarFeed()->mine($this->user())),
            new Route('POST', '/me/calendar-feed', $L, fn () => $a->calendarFeed()->renew($this->user())),
            // Angemeldete Geräte (eigenständige Version): eigene ansehen, eines oder alle anderen abmelden
            new Route('GET', '/me/devices', $L, fn () => ['devices' => $this->devices()->of($this->user()->id)]),
            new Route('DELETE', '/me/devices', $L, fn () => ['ended' => $this->devices()->endOthers($this->user()->id)]),
            new Route('DELETE', '/me/devices/{id}', $L, function (Request $r) {
                if (!$this->devices()->end($this->user()->id, $r->id())) {
                    throw ApiError::notFound(I18n::t('Dieses Gerät ist nicht mehr angemeldet.'));
                }
                return ['deleted' => true];
            }),
            // Zweiter Faktor (Admins, eigenständige Version): Stand, einrichten, mit dem ersten Code einschalten, ausschalten
            new Route('GET', '/me/second-factor', $L, fn () => $a->secondFactor()->status($this->user())),
            new Route('POST', '/me/second-factor', $L, fn (Request $r) => $a->secondFactor()->begin($this->user(), $r->input('current_password'))),
            new Route('POST', '/me/second-factor/confirm', $L, fn (Request $r) => $a->secondFactor()->confirm($this->user(), $r->input('code'))),
            new Route('POST', '/me/second-factor/disable', $L, function (Request $r) use ($a) {
                $a->secondFactor()->disable($this->user(), $r->input('current_password'), $r->input('code'));
                return ['enabled' => false];
            }),
            // Zugänge für KI-Assistenten (Plan „MCP-Server“): eigene ansehen und widerrufen
            new Route('GET', '/me/ai-access', $L, fn () => $this->aiAccess($this->user()->id)),
            new Route('DELETE', '/me/ai-access/{id}', $L, function (Request $r) use ($a) {
                $a->accessTokens()->revoke($r->id(), $this->user()->id);
                return ['deleted' => true];
            }),
            // MCP-Endpunkt für KI-Assistenten (Mcp\McpServer): nur mit Zugriffstoken; ohne → 401 mit WWW-Authenticate
            new Route('POST', self::MCP_PATH, $P, function (Request $r) use ($a) {
                if (!$a->accessTokens()->enabled()) {
                    throw ApiError::notFound(I18n::t('Unbekannte Adresse.'));
                }
                // Header Origin: keine Ablehnung fremder Seiten. Der Endpunkt gilt nur mit Zugriffstoken (nie mit Cookie), den
                // ein Browser nicht von selbst mitschickt, und KI-Assistenten können ihre eigene Herkunft mitschicken.
                if (!$a->tokenContext()->active()) {
                    $e = new ApiError(401, self::INVALID_TOKEN, I18n::t('Bitte mit einem Zugang für KI-Assistenten verbinden.'));
                    return new Response(Response::error($e)->data, 401, ['WWW-Authenticate' => $a->oauth()->challenge(false)]);
                }
                return $a->mcp()->handle($r);
            }, null, null, true),
            // Anmeldung per OAuth für KI-Assistenten (Domain\OAuthService): Metadaten (auch unter .well-known an der Adresse der
            // API, wo Programme danach suchen), Weiterleitung zur Zustimmung, Tokens, Registrierung; Zustimmen in der App
            new Route('GET', '/oauth/protected-resource', $P, fn () => $a->oauth()->protectedResource()),
            new Route('GET', '/.well-known/oauth-protected-resource', $P, fn () => $a->oauth()->protectedResource()),
            new Route('GET', '/.well-known/oauth-authorization-server', $P, fn () => $a->oauth()->serverMetadata()),
            new Route('GET', '/.well-known/openid-configuration', $P, fn () => $a->oauth()->serverMetadata()),
            new Route('GET', '/oauth/authorize', $P, fn (Request $r) => $a->oauth()->authorize($r->query)),
            new Route('POST', '/oauth/token', $P, fn (Request $r) => $a->oauth()->token($r->body)),
            new Route('POST', '/oauth/register', $P, fn (Request $r) => $a->oauth()->register($r->body, $r->client)),
            new Route('GET', '/oauth/requests/{key}', $L, fn (Request $r) => $a->oauth()->pending((string) $r->params['key'], $this->user())),
            new Route('POST', '/oauth/requests/{key}', $L, fn (Request $r) => $a->oauth()->decide((string) $r->params['key'], $this->user(), $r->input('approve'), $r->input('scope'), $r->input('areas'))),
            // Web Push (Issue #19): Konten über /me/push, Gäste über /push (Ändern und Löschen nur mit dem auth-Geheimnis).
            // Fehlermeldungen (Issue #64): auch ohne Anmeldung; Zeitfalle, Honeypot und Begrenzung im Dienst
            new Route('GET', '/reports/form', $P, fn () => $a->bugReports()->form($a->authContext->currentUser())),
            new Route('POST', '/reports', $P, fn (Request $r) => Response::created($a->bugReports()->submit($a->authContext->currentUser(), $r->body, $r->client))),
            // Eigene Meldungen mit Stand; Eingang der Admins: schließen mit Begründung oder an die Betreuer weiterleiten
            new Route('GET', '/reports/mine', $L, fn () => $a->bugReports()->mine($this->user())),
            new Route('GET', '/reports/review', Cap::ViewReports, fn () => $a->bugReports()->review()),
            new Route('GET', '/reports/review/{id}/screenshot', Cap::ViewReports, fn (Request $r) => $a->bugReports()->screenshotOf($r->id())),
            new Route('POST', '/reports/review/{id}/close', Cap::ReviewReports, fn (Request $r) => $a->bugReports()->close($this->user(), $r->id(), $r->input('reason'))),
            new Route('POST', '/reports/review/{id}/forward', Cap::ReviewReports, fn (Request $r) => $a->bugReports()->forward($this->user(), $r->id())),
            // Selbstregistrierung (Issue #314): Zugang beantragen (auch ohne Anmeldung; Zeitfalle, Honeypot und Begrenzung
            // im Dienst), E-Mail-Adresse bestätigen, Stand der Anfrage
            new Route('GET', '/registration/form', $P, fn () => $a->registrations()->form()),
            new Route('POST', '/registration', $P, fn (Request $r) => Response::created($a->registrations()->submit($a->authContext->currentUser(), $r->body, $r->client))),
            new Route('POST', '/registration/confirm', $P, fn (Request $r) => $a->registrations()->confirm($r->input('token'))),
            new Route('POST', '/registration/status', $P, fn (Request $r) => $a->registrations()->status($r->input('username'), $r->input('password'), $r->client)),
            new Route('POST', '/me/push/status', $L, fn (Request $r) => $this->pushStatus($r, $this->user())),
            new Route('POST', '/push/status', $P, fn (Request $r) => $this->pushStatus($r, null)),
            new Route('POST', '/me/push', $L, fn (Request $r) => PushService::formatSubscription($a->push()->subscribe(
                $this->user(), $r->input('endpoint'), $r->input('keys'), $r->input('types'), $r->input('details'), $r->client,
            ))),
            new Route('POST', '/push', $P, fn (Request $r) => PushService::formatSubscription($a->push()->subscribe(
                null, $r->input('endpoint'), $r->input('keys'), $r->input('types'), $r->input('details'), $r->client,
            ))),
            new Route('PUT', '/me/push', $L, fn (Request $r) => PushService::formatSubscription($a->push()->update($this->user(), $r->input('endpoint'), null, $r->input('types'), $r->input('details')))),
            new Route('PUT', '/push', $P, fn (Request $r) => PushService::formatSubscription($a->push()->update(null, $r->input('endpoint'), $r->input('auth'), $r->input('types'), null))),
            new Route('DELETE', '/me/push', $L, fn (Request $r) => ['deleted' => $a->push()->unsubscribe($this->user(), $r->input('endpoint'), null, $r->input('logout') === true)]),
            new Route('DELETE', '/push', $P, fn (Request $r) => ['deleted' => $a->push()->unsubscribe(null, $r->input('endpoint'), $r->input('auth'))]),
            new Route('POST', '/me/push/test', $L, function (Request $r) use ($a) {
                $a->push()->sendTest($a->push()->own($this->user(), $r->input('endpoint'), null));
                return ['sent' => true];
            }),
            new Route('POST', '/push/test', $P, function (Request $r) use ($a) {
                $a->push()->sendTest($a->push()->own(null, $r->input('endpoint'), $r->input('auth')));
                return ['sent' => true];
            }),
            // Mit Zu- und Absagen je Termin (responses, EventResponseService); Namen dazu nur mit view_responses.
            // Terminart (kind) vor den Rückmeldungen: annotate() der Rückmeldungen entfernt die stabile Kennung.
            // Anhänge aus Google (attachments) mit Adresse über die App (EventAttachmentService).
            new Route('GET', '/calendar', Cap::Calendar, fn () => $a->eventAttachments()->annotate($a->eventResponses()->annotate($a->authContext->currentUser(), $a->eventKinds()->annotate($a->authContext->currentUser(), $a->calendar()->upcoming()))), 'calendar', $denyCalendar),
            new Route('PUT', '/calendar/{key}/kind', Cap::ManageCalendar, fn (Request $r) => $a->eventKinds()->set($this->user(), (string) $r->params['key'], $r->input('kinds') ?? $r->input('kind')), 'calendar', $denyRights),
            new Route('PUT', '/calendar/{key}/response', Cap::RespondCalendar, fn (Request $r) => $a->eventResponses()->respond($this->user(), (string) $r->params['key'], $r->input('status'), $r->input('note'), $r->input('decided_at'), $r->input('guests')), 'calendar', $denyRespond),
            // Begleitung und Plätze je Termin (Issue #573), wer Termine pflegt, bei jeder Quelle des Kalenders
            new Route('PUT', '/calendar/{key}/places', Cap::ManageCalendar, fn (Request $r) => $a->eventResponses()->setPlaces($this->user(), (string) $r->params['key'], $r->input('guests'), $r->input('capacity')), 'calendar', $denyRights),
            new Route('DELETE', '/calendar/{key}/response', Cap::RespondCalendar, fn (Request $r) => $a->eventResponses()->withdraw($this->user(), (string) $r->params['key'], $r->input('decided_at')), 'calendar', $denyRespond),
            new Route('PUT', '/calendar/{key}/responses/{id}', Cap::ManageAttendance, fn (Request $r) => $a->eventResponses()->respondFor($this->user(), (string) $r->params['key'], $r->id(), $r->input('status')), 'calendar', $denyRights),
            new Route('GET', '/calendar/{key}/responses', Cap::ViewResponses, fn (Request $r) => $a->eventResponses()->overview($this->user(), (string) $r->params['key']), 'calendar', $denyRights),
            // Interner Kalender in der App (Quelle „app“): Termine pflegen mit manage_calendar, getrennt von den öffentlichen.
            // Benachrichtigungen wie bei jeder Quelle über PushTriggers::checkCalendar, nach dem Speichern sofort angestoßen.
            // Zum Bearbeiten: deutsch, dazu die Fassungen je Sprache (translations)
            new Route('GET', '/calendar/entries', Cap::ManageCalendar, fn () => $a->eventAttachments()->withFiles($a->calendar()->requireInApp()->upcoming(200, true), true), 'calendar', $denyRights),
            new Route('POST', '/calendar/entries', Cap::ManageCalendar, function (Request $r) use ($a) {
                $entries = $a->calendar()->requireInApp();
                // Dateien (attachments) und Dokumente (documents) vor dem Speichern prüfen, danach übernehmen (EventAttachmentService)
                $files = $a->eventAttachments()->prepare($this->user(), $r->body, true);
                $event = $a->eventAttachments()->save($files, $this->user(), $entries->create(EventService::input($r->body), $this->user()->id), true);
                $this->notify(static fn () => $a->pushTriggers()->checkCalendar());
                return Response::created($event);
            }, 'calendar', $denyRights),
            new Route('PATCH', '/calendar/entries/{id}', Cap::ManageCalendar, function (Request $r) use ($a) {
                $entries = $a->calendar()->requireInApp();
                if ($entries->get($r->id()) === null) {
                    throw ApiError::notFound(I18n::t('Termin nicht gefunden.'));
                }
                $files = $a->eventAttachments()->prepare($this->user(), $r->body, true, $r->id());
                $event = $a->eventAttachments()->save($files, $this->user(), $entries->update($r->id(), EventService::input($r->body), $this->user()->id), true);
                $this->notify(static fn () => $a->pushTriggers()->checkCalendar());
                return $event;
            }, 'calendar', $denyRights),
            new Route('DELETE', '/calendar/entries/{id}', Cap::ManageCalendar, function (Request $r) use ($a) {
                $a->calendar()->requireInApp()->delete($r->id());
                $a->eventAttachments()->deleteFiles($r->id(), true);
                $this->notify(static fn () => $a->pushTriggers()->checkCalendar());
                return ['deleted' => true];
            }, 'calendar', $denyRights),

            // Öffentliche Termine
            // source=1 (nur manage_events): deutsch samt Fassungen je Sprache zum Bearbeiten
            // Mit den Dateien (files) und verknüpften Dokumenten (documents) je Termin, die jeder sieht, der den Termin sieht
            new Route('GET', '/events', Cap::ViewEvents, fn (Request $r) => $a->eventAttachments()->withFiles($a->events()->upcoming(200, $r->queryFlag('source') && ($a->authContext->currentUser()?->can(Cap::ManageEvents) ?? false)), false), 'events', $denyView),
            new Route('POST', '/events', Cap::ManageEvents, function (Request $r) use ($a) {
                $files = $a->eventAttachments()->prepare($this->user(), $r->body, false);
                $event = $a->eventAttachments()->save($files, $this->user(), $a->events()->create(EventService::input($r->body), $this->user()->id), false);
                $this->notify(static fn () => $a->pushTriggers()->publicEventSaved($event));
                return Response::created($event);
            }, 'events', $denyEvents),
            new Route('PATCH', '/events/{id}', Cap::ManageEvents, function (Request $r) use ($a) {
                $before = $a->events()->get($r->id(), true) ?? throw ApiError::notFound(I18n::t('Termin nicht gefunden.'));
                $files = $a->eventAttachments()->prepare($this->user(), $r->body, false, $r->id());
                $event = $a->eventAttachments()->save($files, $this->user(), $a->events()->update($r->id(), EventService::input($r->body), $this->user()->id), false);
                $this->notify(static fn () => $a->pushTriggers()->publicEventSaved($event, $before));
                return $event;
            }, 'events', $denyEvents),
            new Route('DELETE', '/events/{id}', Cap::ManageEvents, function (Request $r) use ($a) {
                $a->events()->delete($r->id());
                $a->eventAttachments()->deleteFiles($r->id(), false);
                return ['deleted' => true];
            }, 'events', $denyEvents),

            // Galerie
            // Öffentliche Alben mit view_gallery, interne Bilder mit view_gallery_internal (dann auch die öffentlichen Alben).
            new Route('GET', '/gallery', [Cap::ViewGallery, Cap::ViewGalleryInternal], fn () => ['years' => $a->gallery()->overview($this->can(Cap::ViewGalleryInternal))], 'gallery', $denyView),
            new Route('GET', '/gallery/{id}', [Cap::ViewGallery, Cap::ViewGalleryInternal], fn (Request $r) => $a->gallery()->album($r->id(), $this->can(Cap::ViewGalleryInternal))
                ?? throw ApiError::notFound(I18n::t('Album nicht gefunden.')), 'gallery', $denyView),
            // Einreichungen (Issue #286): einreichen und eigene sehen mit submit_gallery, sehen mit view_submissions, prüfen mit review_gallery
            new Route('GET', '/gallery/submissions', Cap::SubmitGallery, fn () => $a->gallerySubmissions()->own($this->user()), 'gallery'),
            new Route('POST', '/gallery/submissions', Cap::SubmitGallery, fn (Request $r) => Response::created($a->gallerySubmissions()->submit($this->user(), $r->input('album_id'), $r->input('file'), $r->input('consent'))), 'gallery'),
            new Route('DELETE', '/gallery/submissions/{id}', Cap::SubmitGallery, function (Request $r) use ($a) {
                $a->gallerySubmissions()->withdraw($this->user(), $r->id());
                return ['deleted' => true];
            }, 'gallery'),
            // Videos in Stücken hochladen (Issue #350): ins Album (manage_gallery) oder als Einreichung (submit_gallery)
            new Route('POST', '/gallery/video-uploads', [Cap::ManageSettings, Cap::ManageGallery, Cap::SubmitGallery], fn (Request $r) => Response::created(
                $a->videoUploads()->start($this->user(), $r->body, $this->can(Cap::ManageSettings) || $this->can(Cap::ManageGallery), $this->can(Cap::SubmitGallery)),
            ), 'gallery'),
            new Route('POST', '/gallery/video-uploads/chunk', [Cap::ManageSettings, Cap::ManageGallery, Cap::SubmitGallery], fn (Request $r) => $a->videoUploads()->chunk($this->user(), $r->input('upload'), $r->input('offset'), $r->input('data')), 'gallery'),
            new Route('POST', '/gallery/video-uploads/finish', [Cap::ManageSettings, Cap::ManageGallery, Cap::SubmitGallery], fn (Request $r) => Response::created($a->videoUploads()->finish($this->user(), $r->body)), 'gallery'),
            new Route('POST', '/gallery/video-uploads/cancel', [Cap::ManageSettings, Cap::ManageGallery, Cap::SubmitGallery], function (Request $r) use ($a) {
                $a->videoUploads()->cancel($this->user(), $r->input('upload'));
                return ['cancelled' => true];
            }, 'gallery'),
            // Hochgeladene Bilder und Videos nachträglich intern oder öffentlich stellen (Alben, Prüfen, Großansicht)
            new Route('PATCH', '/gallery/photos/{id}', [Cap::ManageSettings, Cap::ManageGallery, Cap::ReviewGallery], fn (Request $r) => $a->galleryUploads()->setIntern($r->id(), $r->input('intern')), 'gallery'),
            // Hochgeladene Bilder und Videos verschieben oder löschen, mehrere auf einmal (manage_gallery)
            new Route('GET', '/gallery/albums', [Cap::ManageSettings, Cap::ManageGallery], fn () => ['albums' => array_map(
                static fn (array $al): array => ['id' => $al['id'], 'title' => $al['title'], 'year' => $al['year'], 'source' => $al['source']],
                $a->galleryUploads()->albums(),
            )], 'gallery'),
            // Titelbild eines Albums für die Übersicht wählen (null: automatisch)
            new Route('PUT', '/gallery/albums/{id}/cover', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->setCover($r->id(), $r->input('photo_id')), 'gallery'),
            new Route('POST', '/gallery/photos/move', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->movePhotos($r->input('ids'), $r->input('album_id')), 'gallery'),
            new Route('POST', '/gallery/photos/delete', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->deletePhotos($r->input('ids'), $this->user()), 'gallery'),
            new Route('GET', '/gallery/review', Cap::ViewSubmissions, fn () => $a->gallerySubmissions()->review(), 'gallery'),
            new Route('POST', '/gallery/review/{id}/approve', Cap::ReviewGallery, fn (Request $r) => $a->gallerySubmissions()->approve($this->user(), $r->id(), Input::bool($r->input('intern'))), 'gallery'),
            new Route('POST', '/gallery/review/{id}/reject', Cap::ReviewGallery, fn (Request $r) => $a->gallerySubmissions()->reject($this->user(), $r->id(), $r->input('reason')), 'gallery'),
            new Route('POST', '/gallery/review/{id}/remove', Cap::ReviewGallery, function (Request $r) use ($a) {
                $a->gallerySubmissions()->remove($this->user(), $r->id(), $r->input('reason'));
                return ['removed' => true];
            }, 'gallery'),

            // Neuigkeiten aus der eingestellten Quelle (NewsService); mit der Quelle „app“ schreibt manage_news sie in der App.
            new Route('GET', '/news', Cap::ViewNews, function (Request $r) use ($a) {
                $page = max(1, (int) ($r->query['page'] ?? 1));
                $result = $a->newsService()->page($page, self::NEWS_PER_PAGE);
                return new Response($result['items'], 200, ['X-Total-Pages' => (string) $result['totalPages']]);
            }, 'news', $denyView),
            new Route('GET', '/news/{key}', Cap::ViewNews, fn (Request $r) => $a->newsService()->item((string) $r->params['key'], $a->authContext->currentUser(), $r->queryFlag('source')), 'news', $denyView),
            new Route('POST', '/news', Cap::ManageNews, function (Request $r) use ($a) {
                $item = $a->newsService()->create((array) $r->body, $this->user());
                $this->notify(static fn () => $a->pushTriggers()->checkNews());
                return Response::created($item);
            }, 'news', $denyRights),
            new Route('PATCH', '/news/{id}', Cap::ManageNews, fn (Request $r) => $a->newsService()->update($r->id(), (array) $r->body, $this->user()), 'news', $denyRights),
            new Route('DELETE', '/news/{id}', Cap::ManageNews, function (Request $r) use ($a) {
                $a->newsService()->delete($r->id());
                return ['deleted' => true];
            }, 'news', $denyRights),

            // Punktekatalog
            new Route('GET', '/catalog', [Cap::ViewCatalog, Cap::ManagePoints], fn (Request $r) => $a->scores()->catalog($r->queryFlag('all') && $this->can(Cap::ManagePoints)), 'points', $denyView),
            new Route('POST', '/catalog', Cap::ManagePoints, fn (Request $r) => Response::created($a->scores()->createCatalogItem($r->body)), 'points', $denyManage),
            new Route('PUT', '/catalog/order', Cap::ManagePoints, fn (Request $r) => $a->scores()->reorderCatalog($r->input('ids')), 'points', $denyManage),
            new Route('PATCH', '/catalog/{id}', Cap::ManagePoints, fn (Request $r) => $a->scores()->updateCatalogItem($r->id(), $r->body), 'points', $denyManage),

            // Dienstgrade: Liste für Mitglieder, Pflege, Befördern und Degradieren, Beförderungsübersicht
            new Route('GET', '/ranks', [Cap::ViewRanks, Cap::ManageRanks], fn (Request $r) => $a->ranks()->list($r->queryFlag('all') && $this->can(Cap::ManageRanks)), 'ranks', $denyView),
            new Route('POST', '/ranks', Cap::ManageRanks, fn (Request $r) => Response::created($a->ranks()->create($r->body)), 'ranks', $denyRights),
            new Route('PUT', '/ranks/order', Cap::ManageRanks, fn (Request $r) => $a->ranks()->reorder($r->input('ids')), 'ranks', $denyRights),
            new Route('PATCH', '/ranks/{id}', Cap::ManageRanks, fn (Request $r) => $a->ranks()->update($r->id(), $r->body), 'ranks', $denyRights),
            new Route('DELETE', '/ranks/{id}', Cap::ManageRanks, function (Request $r) use ($a) {
                $a->ranks()->delete($r->id());
                return ['deleted' => true];
            }, 'ranks', $denyRights),
            // Abzeichen (Issue #17): Datei Base64 im JSON, bei SVG optional eine PNG-Fassung (png) für Benachrichtigungen
            new Route('POST', '/ranks/{id}/badge', Cap::ManageRanks, fn (Request $r) => $a->ranks()->uploadBadge($r->id(), $r->input('file'), $r->input('png')), 'ranks', $denyRights),
            new Route('DELETE', '/ranks/{id}/badge', Cap::ManageRanks, fn (Request $r) => $a->ranks()->removeBadge($r->id()), 'ranks', $denyRights),
            new Route('PUT', '/members/{id}/rank', Cap::ManageRanks, fn (Request $r) => $a->ranks()->change($this->user(), $r->id(), $r->input('rank_id'), $r->input('reason'), $r->input('date')), 'ranks', $denyRights),
            new Route('PATCH', '/members/{id}/rank-history/{key}', Cap::ManageRanks, fn (Request $r) => $a->ranks()->changeDate($r->id(), (int) $r->params['key'], $r->input('date')), 'ranks', $denyRights),
            new Route('PUT', '/members/{id}/rank-history/{key}/rank', Cap::ManageRanks, fn (Request $r) => $a->ranks()->changeEntryRank($r->id(), (int) $r->params['key'], $r->input('rank_id')), 'ranks', $denyRights),
            new Route('DELETE', '/members/{id}/rank-history/{key}', Cap::ManageRanks, fn (Request $r) => $a->ranks()->deleteHistoryEntry($r->id(), (int) $r->params['key']), 'ranks', $denyRights),
            new Route('GET', '/promotions', Cap::ViewPromotions, fn () => $a->ranks()->promotions(), 'ranks', $denyRights),

            // Titel (Issue #22): Pflege der Liste und Zuweisung
            new Route('GET', '/titles', Cap::ViewTitles, fn () => $a->titles()->list(), 'titles', $denyRights),
            new Route('POST', '/titles', Cap::ManageTitles, fn (Request $r) => Response::created($a->titles()->create($r->body)), 'titles', $denyRights),
            new Route('PUT', '/titles/order', Cap::ManageTitles, fn (Request $r) => $a->titles()->reorder($r->input('ids')), 'titles', $denyRights),
            new Route('PATCH', '/titles/{id}', Cap::ManageTitles, fn (Request $r) => $a->titles()->update($r->id(), $r->body), 'titles', $denyRights),
            new Route('DELETE', '/titles/{id}', Cap::ManageTitles, function (Request $r) use ($a) {
                $a->titles()->delete($r->id());
                return ['deleted' => true];
            }, 'titles', $denyRights),
            new Route('PUT', '/members/{id}/titles', Cap::ManageTitles, fn (Request $r) => ['titles' => $a->titles()->assign($r->id(), $r->input('title_ids'))], 'titles', $denyRights),

            // Ämter (Issue #112): Zeitstrahl öffentlich, Pflege mit manage_offices
            new Route('GET', '/offices', Cap::ViewOffices, fn () => $a->offices()->overview($a->authContext->currentUser()), 'offices', $denyView),
            new Route('POST', '/office-groups', Cap::ManageOffices, fn (Request $r) => Response::created($a->offices()->createGroup($r->body)), 'offices', $denyRights),
            new Route('PUT', '/office-groups/order', Cap::ManageOffices, fn (Request $r) => $a->offices()->reorderGroups($r->input('ids')), 'offices', $denyRights),
            new Route('PATCH', '/office-groups/{id}', Cap::ManageOffices, fn (Request $r) => $a->offices()->updateGroup($r->id(), $r->body), 'offices', $denyRights),
            // Gemeinsame Amtszeiten einer Gruppe (Issue #282)
            new Route('POST', '/office-groups/{id}/terms', Cap::ManageOffices, fn (Request $r) => Response::created($a->offices()->createGroupTerm($r->id(), $r->body, $this->user())), 'offices', $denyRights),
            new Route('PATCH', '/office-group-terms/{id}', Cap::ManageOffices, fn (Request $r) => $a->offices()->updateGroupTerm($r->id(), $r->body, $this->user()), 'offices', $denyRights),
            new Route('DELETE', '/office-group-terms/{id}', Cap::ManageOffices, function (Request $r) use ($a) {
                $a->offices()->deleteGroupTerm($r->id());
                return ['deleted' => true];
            }, 'offices', $denyRights),
            new Route('DELETE', '/office-groups/{id}', Cap::ManageOffices, function (Request $r) use ($a) {
                $a->offices()->deleteGroup($r->id());
                return ['deleted' => true];
            }, 'offices', $denyRights),
            new Route('POST', '/offices', Cap::ManageOffices, fn (Request $r) => Response::created($a->offices()->createOffice($r->body)), 'offices', $denyRights),
            new Route('PUT', '/offices/order', Cap::ManageOffices, fn (Request $r) => $a->offices()->reorderOffices($r->input('ids')), 'offices', $denyRights),
            // Import (Ersterfassung): ohne apply nur die Vorschau
            // Freie Namen in Amtszeiten mit Konten verknüpfen: Vorschläge (tolerant bei Namen) und Verknüpfen eines Namens
            new Route('GET', '/offices/link-suggestions', Cap::ManageOffices, fn () => $a->offices()->linkSuggestions(), 'offices', $denyRights),
            new Route('POST', '/offices/link', Cap::ManageOffices, fn (Request $r) => $a->offices()->linkName($r->input('name'), $r->input('user_id')), 'offices', $denyRights),
            new Route('POST', '/offices/import', Cap::ManageOffices, fn (Request $r) => $a->offices()->import(
                $r->input('csv'),
                $r->input('link') === null ? true : Input::bool($r->input('link')),
                Input::bool($r->input('apply')),
            ), 'offices', $denyRights),
            new Route('PATCH', '/offices/{id}', Cap::ManageOffices, fn (Request $r) => $a->offices()->updateOffice($r->id(), $r->body), 'offices', $denyRights),
            new Route('DELETE', '/offices/{id}', Cap::ManageOffices, function (Request $r) use ($a) {
                $a->offices()->deleteOffice($r->id());
                return ['deleted' => true];
            }, 'offices', $denyRights),
            new Route('GET', '/offices/{id}/title-preview', Cap::ManageOffices, fn (Request $r) => $a->offices()->linkPreview($r->id(), $r->query['title_id'] ?? null), 'offices', $denyRights),
            new Route('POST', '/offices/{id}/terms', Cap::ManageOffices, fn (Request $r) => Response::created($a->offices()->createTerm($r->id(), $r->body, $this->user())), 'offices', $denyRights),
            new Route('PATCH', '/office-terms/{id}', Cap::ManageOffices, fn (Request $r) => $a->offices()->updateTerm($r->id(), $r->body, $this->user()), 'offices', $denyRights),
            new Route('DELETE', '/office-terms/{id}', Cap::ManageOffices, function (Request $r) use ($a) {
                $a->offices()->deleteTerm($r->id());
                return ['deleted' => true];
            }, 'offices', $denyRights),

            // Sponsoren (Issue #279): öffentlich mit view_sponsors (anfangs auch Gast), Pflege mit manage_sponsors;
            // Logo als Datei Base64 im JSON
            // Eigene Seiten (Issue #287): lesen nach audience (public für alle, members für Mitglieder), pflegen mit manage_pages
            new Route('GET', '/pages', $P, fn () => ['pages' => $a->pages()->list($a->authContext->currentUser())], 'pages'),
            new Route('GET', '/pages/{id}', $P, fn (Request $r) => $a->pages()->get($r->id(), $a->authContext->currentUser(), $r->queryFlag('source')), 'pages'),
            new Route('POST', '/pages', Cap::ManagePages, fn (Request $r) => Response::created($a->pages()->create((array) $r->body, $this->user())), 'pages', $denyRights),
            new Route('PUT', '/pages/order', Cap::ManagePages, fn (Request $r) => ['pages' => $a->pages()->reorder($r->input('ids'), $this->user())], 'pages', $denyRights),
            new Route('PATCH', '/pages/{id}', Cap::ManagePages, fn (Request $r) => $a->pages()->update($r->id(), (array) $r->body, $this->user()), 'pages', $denyRights),
            new Route('DELETE', '/pages/{id}', Cap::ManagePages, function (Request $r) use ($a) {
                $a->pages()->delete($r->id());
                return ['deleted' => true];
            }, 'pages', $denyRights),
            // Webseite (Issue #273): Startseite und Einstiegsdatei, pflegen mit manage_website
            new Route('GET', '/admin/website', Cap::ManageWebsite, fn () => $a->website()->describe(), 'website', $denyRights),
            new Route('PATCH', '/admin/website', Cap::ManageWebsite, fn (Request $r) => $a->website()->update((array) $r->body), 'website', $denyRights),
            new Route('POST', '/admin/website/entry', Cap::ManageWebsite, fn () => $a->website()->installEntry(), 'website', $denyRights),
            new Route('GET', '/sponsors', [Cap::ViewSponsors, Cap::ManageSponsors], fn () => $a->sponsors()->list(), 'sponsors', $denyView),
            new Route('POST', '/sponsors', Cap::ManageSponsors, fn (Request $r) => Response::created($a->sponsors()->create($r->body)), 'sponsors', $denyRights),
            new Route('PUT', '/sponsors/order', Cap::ManageSponsors, fn (Request $r) => $a->sponsors()->reorder($r->input('ids')), 'sponsors', $denyRights),
            new Route('PATCH', '/sponsors/{id}', Cap::ManageSponsors, fn (Request $r) => $a->sponsors()->update($r->id(), $r->body), 'sponsors', $denyRights),
            new Route('DELETE', '/sponsors/{id}', Cap::ManageSponsors, function (Request $r) use ($a) {
                $a->sponsors()->delete($r->id());
                return ['deleted' => true];
            }, 'sponsors', $denyRights),
            new Route('POST', '/sponsors/{id}/logo', Cap::ManageSponsors, fn (Request $r) => $a->sponsors()->uploadLogo($r->id(), $r->input('file')), 'sponsors', $denyRights),
            new Route('DELETE', '/sponsors/{id}/logo', Cap::ManageSponsors, fn (Request $r) => $a->sponsors()->removeLogo($r->id()), 'sponsors', $denyRights),

            // Kompanien (Issue #280): öffentlich mit view_companies (anfangs auch Gast), Pflege und Zuordnung mit
            // manage_companies; Mitglieder einer Kompanie nur, soweit die Mitgliederliste sichtbar ist
            new Route('GET', '/companies', [Cap::ViewCompanies, Cap::ViewCompanyMembers, Cap::ManageCompanies], fn () => $this->companies(), 'companies', $denyView),
            new Route('POST', '/companies', Cap::ManageCompanies, fn (Request $r) => Response::created($a->companies()->create($r->body, $this->user())), 'companies', $denyRights),
            new Route('PUT', '/companies/order', Cap::ManageCompanies, fn (Request $r) => $a->companies()->reorder($r->input('ids'), $this->user()), 'companies', $denyRights),
            new Route('PATCH', '/companies/{id}', Cap::ManageCompanies, fn (Request $r) => $a->companies()->update($r->id(), $r->body, $this->user()), 'companies', $denyRights),
            new Route('DELETE', '/companies/{id}', Cap::ManageCompanies, function (Request $r) use ($a) {
                $a->companies()->delete($r->id());
                return ['deleted' => true];
            }, 'companies', $denyRights),
            new Route('POST', '/companies/{id}/logo', Cap::ManageCompanies, fn (Request $r) => $a->companies()->uploadLogo($r->id(), $r->input('file'), $this->user()), 'companies', $denyRights),
            new Route('DELETE', '/companies/{id}/logo', Cap::ManageCompanies, fn (Request $r) => $a->companies()->removeLogo($r->id(), $this->user()), 'companies', $denyRights),
            new Route('PUT', '/companies/{id}/members', Cap::ManageCompanies, fn (Request $r) => $a->companies()->assignMembers($r->id(), $r->input('user_ids'), $this->user()), 'companies', $denyRights),
            new Route('PUT', '/members/{id}/companies', Cap::ManageCompanies, fn (Request $r) => ['companies' => $a->companies()->assignToUser($r->id(), $r->input('company_ids'))], 'companies', $denyRights),

            // Listen (Issue #121): nur mit manage_lists; Werte der Mitglieder nur, soweit die Person sie ohnehin sieht
            new Route('GET', '/lists', Cap::ViewLists, fn () => $a->lists()->overview(), 'lists', $denyRights),
            new Route('POST', '/lists', Cap::ManageLists, fn (Request $r) => Response::created($a->lists()->create($this->user(), $r->body)), 'lists', $denyRights),
            new Route('GET', '/lists/{id}', Cap::ViewLists, fn (Request $r) => $a->lists()->detail($this->user(), $r->id()), 'lists', $denyRights),
            new Route('PUT', '/lists/{id}', Cap::ManageLists, fn (Request $r) => $a->lists()->save($this->user(), $r->id(), $r->body), 'lists', $denyRights),
            new Route('DELETE', '/lists/{id}', Cap::ManageLists, function (Request $r) use ($a) {
                $a->lists()->delete($r->id());
                return ['deleted' => true];
            }, 'lists', $denyRights),
            new Route('POST', '/lists/{id}/copy', Cap::ManageLists, fn (Request $r) => Response::created($a->lists()->copy($this->user(), $r->id())), 'lists', $denyRights),
            // „Mitglieder aktualisieren“: ohne apply nur die Übersicht, was sich ändert
            // Listen zum Ausfüllen (Issue #572): angemeldet; wer welche Liste sieht und welche Zeile ändern darf, prüft ListService
            new Route('GET', '/fill-lists', $L, fn () => $a->lists()->fillOverview($this->user()), 'lists'),
            new Route('GET', '/fill-lists/{id}', $L, fn (Request $r) => $a->lists()->fillDetail($this->user(), $r->id()), 'lists'),
            new Route('PUT', '/lists/{id}/cells', $L, fn (Request $r) => $a->lists()->setCell($this->user(), $r->id(), $r->input('row'), $r->input('column'), $r->input('value'), Input::bool($r->input('claim'))), 'lists'),
            new Route('POST', '/lists/{id}/sync-members', Cap::ManageLists, fn (Request $r) => $a->lists()->syncMembers($this->user(), $r->id(), Input::bool($r->input('apply'))), 'lists', $denyRights),

            // Arbeitsdienste: ansehen, melden, austragen und absagen für Mitglieder (was jemand sieht, entscheidet
            // WorkDutyService nach view_work_duties); pflegen mit manage_work_duties
            new Route('GET', '/work-duties', Cap::Member, fn () => $a->workDuties()->upcoming($this->user()), 'work_duties'),
            new Route('GET', '/work-duties/manage', Cap::ViewWorkDuties, fn () => $a->workDuties()->overview($this->user()), 'work_duties', $denyRights),
            new Route('GET', '/work-duties/events', Cap::ManageWorkDuties, fn () => $a->workDuties()->events(), 'work_duties', $denyRights),
            new Route('GET', '/work-duties/{id}', Cap::Member, fn (Request $r) => $a->workDuties()->detail($this->user(), $r->id()), 'work_duties'),
            new Route('POST', '/work-duties', Cap::ManageWorkDuties, fn (Request $r) => Response::created($a->workDuties()->create($this->user(), $r->body)), 'work_duties', $denyRights),
            new Route('PATCH', '/work-duties/{id}', Cap::ManageWorkDuties, fn (Request $r) => $a->workDuties()->update($this->user(), $r->id(), $r->body), 'work_duties', $denyRights),
            new Route('DELETE', '/work-duties/{id}', Cap::ManageWorkDuties, function (Request $r) use ($a) {
                $a->workDuties()->delete($this->user(), $r->id());
                return ['deleted' => true];
            }, 'work_duties', $denyRights),
            new Route('PUT', '/work-duties/{id}/people', Cap::ManageWorkDuties, fn (Request $r) => $a->workDuties()->setPeople($this->user(), $r->id(), $r->input('user_ids')), 'work_duties', $denyRights),
            new Route('PUT', '/work-duties/{id}/status', Cap::ManageWorkDuties, fn (Request $r) => $a->workDuties()->setStatus($this->user(), $r->id(), $r->input('user_id'), $r->input('status')), 'work_duties', $denyRights),
            new Route('POST', '/work-duties/{id}/signup', Cap::Member, fn (Request $r) => $a->workDuties()->signup($this->user(), $r->id()), 'work_duties'),
            new Route('DELETE', '/work-duties/{id}/signup', Cap::Member, fn (Request $r) => $a->workDuties()->withdraw($this->user(), $r->id()), 'work_duties'),
            new Route('PUT', '/work-duties/{id}/cancel', Cap::Member, fn (Request $r) => $a->workDuties()->cancel($this->user(), $r->id(), $r->input('note')), 'work_duties'),
            new Route('DELETE', '/work-duties/{id}/cancel', Cap::Member, fn (Request $r) => $a->workDuties()->uncancel($this->user(), $r->id()), 'work_duties'),
            // Punkte bzw. Strafen aus dem Dienst buchen: Recht und Bereich wie beim Buchen sonst; WorkDutyService::book prüft
            // dazu den Bereich Arbeitsdienste und view_work_duties
            new Route('POST', '/work-duties/{id}/points', Cap::ManagePoints, fn (Request $r) => $a->workDuties()->book($this->user(), $r->id(), 'points'), 'points', $denyManage),
            new Route('POST', '/work-duties/{id}/penalties', Cap::ManagePenalties, fn (Request $r) => $a->workDuties()->book($this->user(), $r->id(), 'penalties'), 'penalties', $denyManage),

            // Dokumente (Issue #2): sichtbare für Mitglieder, Pflege mit manage_documents; Dateien Base64 im JSON
            new Route('GET', '/documents', [Cap::ViewDocuments, Cap::ViewRestrictedDocuments], fn (Request $r) => $a->documents()->list($a->viewer(), $r->queryFlag('source')), 'documents', $denyView),
            // Text der Dateien für die Suche im Browser (docSearch.ts), nur sichtbare Dokumente
            new Route('GET', '/documents/texts', [Cap::ViewDocuments, Cap::ViewRestrictedDocuments], fn () => $a->documents()->texts($a->viewer()), 'documents', $denyView),
            new Route('POST', '/documents', Cap::ManageDocuments, fn (Request $r) => Response::created($a->documents()->create($r->body, $this->user()->id)), 'documents', $denyRights),
            new Route('PATCH', '/documents/{id}', Cap::ManageDocuments, fn (Request $r) => $a->documents()->update($r->id(), $r->body, $this->user()->id), 'documents', $denyRights),
            new Route('POST', '/documents/{id}/file', Cap::ManageDocuments, fn (Request $r) => $a->documents()->replaceFile($r->id(), $r->input('file'), $this->user()->id, $r->input('text')), 'documents', $denyRights),
            new Route('PUT', '/documents/{id}/text', Cap::ManageDocuments, fn (Request $r) => $a->documents()->setText($r->id(), $r->input('text'), $r->input('version')), 'documents', $denyRights),
            new Route('DELETE', '/documents/{id}', Cap::ManageDocuments, function (Request $r) use ($a) {
                $a->documents()->delete($r->id());
                return ['deleted' => true];
            }, 'documents', $denyRights),
            new Route('POST', '/document-categories', Cap::ManageDocuments, fn (Request $r) => Response::created($a->documents()->createCategory($r->input('title'), $r->input('translations'), $this->user()->id)), 'documents', $denyRights),
            new Route('PUT', '/document-categories/order', Cap::ManageDocuments, fn (Request $r) => $a->documents()->reorderCategories($r->input('ids')), 'documents', $denyRights),
            new Route('PATCH', '/document-categories/{id}', Cap::ManageDocuments, fn (Request $r) => $a->documents()->renameCategory($r->id(), $r->input('title'), $r->input('translations'), $this->user()->id), 'documents', $denyRights),
            new Route('DELETE', '/document-categories/{id}', Cap::ManageDocuments, function (Request $r) use ($a) {
                $a->documents()->deleteCategory($r->id());
                return ['deleted' => true];
            }, 'documents', $denyRights),

            // Schwarzes Brett (Issue #5): öffentliche Nachrichten lesen alle (auch ohne Anmeldung), interne view_board,
            // die für Kompanien oder Personen nur diese (BoardService::canRead), alle und den Verlauf view_board_history; post_board
            // schreibt, ändert und löscht; nur beim Schreiben
            // eine Benachrichtigung
            new Route('GET', '/board', $P, fn () => $a->board()->list($a->viewer()), 'board'),
            new Route('POST', '/board', Cap::PostBoard, function (Request $r) use ($a) {
                // push: ob Mitglieder und Anwärter (bei öffentlichen Nachrichten auch Gäste) benachrichtigt werden; mail: ob
                // Mitglieder und Anwärter eine Mail bekommen (Issue #172).
                // Beides Standard ja (Haken beim Schreiben); ohne eingerichteten Mailversand ist mail Standard nein.
                $push = $r->input('push') ?? true;
                $mail = $r->input('mail') ?? $a->boardMail()->available();
                if (!is_bool($push)) {
                    throw ApiError::invalid(I18n::t('push muss true oder false sein.'));
                }
                if (!is_bool($mail)) {
                    throw ApiError::invalid(I18n::t('mail muss true oder false sein.'));
                }
                if ($mail && !$a->boardMail()->available()) {
                    throw ApiError::invalid($a->boardMail()->info()['reason'] ?? I18n::t('Der Mailversand ist nicht eingerichtet.'));
                }
                // Vor dem Veröffentlichen: Passt die Mail zur Höchstgröße des Mailservers?
                $mailHtml = $mail && is_string($r->input('title')) ? $a->board()->inputMailHtml($r->body, $this->user()) : null;
                if ($mailHtml !== null) {
                    $files = $a->attachments()->resolve($this->user(), $r->input('attachments'), AttachmentService::OWNER_BOARD);
                    $a->boardMail()->checkSize(Text::line($r->input('title')), $mailHtml, $this->user(), $files);
                }
                $item = $a->board()->create($this->user(), $r->body);
                $author = $this->user()->id;
                if ($push) {
                    $this->notify(static fn () => $a->pushTriggers()->boardPosted($item, $author));
                }
                if ($mail) {
                    $user = $this->user();
                    $this->notify(static fn () => $a->boardMail()->queue((int) $item['id'], $user));
                    $item = $a->board()->one((int) $item['id'], $user);
                }
                return Response::created($item);
            }, 'board', $denyRights),
            // Auswahl „Kompanie“ und „Einzeln“ beim Schreiben: Kompanien und Personen, die das Brett lesen
            new Route('GET', '/board/audiences', Cap::PostBoard, fn () => $a->board()->audiences(), 'board', $denyRights),
            // Haken „E-Mail senden“: eingerichtet? Wie viele Empfänger?
            // Mit ?audience=company|person&audience_ids=1,2 die Empfänger einer Nachricht nur für diese.
            new Route('GET', '/board/mail', Cap::PostBoard, function (Request $r) use ($a) {
                $audience = is_string($r->query['audience'] ?? null) ? $r->query['audience'] : BoardService::AUDIENCE_MEMBERS;
                $ids = array_values(array_map('intval', array_filter(explode(',', is_string($r->query['audience_ids'] ?? null) ? $r->query['audience_ids'] : ''), 'ctype_digit')));
                return $a->boardMail()->info($a->board()->readerIds(['audience' => $audience, 'audience_ids' => $ids]), $this->user()->id);
            }, 'board', $denyRights),
            // Verlauf (Issue #172): abgelaufene und gelöschte Nachrichten der letzten 30 Tage, Verlauf einer Nachricht
            // Lesebestätigung (Issue #576): gelesen melden alle, die mitzählen; wer gelesen hat, sehen Verfasser und post_board
            // (BoardService::canSeeReads, sonst 404).
            new Route('POST', '/board/read', $L, fn (Request $r) => $a->board()->markRead($this->user(), $r->input('ids')), 'board'),
            new Route('GET', '/board/{id}/reads', $L, fn (Request $r) => $a->board()->readers($this->user(), $r->id()), 'board'),
            new Route('GET', '/board/history', Cap::ViewBoardHistory, fn () => $a->board()->ended($this->user()), 'board', $denyRights),
            new Route('GET', '/board/{id}/history', Cap::ViewBoardHistory, fn (Request $r) => $a->board()->history($r->id(), $this->user()), 'board', $denyRights),
            new Route('PATCH', '/board/{id}', Cap::PostBoard, fn (Request $r) => $a->board()->update($this->user(), $r->id(), $r->body), 'board', $denyRights),
            new Route('DELETE', '/board/{id}', Cap::PostBoard, function (Request $r) use ($a) {
                $a->board()->delete($this->user(), $r->id());
                return ['deleted' => true];
            }, 'board', $denyRights),

            // E-Mails aus der Verwaltung (Bereich mail, Recht send_mail): Empfänger wählen (Mailgruppen, Rollen, Mitglieder,
            // freie Adressen je An, Cc und Bcc), Vorschau der Empfänger, senden (Versand im Hintergrund), Verlauf mit Protokoll
            new Route('GET', '/mails/options', Cap::SendMail, fn () => $a->mailings()->options(), 'mail', $denyRights),
            new Route('POST', '/mails/preview', Cap::SendMail, fn (Request $r) => $a->mailings()->preview($r->body), 'mail', $denyRights),
            new Route('GET', '/mails', Cap::ViewMail, fn () => $a->mailings()->list(), 'mail', $denyRights),
            new Route('POST', '/mails', Cap::SendMail, fn (Request $r) => Response::created($a->mailings()->send($this->user(), $r->body)), 'mail', $denyRights),
            new Route('GET', '/mails/{id}', Cap::ViewMail, fn (Request $r) => $a->mailings()->detail($r->id()), 'mail', $denyRights),
            // Mailgruppen (Standardgruppen nur umbenennen, eigene aus Rollen, Konten und Adressen): Antwort ist die neue Liste
            new Route('GET', '/mails/groups', Cap::SendMail, fn () => $a->mailings()->groups(), 'mail', $denyRights),
            new Route('POST', '/mails/groups', Cap::SendMail, function (Request $r) use ($a) {
                $a->mailGroups()->create($r->body);
                return Response::created($a->mailings()->groups());
            }, 'mail', $denyRights),
            new Route('PATCH', '/mails/groups/{key}', Cap::SendMail, function (Request $r) use ($a) {
                $a->mailGroups()->update((string) $r->params['key'], $r->body);
                return $a->mailings()->groups();
            }, 'mail', $denyRights),
            new Route('DELETE', '/mails/groups/{key}', Cap::SendMail, function (Request $r) use ($a) {
                $a->mailGroups()->delete((string) $r->params['key']);
                return $a->mailings()->groups();
            }, 'mail', $denyRights),

            // Dateianhänge (Schwarzes Brett, E-Mails, Termine der App): hochladen als Entwurf des Kontos, Höchstgröße je Datei
            new Route('GET', '/attachments/limits', [Cap::PostBoard, Cap::SendMail, Cap::ManageEvents, Cap::ManageCalendar], fn () => ['max_bytes' => AttachmentService::maxBytes()]),
            new Route('POST', '/attachments', [Cap::PostBoard, Cap::SendMail, Cap::ManageEvents, Cap::ManageCalendar], fn (Request $r) => Response::created($a->attachments()->upload($this->user(), $r->input('file')))),

            // Formatierte Inhalte (Issue #172): Bilder hochladen (Entwurf des Kontos), Grenzen des Servers
            new Route('GET', '/rich-images/limits', $L, fn () => $a->richImages()->limits()),
            new Route('POST', '/rich-images', $L, function (Request $r) use ($a) {
                if (!SignatureService::allowed($this->user())) {
                    throw ApiError::forbidden(I18n::t('Bilder in formatierten Texten können nur Mitglieder und Anwärter hochladen.'));
                }
                return Response::created($a->richImages()->upload($this->user(), $r->input('file')));
            }),
            // Signatur (Issue #172): Mitglieder und Anwärter
            new Route('GET', '/me/signature', $L, fn () => ['signature' => $this->signatureUser() ? $a->signatures()->get($this->user()) : null]),
            new Route('PUT', '/me/signature', $L, fn (Request $r) => ['signature' => $a->signatures()->save($this->signatureUser(true), $r->input('content'))]),
            new Route('DELETE', '/me/signature', $L, function () use ($a) {
                $a->signatures()->delete($this->signatureUser(true));
                return ['signature' => null];
            }),
            // Mails vom Brett empfangen (Issue #172): Standard an, abschaltbar
            new Route('GET', '/me/mail', $L, fn () => $this->mailSettings()),
            new Route('PUT', '/me/mail', $L, function (Request $r) use ($a) {
                if (!BoardService::isRecipient($this->user())) {
                    throw ApiError::forbidden(I18n::t('Mails vom Brett bekommen nur Mitglieder und Anwärter.'));
                }
                $a->boardMail()->setWants($this->user()->id, $r->input('board'));
                return $this->mailSettings();
            }),
            // Benachrichtigungen per E-Mail: Arten wie bei Push, je Konto; Standard alle an
            new Route('PUT', '/me/mail/notifications', $L, function (Request $r) use ($a) {
                $a->notificationMails()->choose($this->user(), $r->input('types'));
                return $this->mailSettings();
            }),

            // Umfragen (Issue #4): Mitglieder lesen und antworten (nur solange die Umfrage läuft), manage_polls verwaltet;
            // nur beim Anlegen eine Benachrichtigung. Antworten anonymer Umfragen nie mit Namen oder IDs (PollService).
            new Route('GET', '/polls', [Cap::VotePolls, Cap::ViewPollResults], fn () => $a->polls()->list($this->user()), 'polls', $denyPolls),
            new Route('POST', '/polls', Cap::ManagePolls, function (Request $r) use ($a) {
                $poll = $a->polls()->create($this->user(), $r->body);
                $creator = $this->user()->id;
                $this->notify(static fn () => $a->pushTriggers()->pollCreated(['id' => (int) $poll['id'], 'title' => (string) $poll['title'], 'ends_at' => is_string($poll['ends_at']) ? $poll['ends_at'] : null], $creator));
                return Response::created($poll);
            }, 'polls', $denyRights),
            new Route('GET', '/polls/{id}', [Cap::VotePolls, Cap::ViewPollResults], fn (Request $r) => $a->polls()->get($this->user(), $r->id()), 'polls', $denyPolls),
            new Route('PATCH', '/polls/{id}', Cap::ManagePolls, fn (Request $r) => $a->polls()->update($this->user(), $r->id(), $r->body), 'polls', $denyRights),
            new Route('POST', '/polls/{id}/close', Cap::ManagePolls, fn (Request $r) => $a->polls()->close($this->user(), $r->id()), 'polls', $denyRights),
            new Route('DELETE', '/polls/{id}', Cap::ManagePolls, function (Request $r) use ($a) {
                $a->polls()->delete($r->id());
                return ['deleted' => true];
            }, 'polls', $denyRights),
            new Route('PUT', '/polls/{id}/vote', Cap::VotePolls, fn (Request $r) => $a->polls()->vote($this->user(), $r->id(), $r->body), 'polls', $denyPolls),
            new Route('DELETE', '/polls/{id}/vote', Cap::VotePolls, fn (Request $r) => $a->polls()->withdraw($this->user(), $r->id()), 'polls', $denyPolls),

            // Geburtstage (Issue #1): sichtbare der Mitglieder ab heute, nie das Geburtsjahr; ?days=7 nur die anstehenden.
            // Das Datum anderer pflegt, wer Mitglieder anlegt (die Schalter der Person bleiben).
            new Route('GET', '/birthdays', Cap::ViewBirthdays, function (Request $r) use ($a) {
                $days = null;
                if (($r->query['days'] ?? null) !== null) {
                    $days = Input::integer($r->query['days']);
                    if ($days === null || $days < 0 || $days > 366) {
                        throw ApiError::invalid(I18n::t('days: Zahl der Tage von 0 bis 366.'));
                    }
                }
                return $a->birthdays()->list($days);
            }, 'birthdays', $denyView),
            // Geburtsdatum anderer: gehört zu den persönlichen Angaben (manage_personal)
            new Route('PUT', '/members/{id}/birthday', Cap::ManagePersonal, fn (Request $r) => ['birthday' => $a->birthdays()->saveFor($this->user(), $r->id(), $r->body)], 'birthdays', $denyPersonal),
            new Route('DELETE', '/members/{id}/birthday', Cap::ManagePersonal, function (Request $r) use ($a) {
                $a->birthdays()->removeFor($r->id());
                return ['birthday' => null];
            }, 'birthdays', $denyPersonal),
            new Route('PUT', '/members/{id}/join-year', Cap::CreateUsers, fn (Request $r) => ['join_year' => $a->joinYears()->saveFor($this->user(), $r->id(), $r->body)], null, $denyRights),
            new Route('DELETE', '/members/{id}/join-year', Cap::CreateUsers, function (Request $r) use ($a) {
                $a->joinYears()->removeFor($r->id());
                return ['join_year' => null];
            }, null, $denyRights),

            // Inventar (Issue #6): nur mit manage_inventory (Mitglieder ohne das Recht sehen es nicht); optional reason bei
            // allen Änderungen. Genau ein Verlaufseintrag je Änderung und betroffenem Eintrag (InventoryService).
            new Route('GET', '/inventory', Cap::ViewInventory, fn () => $a->inventory()->list(), 'inventory', $denyRights),
            new Route('GET', '/inventory/locations', Cap::ViewInventory, fn () => $a->inventory()->locations(), 'inventory', $denyRights),
            new Route('GET', '/inventory/log', Cap::ViewInventory, fn (Request $r) => $a->inventory()->log($r->query['limit'] ?? null, $r->query['before'] ?? null), 'inventory', $denyRights),
            new Route('POST', '/inventory', Cap::ManageInventory, fn (Request $r) => Response::created($a->inventory()->create($this->user(), $r->body)), 'inventory', $denyRights),
            new Route('PATCH', '/inventory/{id}', Cap::ManageInventory, fn (Request $r) => $a->inventory()->update($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('DELETE', '/inventory/{id}', Cap::ManageInventory, function (Request $r) use ($a) {
                $a->inventory()->delete($this->user(), $r->id(), $r->body['reason'] ?? $r->query['reason'] ?? null);
                return ['deleted' => true];
            }, 'inventory', $denyRights),
            new Route('GET', '/inventory/{id}/log', Cap::ViewInventory, fn (Request $r) => $a->inventory()->itemLog($r->id(), $r->query['limit'] ?? null, $r->query['before'] ?? null), 'inventory', $denyRights),
            new Route('POST', '/inventory/{id}/move', Cap::ManageInventory, fn (Request $r) => $a->inventory()->move($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            // Materialliste: Bezeichnung, Einheit und Kategorie je Material, gelten für alle Orte; Löschen nur ohne Bestand und Ausgaben
            new Route('GET', '/inventory/materials', Cap::ViewInventory, fn () => $a->inventory()->materials(), 'inventory', $denyRights),
            new Route('PATCH', '/inventory/materials/{id}', Cap::ManageInventory, fn (Request $r) => $a->inventory()->updateMaterial($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('DELETE', '/inventory/materials/{id}', Cap::ManageInventory, function (Request $r) use ($a) {
                $a->inventory()->deleteMaterial($this->user(), $r->id(), $r->body['reason'] ?? $r->query['reason'] ?? null);
                return ['deleted' => true];
            }, 'inventory', $denyRights),
            // Ausrüstung je Mitglied (Issue #575): ausgeben und zurücknehmen mit manage_inventory, sehen mit view_inventory
            new Route('GET', '/inventory/issues', Cap::ViewInventory, fn () => $a->inventory()->issues(), 'inventory', $denyRights),
            new Route('GET', '/inventory/recipients', Cap::ManageInventory, fn () => $a->inventory()->recipients(), 'inventory', $denyRights),
            new Route('POST', '/inventory/{id}/issue', Cap::ManageInventory, fn (Request $r) => $a->inventory()->issue($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('POST', '/inventory/issues/{id}/return', Cap::ManageInventory, fn (Request $r) => $a->inventory()->giveBack($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('GET', '/members/{id}/equipment', Cap::ViewInventory, fn (Request $r) => $a->inventory()->issues($r->id()), 'inventory', $denyRights),
            // Inventar vormerken: Material über alle Orte für ein Mitglied an ganzen Tagen; vormerken, ändern, stornieren und
            // ausgeben mit manage_inventory, sehen mit view_inventory (InventoryReservationService)
            new Route('GET', '/inventory/reservations', Cap::ViewInventory, fn () => $a->inventoryReservations()->list(), 'inventory', $denyRights),
            new Route('GET', '/inventory/availability', Cap::ViewInventory, fn (Request $r) => $a->inventoryReservations()->availability($r->query), 'inventory', $denyRights),
            new Route('POST', '/inventory/reservations', Cap::ManageInventory, fn (Request $r) => Response::created($a->inventoryReservations()->create($this->user(), $r->body)), 'inventory', $denyRights),
            new Route('PATCH', '/inventory/reservations/{id}', Cap::ManageInventory, fn (Request $r) => $a->inventoryReservations()->update($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('POST', '/inventory/reservations/{id}/cancel', Cap::ManageInventory, fn (Request $r) => $a->inventoryReservations()->cancel($this->user(), $r->id()), 'inventory', $denyRights),
            new Route('POST', '/inventory/reservations/{id}/issue', Cap::ManageInventory, fn (Request $r) => $a->inventoryReservations()->issue($this->user(), $r->id(), $r->body), 'inventory', $denyRights),
            new Route('GET', '/members/{id}/inventory-reservations', Cap::ViewInventory, fn (Request $r) => $a->inventoryReservations()->list($r->id()), 'inventory', $denyRights),

            // Anwesenheit (Issue #21): Listen je Termin; Gruppen für den Zähler stellen Admins bei den Rollen ein
            new Route('GET', '/attendance', Cap::ViewAttendance, fn () => $a->attendance()->lists(), 'attendance', $denyRights),
            new Route('PUT', '/attendance', Cap::ManageAttendance, function (Request $r) use ($a) {
                // Wer danach neu die Voraussetzung für die Aufnahme erfüllt (Hinweis nach dem Speichern, nur für create_users)
                $admissions = $this->user()->can(Cap::CreateUsers) && $a->admissions()->enabled() ? $a->admissions() : null;
                $before = $admissions?->fulfilledIds();
                [$list, $created] = $a->attendance()->save($this->user(), $r->body);
                if ($admissions !== null && $before !== null) {
                    $new = array_diff_key($admissions->fulfilledIds(), $before);
                    $list['admissions_new'] = array_map(static fn (int $id, string $name): array => ['user_id' => $id, 'name' => $name], array_keys($new), array_values($new));
                }
                return $created ? Response::created($list) : $list;
            }, 'attendance', $denyRights),
            new Route('GET', '/attendance/events', Cap::ViewAttendance, fn () => $a->attendance()->events(), 'attendance', $denyRights),
            new Route('PUT', '/admin/event-kinds', Cap::ManageSettings, fn (Request $r) => $a->eventKinds()->save($r->input('kinds'), $r->input('hidden')), null, $denySettings),
            new Route('GET', '/attendance/groups', Cap::ManageSettings, fn () => $a->attendance()->groups(), 'attendance', $denySettings),
            new Route('PUT', '/attendance/groups', Cap::ManageSettings, fn (Request $r) => $a->attendance()->setGroups($r->input('groups')), 'attendance', $denySettings),
            new Route('GET', '/attendance/{id}', Cap::ViewAttendance, fn (Request $r) => $a->attendance()->detail($r->id()), 'attendance', $denyRights),
            new Route('DELETE', '/attendance/{id}', Cap::ManageAttendance, function (Request $r) use ($a) {
                $a->attendance()->delete($r->id());
                return ['deleted' => true];
            }, 'attendance', $denyRights),

            // Mitgliederliste (Bereich directory, Issue #112; mit view_directory, auch ohne Anmeldung, wenn Gast es hat): nur Namen, Fotos, Dienstgrade und
            // Titel, dazu Geburtstag und Eintritt, soweit die Person sie dem Betrachter zeigt
            new Route('GET', '/directory', Cap::ViewDirectory, fn () => $this->directory(), 'directory', $denyView),
            new Route('GET', '/directory/counts', Cap::ViewDirectory, fn () => $a->members()->directoryCounts($a->attendance()->groupMap()), 'directory', $denyView),
            // Ehemalige (Tab neben den Ämtern): wie die Liste, dazu nur Gründungsmitglied, Eintritt und Ausscheiden, kein Grund
            new Route('GET', '/directory/former', Cap::ViewFormer, fn () => $this->directory($a->formerMembers()->directory()), 'directory', $denyView),

            // Mitglieder
            new Route('GET', '/members', $manage, function (Request $r) use ($a) {
                // Wer Dienstgrade bzw. Titel verwaltet, sieht auch frühere Mitglieder, die noch welche haben.
                $holders = array_merge(
                    $this->showRanks() ? array_keys($a->ranks()->repository()->assignments()) : [],
                    $this->showTitles() ? array_keys($a->titles()->repository()->assignments()) : [],
                );
                // Ehemalige stehen in ihrer eigenen Liste (GET /members/former), auch wenn sie noch Dienstgrad oder Titel haben.
                $holders = array_values(array_diff($holders, $a->formerMembers()->ids()));
                $list = $a->members()->list($r->queryFlag('all') && $this->can(Cap::ViewAccounts), $this->user(), $r->queryFlag('candidates'), $holders);
                // Gruppe für den Zähler über der Liste, wie in der Anwesenheit (Einstellungen → Rollen); Gäste ohne.
                $groups = $a->attendance()->groupMap();
                $list = array_map(static fn (array $m): array => $m + ['group' => $groups[$m['level']] ?? null], $list);
                $photos = $a->memberPhotos()->urls();
                $list = array_map(static fn (array $m): array => $m + ['photo_url' => $photos[$m['id']] ?? null], $list);
                // Dienstgrad mit Abzeichen sieht jede Person mit Zugang zur Liste, nicht nur wer Dienstgrade verwaltet.
                if ($a->features()->enabled('ranks')) {
                    $ranks = $a->ranks()->assigned();
                    $list = array_map(static fn (array $m): array => $m + [
                        'rank_id' => $ranks[$m['id']]['id'] ?? null,
                        'rank_title' => $ranks[$m['id']]['title'] ?? null,
                        'rank_badge_url' => $ranks[$m['id']]['badge_url'] ?? null,
                    ], $list);
                }
                if ($this->showTitles()) {
                    $titles = $a->titles()->byUser();
                    $list = array_map(static fn (array $m): array => $m + ['titles' => $titles[$m['id']] ?? []], $list);
                }
                // Eintritt (zum Sortieren), wie in den Mitgliedsdetails: mit view_accounts jeder eingetragene, sonst der, den die
                // Person auf ihrer Seite in der Mitgliederliste zeigt (wie unter „Intern“), damit alle mit Zugang zur Liste ihn sehen
                $joined = $this->joinedShown();
                return array_map(static fn (array $m): array => $m + ['joined_on' => $joined[$m['id']] ?? ''], $list);
            }, null, $denyManage),
            new Route('GET', '/members/{id}', $manage, fn (Request $r) => $this->memberDetail($r->id()), null, $denyManage),
            // Mehrere Personen auf einmal (Vorladen beim Blättern in der App): eine Anfrage statt einer je Person. Ids als
            // Liste mit Kommas, höchstens MEMBER_DETAILS_MAX; unbekannte fehlen in der Antwort.
            new Route('GET', '/members/details', $manage, function (Request $r): array {
                $ids = self::idList($r->query['ids'] ?? null);
                if ($ids === [] || count($ids) > self::MEMBER_DETAILS_MAX) {
                    throw ApiError::invalid(I18n::t('Bitte 1 bis {max} Mitglieder angeben (ids=1,2,3).', ['max' => self::MEMBER_DETAILS_MAX]));
                }
                $out = [];
                foreach ($ids as $id) {
                    try {
                        $out[] = $this->memberDetail($id);
                    } catch (ApiError $e) {
                        if ($e->status !== 404) {
                            throw $e;
                        }
                    }
                }
                return $out;
            }, null, $denyManage),
            // Passive (Bereich passive): eigene Einträge ohne Konto. Liste mit view_passive, Pflege mit manage_passive; Adresse, Telefon,
            // E-Mail und Geburtsdatum nur mit view_personal sehen und mit manage_personal ändern (prüft PassiveMemberService).
            new Route('GET', '/passive-members', Cap::ViewPassive, fn () => $a->passives()->list($this->user()), 'passive', $denyRights),
            new Route('POST', '/passive-members', Cap::ManagePassive, fn (Request $r) => Response::created($a->passives()->create($this->user(), (array) $r->body)), 'passive', $denyRights),
            // Import aus einer Tabelle (CSV oder in der App gelesenes Excel): ohne apply nur die Vorschau
            new Route('POST', '/passive-members/import', Cap::ManagePassive, fn (Request $r) => $a->passiveImport()->import(
                $this->user(),
                $r->input('csv'),
                Input::bool($r->input('apply')),
                $r->input('columns'),
                $r->input('year'),
                $r->input('paid_on'),
                Input::bool($r->input('skip_errors')),
            ), 'passive', $denyRights),
            new Route('GET', '/passive-members/{id}', Cap::ViewPassive, fn (Request $r) => $a->passives()->get($this->user(), $r->id()), 'passive', $denyRights),
            new Route('PATCH', '/passive-members/{id}', Cap::ManagePassive, fn (Request $r) => $a->passives()->update($this->user(), $r->id(), (array) $r->body), 'passive', $denyRights),
            new Route('DELETE', '/passive-members/{id}', Cap::ManagePassive, function (Request $r) use ($a) {
                $a->passives()->delete($r->id());
                return ['deleted' => true];
            }, 'passive', $denyRights),
            // Beitrag: je Passivem und Jahr eine Zahlung (Betrag, Datum, Zahlungsart); Jahresbeitrag und Zahlungsarten einrichten
            new Route('GET', '/passive-members/settings', Cap::ViewPassive, fn () => $a->passives()->settings(), 'passive', $denyRights),
            new Route('PATCH', '/passive-members/settings', Cap::ManagePassive, fn (Request $r) => $a->passives()->setSettings((array) $r->body), 'passive', $denyRights),
            new Route('POST', '/passive-members/{id}/payments', Cap::ManagePassive, fn (Request $r) => Response::created($a->passives()->addPayment($this->user(), $r->id(), (array) $r->body)), 'passive', $denyRights),
            new Route('PATCH', '/passive-payments/{id}', Cap::ManagePassive, fn (Request $r) => $a->passives()->updatePayment($this->user(), $r->id(), (array) $r->body), 'passive', $denyRights),
            new Route('DELETE', '/passive-payments/{id}', Cap::ManagePassive, function (Request $r) use ($a) {
                $a->passives()->deletePayment($r->id());
                return ['deleted' => true];
            }, 'passive', $denyRights),
            // Ehemalige Mitglieder: Liste, eintragen (Konto stilllegen, Daten bleiben), ändern, wieder aufnehmen, Import
            new Route('GET', '/members/former', Cap::ManageFormer, function () use ($a) {
                $photos = $a->memberPhotos()->urls();
                return array_map(static fn (array $m): array => $m + ['photo_url' => $photos[$m['id']] ?? null], $a->formerMembers()->list($this->user()));
            }, null, $denyFormer),
            // Eine ehemalige Person neu anlegen (Konto ohne Anmeldung), wie beim Mitglied mit Geburtstag und Foto; den
            // Geburtstag (persönliche Angabe) nur, wer auch Mitglieder anlegt oder persönliche Angaben pflegt
            new Route('POST', '/members/former', Cap::ManageFormer, function (Request $r) use ($a) {
                $birthday = $this->birthdayInput($r->body['birthday'] ?? null);
                if ($birthday !== null && !$this->can(Cap::CreateUsers) && !$this->can(Cap::ManagePersonal)) {
                    throw ApiError::forbidden(I18n::t('Den Geburtstag trägt nur ein, wer persönliche Angaben pflegen darf.'));
                }
                $photo = $this->photoInput($r->body['photo'] ?? null);
                $created = $a->formerMembers()->create($this->user(), $r->body);
                $this->storeBirthday($created['id'], $birthday, $created);
                $this->storePhoto($created['id'], $photo, $created);
                return Response::created($created);
            }, null, $denyFormer),
            // Import (Ersterfassung, z. B. aus einer Chronik): ohne apply nur die Vorschau
            new Route('POST', '/members/former/import', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->import($this->user(), $r->input('csv'), Input::bool($r->input('apply'))), null, $denyFormer),
            // Mitglieder aus einer Tabelle (CSV, in der App auch aus Excel gelesen), mit Anwärtern und Ehemaligen: ohne apply
            // nur die Vorschau; mit apply stehen die Startpasswörter der neuen aktiven Konten in der Antwort
            new Route('POST', '/members/import', Cap::CreateUsers, fn (Request $r) => $a->memberImport()->import($this->user(), $r->input('csv'), Input::bool($r->input('apply'))), null, $denyUsers),
            // Vorschau zu „Als ehemalig eintragen“: laufende Ämter, die mit dem Ausscheiden enden (Issue #181)
            new Route('GET', '/members/{id}/former/offices', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->officesPreview($this->user(), $r->id(), $r->query['left_on'] ?? ''), null, $denyFormer),
            new Route('PUT', '/members/{id}/former', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->mark($this->user(), $r->id(), $r->body), null, $denyFormer),
            new Route('PATCH', '/members/{id}/former', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->update($this->user(), $r->id(), $r->body), null, $denyFormer),
            new Route('DELETE', '/members/{id}/former', Cap::ManageFormer, fn (Request $r) => $a->formerMembers()->reactivate($this->user(), $r->id()), null, $denyFormer),
            // Grundrolle (level) und/oder Zusatzrollen (extra_roles, Issue #66)
            new Route('PATCH', '/members/{id}/role', Cap::PromoteUsers, fn (Request $r) => $a->members()->setLevel($this->user(), $r->id(), $r->input('level'), $r->input('extra_roles')), null, $denyRoles),
            // Rechte einzelner Personen zusätzlich zu ihren Rollen geben oder entziehen
            new Route('PUT', '/members/{id}/rights', Cap::PromoteUsers, fn (Request $r) => $a->roles()->setOverrides($this->user(), $r->id(), $r->input('grant'), $r->input('revoke')), null, $denyRoles),
            new Route('POST', '/members/{id}/promote', Cap::CreateUsers, fn (Request $r) => $a->members()->promote($this->user(), $r->id()), null, $denyUsers),
            // Aufnahmen: Anwärter mit Stand der Voraussetzung; aufnehmen (Grundrolle → Mitglied bzw. Anwärter-Zusatzrolle
            // entfernen, Eintritt setzen, wenn leer) und „Anwärter seit“ ändern
            // Jubiläen (Kachel „Jubiläen“, Issue #574): Liste je Jahr, Stufen, als geehrt abhaken
            new Route('GET', '/jubilees', Cap::ViewJubilees, fn (Request $r) => $a->jubilees()->list($r->query['year'] ?? null)),
            new Route('GET', '/jubilees/settings', Cap::ViewJubilees, fn () => $a->jubilees()->settings()),
            new Route('PATCH', '/jubilees/settings', Cap::ManageJubilees, fn (Request $r) => $a->jubilees()->saveSettings($r->body)),
            new Route('PUT', '/jubilees/honors', Cap::ManageJubilees, fn (Request $r) => $a->jubilees()->honor($this->user(), $r->body)),
            new Route('DELETE', '/jubilees/honors/{id}', Cap::ManageJubilees, function (Request $r) use ($a) {
                $a->jubilees()->unhonor($r->id());
                return ['deleted' => true];
            }),
            new Route('GET', '/admissions', Cap::ViewAccounts, fn () => $a->admissions()->list(), 'attendance', $denyUsers),
            new Route('POST', '/members/{id}/admit', Cap::CreateUsers, fn (Request $r) => $a->admissions()->admit($this->user(), $r->id()), null, $denyUsers),
            new Route('PUT', '/members/{id}/candidate-since', Cap::CreateUsers, fn (Request $r) => $a->admissions()->setSince($this->user(), $r->id(), $r->input('since')), null, $denyUsers),
            // Konten verwalten (Issue #24): Angaben ändern, löschen mit allen eigenen Daten
            new Route('GET', '/members/{id}/account', Cap::ViewAccounts, fn (Request $r) => $a->members()->profile($r->id(), $this->user()), null, $denyUsers),
            new Route('PATCH', '/members/{id}/account', Cap::CreateUsers, fn (Request $r) => $a->members()->updateProfile($this->user(), $r->id(), $r->body), null, $denyUsers),
            // Auskunft nach Art. 15 DSGVO (Domain\PersonalDataExport): alle Daten der Person als JSON-Datei
            new Route('GET', '/members/{id}/data', Cap::ViewAccounts, fn (Request $r) => $this->personalData($r->id()), null, $denyUsers),
            // Persönliche Angaben anderer: E-Mail, Handynummer, Adresse (Geburtstag unter /members/{id}/birthday)
            new Route('PUT', '/members/{id}/personal', Cap::ManagePersonal, fn (Request $r) => $a->members()->updatePersonal($this->user(), $r->id(), $r->body), null, $denyPersonal),
            new Route('DELETE', '/members/{id}', Cap::CreateUsers, function (Request $r) use ($a) {
                $a->members()->removeAccount($this->user(), $r->id());
                $a->userDeleted($r->id());
                return ['deleted' => true];
            }, null, $denyUsers),
            // Foto des Mitglieds: hochladen bzw. ersetzen und entfernen
            // Fotos: wer Mitglieder anlegt; bei Ehemaligen auch, wer sie verwaltet (MemberPhotoService::guard)
            new Route('PUT', '/members/{id}/photo', [Cap::CreateUsers, Cap::ManageFormer], fn (Request $r) => $a->memberPhotos()->upload($this->user(), $r->id(), $r->input('file')), null, $denyUsers),
            new Route('DELETE', '/members/{id}/photo', [Cap::CreateUsers, Cap::ManageFormer], fn (Request $r) => $a->memberPhotos()->remove($this->user(), $r->id()), null, $denyUsers),
            // Zweiten Faktor einer anderen Person zurücksetzen, z. B. nach dem Verlust des Handys (nur Admins, SecondFactorService)
            new Route('DELETE', '/members/{id}/second-factor', Cap::CreateUsers, function (Request $r) use ($a) {
                $a->secondFactor()->reset($this->user(), $r->id());
                return ['deleted' => true];
            }, null, $denyUsers),
            new Route('POST', '/members/{id}/password', Cap::CreateUsers, function (Request $r) use ($a) {
                $result = $a->members()->resetPassword($this->user(), $r->id());
                // Startpasswort: Zugänge für KI-Assistenten der Person enden wie ihre Sitzungen, ebenso die Adresse ihres Kalender-Abos.
                $a->accessTokens()->revokeAllFor($r->id());
                $a->calendarFeed()->revokeAll($r->id());
                $a->passwordResets()->forget($r->id());
                return $result;
            }, null, $denyUsers),
            new Route('POST', '/users', Cap::CreateUsers, function (Request $r) use ($a) {
                // Anfangspunkte und Dienstgrad: alles prüfen, bevor das Konto entsteht.
                $initial = $a->ranks()->prepareInitial($this->user(), $r->body);
                if (($initial['points'] > 0 || $initial['rank'] !== null) && ($r->input('level') ?? 'member') !== 'member') {
                    throw ApiError::invalid(I18n::t('Anfangspunkte und Dienstgrad gibt es nur für Mitglieder.'));
                }
                $birthday = $this->birthdayInput($r->body['birthday'] ?? null);
                $photo = $this->photoInput($r->body['photo'] ?? null);
                $created = $a->members()->create($r->body, $this->user());
                try {
                    $a->ranks()->applyInitial($this->user(), (int) $created['id'], $initial);
                } catch (\Throwable $e) {
                    error_log('Kompanie-App: Anfangsstand nicht übernommen: ' . $e->getMessage());
                    $created['warning'] = trim(($created['warning'] ?? '') . ' ' . I18n::t('Anfangspunkte bzw. Dienstgrad konnten nicht übernommen werden. Bitte in den Mitgliedsdetails nachtragen.'));
                }
                $this->storeBirthday((int) $created['id'], $birthday, $created);
                $this->storePhoto((int) $created['id'], $photo, $created);
                return Response::created($created);
            }, null, $denyUsers),
            // Anfragen auf einen Zugang (Issue #314): freigeben legt das Konto an, mit denselben Grenzen wie POST /users
            new Route('GET', '/registrations', Cap::ViewAccounts, fn () => $a->registrations()->pending(), null, $denyUsers),
            new Route('POST', '/registrations/{id}/approve', Cap::CreateUsers, fn (Request $r) => $a->registrations()->approve($this->user(), $r->id(), $r->body), null, $denyUsers),
            new Route('POST', '/registrations/{id}/reject', Cap::CreateUsers, fn (Request $r) => $a->registrations()->reject($r->id(), $r->input('reason')), null, $denyUsers),
            // Mehrere auf einmal (Issue #24): erst alle prüfen; bei einem Fehler wird keiner angelegt.
            new Route('POST', '/users/bulk', Cap::CreateUsers, fn (Request $r) => Response::created($this->createUsers($r->input('level'), $r->input('people'), $r->input('extra_roles'))), null, $denyUsers),

            // Einstellungen (Admins)
            // Nutzungsauswertung (Issue #175): nur Admins (view_activity); Erfassung je Person schalten mit den Einstellungen.
            new Route('GET', '/admin/activity', Cap::ViewActivity, fn (Request $r) => $a->activity()->overview($r->query['from'] ?? null, $r->query['to'] ?? null), null, $denySettings),
            new Route('GET', '/admin/activity/entries', Cap::ViewActivity, fn (Request $r) => $a->activity()->entries($r->query['from'] ?? null, $r->query['to'] ?? null, $r->query['user_id'] ?? null), null, $denySettings),
            new Route('PUT', '/admin/activity/settings', Cap::ManageSettings, fn (Request $r) => ['personal' => $a->activity()->setPersonal($r->input('personal'))], null, $denySettings),
            // Änderungsprotokoll (Domain\ChangeLogService): ansehen mit view_changes, ein/aus und Frist mit den Einstellungen
            // Bericht als PDF (Verwaltung → Bericht): Abschnitte, die die Person wählen kann, und die Daten eines Zeitraums. Jeder
            // Abschnitt verlangt sein eigenes Recht (ReportService); das PDF baut die App. Der Abruf steht im Änderungsprotokoll.
            new Route('GET', '/admin/report/sections', ReportService::access(), fn () => $a->reports()->sections($this->user()), null, $denyRights),
            new Route('GET', '/admin/report', ReportService::access(), fn (Request $r) => $a->reports()->build($this->user(), $r->query['from'] ?? null, $r->query['to'] ?? null, $r->query['sections'] ?? null), null, $denyRights),
            new Route('GET', '/admin/changes', Cap::ViewChanges, fn (Request $r) => $a->changeLog()->entries($this->user(), $r->query['from'] ?? null, $r->query['to'] ?? null, $r->query['user_id'] ?? null, $r->query['subject_id'] ?? null, $r->query['area'] ?? null), null, $denyRights),
            new Route('PUT', '/admin/changes/settings', Cap::ManageSettings, fn (Request $r) => $a->changeLog()->updateSettings($r->body), null, $denySettings),
            new Route('GET', '/admin/maintenance', Cap::ManageSettings, fn () => $a->maintenance()->state() + ['log' => $a->maintenance()->log()], null, $denySettings),
            new Route('POST', '/admin/maintenance', Cap::ManageSettings, fn (Request $r) => $a->maintenance()->set($r->input('on'), $r->body['reason'] ?? null, $this->user()) + ['log' => $a->maintenance()->log()], null, $denySettings),
            // Vorgabe für die Anordnung der Kacheln (für alle ohne eigene Anordnung), festgelegt beim Anordnen einer Seite
            new Route('GET', '/admin/tiles', Cap::ManageSettings, fn () => ['defaults' => self::jsonObject(array_map(self::jsonObject(...), $a->tileLayouts()->defaults()))], null, $denySettings),
            new Route('PUT', '/admin/tiles', Cap::ManageSettings, fn (Request $r) => ['page' => $r->input('page'), 'layouts' => self::jsonObject($a->tileLayouts()->saveDefault($r->body))], null, $denySettings),
            new Route('DELETE', '/admin/tiles', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->tileLayouts()->resetDefault($r->query['page'] ?? null);
                return ['page' => $r->query['page'], 'layouts' => new \stdClass()];
            }, null, $denySettings),
            // Eigene Namen je weiterer Sprache (Einrichten auf …): jede Art verlangt ihr eigenes Recht (TranslationService::KINDS)
            // Alle Übersetzungen an einer Stelle (Einstellungen → Sprachen): nur Arten, die man pflegen darf
            new Route('GET', '/admin/translations', Cap::ManageSettings, fn (Request $r) => (new TranslationOverview($a))->describe($this->user(), $r->query['locale'] ?? null), null, $denySettings),
            new Route('PUT', '/admin/translations', TranslationService::capabilities(), fn (Request $r) => ['translations' => self::jsonObject($a->translations()->save($this->user(), $r->body['locale'] ?? null, $r->body['items'] ?? null))]),
            new Route('GET', '/admin/navigation', Cap::ManageSettings, fn () => $a->navigation()->describe(), null, $denySettings),
            new Route('PUT', '/admin/navigation', Cap::ManageSettings, fn (Request $r) => $a->navigation()->save((array) $r->body), null, $denySettings),
            new Route('GET', '/admin/settings', Cap::ManageSettings, fn () => $a->settingsService()->get(), null, $denySettings),
            // Zugang beantragen (Issue #314): ein/aus und vorgeschlagene Rolle
            new Route('GET', '/admin/registration', Cap::ManageSettings, fn () => $a->registrations()->settings(), null, $denySettings),
            new Route('PUT', '/admin/registration', Cap::ManageSettings, fn (Request $r) => $a->registrations()->updateSettings($r->body), null, $denySettings),
            // Push (Issue #19): Voraussetzungen, Zahl der Abos, Uhrzeit der Erinnerung; Benachrichtigung am Geburtstag
            new Route('GET', '/admin/push', Cap::ManageSettings, fn () => $a->push()->adminStatus(), null, $denySettings),
            new Route('PATCH', '/admin/push', Cap::ManageSettings, function (Request $r) use ($a) {
                if ($r->has('reminder_hour')) {
                    $a->push()->setReminderHour($r->input('reminder_hour'));
                }
                if ($r->has('birthday_notify') || $r->has('birthday_hour')) {
                    $a->birthdays()->setNotify($r->input('birthday_notify'), $r->input('birthday_hour'));
                }
                return $a->push()->adminStatus();
            }, null, $denySettings),
            // Geburtstage (Issue #1): wie viele Tage im Voraus die Karte „Anstehende Geburtstage“ einen Geburtstag zeigt
            new Route('GET', '/admin/birthdays', Cap::ManageSettings, fn () => $a->birthdays()->settings(), 'birthdays', $denySettings),
            new Route('PATCH', '/admin/birthdays', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->birthdays()->setUpcomingDays($r->input('upcoming_days'));
                return $a->birthdays()->settings();
            }, 'birthdays', $denySettings),
            new Route('PATCH', '/admin/settings', Cap::ManageSettings, fn (Request $r) => $a->settingsService()->update($r->body), null, $denySettings),
            // E-Mail (Issue #172): Kompanieadresse und SMTP, Verbindung prüfen, Testmail
            new Route('GET', '/admin/mail', Cap::ManageSettings, fn () => $a->mail()->describe(), null, $denySettings),
            new Route('PATCH', '/admin/mail', Cap::ManageSettings, fn (Request $r) => $a->mail()->update($r->body), null, $denySettings),
            new Route('POST', '/admin/mail/check', Cap::ManageSettings, fn () => $a->mail()->check() + ['settings' => $a->mail()->describe()], null, $denySettings),
            new Route('POST', '/admin/mail/test', Cap::ManageSettings, fn (Request $r) => $a->mail()->sendTest($this->user(), $r->input('to')), null, $denySettings),
            // Rollen (Issue #28): nur Admins (manage_settings lässt sich keiner anderen Rolle geben)
            new Route('GET', '/admin/roles', Cap::ManageSettings, fn () => $this->roles(), null, $denySettings),
            new Route('POST', '/admin/roles', Cap::ManageSettings, function (Request $r) use ($a) {
                $admission = $a->admissions()->prepareRole(null, $r->body);
                $admission($a->roles()->create($r->body)['key']);
                return Response::created($this->roles());
            }, null, $denySettings),
            // Reihenfolge der eigenen Rollen (Einstellungen → Rollen, per Ziehen)
            new Route('PUT', '/admin/roles/order', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->roles()->reorder($r->input('keys'));
                return $this->roles();
            }, null, $denySettings),
            new Route('PATCH', '/admin/roles/{key}', Cap::ManageSettings, function (Request $r) use ($a) {
                // Aufnahme (Anwärter-Rolle, Voraussetzung): erst alles prüfen, dann speichern.
                $key = (string) $r->params['key'];
                $admission = $a->admissions()->prepareRole($key, $r->body);
                $a->roles()->update($key, array_diff_key($r->body, array_flip(AdmissionService::ROLE_FIELDS)));
                $admission($key);
                return $this->roles();
            }, null, $denySettings),
            new Route('DELETE', '/admin/roles/{key}', Cap::ManageSettings, function (Request $r) use ($a) {
                $replacement = $r->query['replacement'] ?? null;
                $a->roles()->delete((string) $r->params['key'], is_string($replacement) ? $replacement : null);
                $a->translations()->repository()->deleteRef('role', (string) $r->params['key']);
                return $this->roles();
            }, null, $denySettings),
            new Route('GET', '/admin/features', Cap::ManageSettings, fn () => $a->features()->describe(), null, $denySettings),
            new Route('PUT', '/admin/features', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->features()->update($r->body);
                return $a->features()->describe();
            }, null, $denySettings),
            new Route('POST', '/admin/calendar/test', Cap::ManageSettings, fn () => $a->settingsService()->testCalendar(), null, $denySettings),
            new Route('POST', '/admin/news/test', Cap::ManageSettings, fn () => $a->settingsService()->testNews(), null, $denySettings),
            // „Mit Google verbinden“: Client speichern, Adresse der Anmeldung bei Google; Rückkehr über die Weiterleitungs-URI des Adapters
            new Route('POST', '/admin/google/connect', Cap::ManageSettings, fn (Request $r) => ['url' => $a->googleConnect()->start($r->input('client_id'), $r->input('client_secret'))], null, $denySettings),
            new Route('POST', '/admin/google/disconnect', Cap::ManageSettings, function () use ($a) {
                $a->googleConnect()->disconnect();
                return $a->settingsService()->get();
            }, null, $denySettings),
            // Bilder, die sich nicht laden ließen: Liste mit Fehlermeldung, alle erneut versuchen
            new Route('GET', '/admin/gallery/failed', Cap::ManageSettings, fn () => ['photos' => $a->gallery()->failedPhotos(), 'total' => $a->gallery()->countFailed()], null, $denySettings),
            new Route('POST', '/admin/gallery/retry', Cap::ManageSettings, fn () => ['retried' => $a->gallery()->retryFailedNow(), 'pending' => $a->gallery()->countPending()], null, $denySettings),
            new Route('POST', '/admin/gallery/sync', Cap::ManageSettings, fn (Request $r) => $a->settingsService()->syncGallery(Input::bool($r->input('only_process'))), null, $denySettings),
            // Alben der App und hochgeladene Bilder (Issue #285)
            new Route('GET', '/admin/gallery/albums', [Cap::ManageSettings, Cap::ManageGallery], fn () => ['albums' => $a->galleryUploads()->albums()], null, $denyRights),
            new Route('POST', '/admin/gallery/albums', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => Response::created($a->galleryUploads()->createAlbum($r->body, $this->user()->id)), null, $denyRights),
            new Route('GET', '/admin/gallery/albums/{id}', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->album($r->id()), null, $denyRights),
            new Route('PATCH', '/admin/gallery/albums/{id}', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => $a->galleryUploads()->updateAlbum($r->id(), $r->body, $this->user()->id), null, $denyRights),
            new Route('DELETE', '/admin/gallery/albums/{id}', [Cap::ManageSettings, Cap::ManageGallery], function (Request $r) use ($a) {
                $a->galleryUploads()->deleteAlbum($r->id());
                return ['deleted' => true];
            }, null, $denyRights),
            new Route('POST', '/admin/gallery/albums/{id}/photos', [Cap::ManageSettings, Cap::ManageGallery], fn (Request $r) => Response::created($a->galleryUploads()->upload($r->id(), $r->input('file'), Input::bool($r->input('intern')))), null, $denyRights),
            new Route('DELETE', '/admin/gallery/photos/{id}', [Cap::ManageSettings, Cap::ManageGallery], function (Request $r) use ($a) {
                $a->galleryUploads()->deletePhoto($r->id(), $this->user());
                return ['deleted' => true];
            }, null, $denyRights),

            // Status, Updates, Datensicherung, Einrichtung (Admins)
            new Route('GET', '/admin/status', Cap::ManageSettings, fn () => $a->status()->report() + [
                'updates' => $a->updates()->status(),
                'statusReports' => ['enabled' => (bool) $a->settings->get(StatusReporter::SETTING, false), 'available' => (string) ($a->packageConfig['statusUrl'] ?? '') !== '', 'payload' => $a->statusReporter()->payload(), 'last' => $a->statusReporter()->last()],
                'setupDone' => (bool) $a->settings->get(self::SETUP_SETTING, false),
                // Fehlerprotokoll: bleibt auf dem Server, auch ohne Zustimmung zu den Statusmeldungen
                'errorLog' => $a->telemetry()->log(),
                // Genaue Versionen (PHP, Datenbank, WordPress mit Theme und Plugins) für die Sicherheitsprüfung; nur hier,
                // nicht in items und nicht in statusReports.payload (SoftwareVersions)
                'versions' => $a->softwareVersions()->report(),
            ], null, $denySettings),
            // Anfragen-Protokoll: welche PHP-Anfragen beim Webspace ankommen (RequestLogService)
            new Route('GET', '/admin/request-log', Cap::ManageSettings, fn () => $a->requestLog()->summary(), null, $denySettings),
            new Route('PUT', '/admin/request-log', Cap::ManageSettings, fn (Request $r) => $a->requestLog()->set(Input::bool($r->input('on'))), null, $denySettings),
            new Route('DELETE', '/admin/request-log', Cap::ManageSettings, function () use ($a) {
                $a->requestLog()->clear();
                return $a->requestLog()->summary();
            }, null, $denySettings),
            new Route('DELETE', '/admin/error-log', Cap::ManageSettings, function () use ($a) {
                $a->telemetry()->clearLog();
                return ['errorLog' => []];
            }, null, $denySettings),
            new Route('POST', '/admin/update/check', Cap::ManageSettings, function () use ($a) {
                $a->updates()->check();
                return $a->updates()->status();
            }, null, $denySettings),
            new Route('POST', '/admin/update/install', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updates()->install(is_string($r->input('version')) ? $r->input('version') : '', 'manual', Input::bool($r->input('major')), Input::bool($r->input('without_drive')));
                return ['installed' => $r->input('version')];
            }, null, $denySettings),
            // Update-Paket hochladen statt herunterladen: in Stücken, dann erkennen (muss in der signierten Liste stehen) und einspielen.
            new Route('POST', '/admin/update/upload', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updates()->configured() || throw ApiError::invalid(I18n::t('Diese Installation bekommt keine Updates über die App.'));
                return Response::created($a->updateUploads()->start($r->input('size')));
            }, null, $denySettings),
            new Route('POST', '/admin/update/upload/chunk', Cap::ManageSettings, fn (Request $r) => $a->updateUploads()->chunk($r->input('upload'), $r->input('offset'), $r->input('data')), null, $denySettings),
            new Route('POST', '/admin/update/upload/check', Cap::ManageSettings, function (Request $r) use ($a) {
                $uploads = $a->updateUploads();
                try {
                    return $a->updates()->identifyUpload($uploads->file($r->input('upload')));
                } catch (ApiError $e) {
                    $uploads->remove($r->input('upload'));
                    throw $e;
                }
            }, null, $denySettings),
            new Route('POST', '/admin/update/upload/install', Cap::ManageSettings, function (Request $r) use ($a) {
                $uploads = $a->updateUploads();
                $upload = $r->input('upload');
                try {
                    $version = $a->updates()->installUpload($uploads->file($upload), Input::bool($r->input('major')), Input::bool($r->input('without_drive')));
                } catch (ApiError $e) {
                    // Nach „Trotzdem aktualisieren?“ (Sicherung in Google Drive gescheitert) noch einmal mit derselben Datei
                    if ($e->errorCode !== UpdateService::DRIVE_FAILED) {
                        $uploads->remove($upload);
                    }
                    throw $e;
                }
                $uploads->remove($upload);
                return ['installed' => $version];
            }, null, $denySettings),
            new Route('POST', '/admin/update/upload/cancel', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updateUploads()->remove($r->input('upload'));
                return ['cancelled' => true];
            }, null, $denySettings),
            // Automatisches Update, zurückgestellt, weil die Sicherung in Google Drive scheiterte: trotzdem einspielen oder verwerfen.
            new Route('POST', '/admin/update/held', Cap::ManageSettings, function () use ($a) {
                $version = (string) ($a->updates()->status()['held']['version'] ?? '');
                $a->updates()->installHeld();
                return ['installed' => $version];
            }, null, $denySettings),
            new Route('DELETE', '/admin/update/held', Cap::ManageSettings, function () use ($a) {
                $a->updates()->dismissHeld();
                return $a->updates()->status();
            }, null, $denySettings),
            new Route('POST', '/admin/update/rollback', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->updates()->rollback(is_string($r->input('version')) ? $r->input('version') : '', Input::bool($r->input('without_drive')));
                return ['installed' => $r->input('version')];
            }, null, $denySettings),
            // Leichter Abruf für die Fortschrittsanzeige während eines Updates (running, progress).
            new Route('GET', '/admin/update', Cap::ManageSettings, fn () => $a->updates()->status(), null, $denySettings),
            // „Was ist neu“: Änderungen, die hier noch nicht installiert sind.
            new Route('GET', '/admin/update/changelog', Cap::ManageSettings, fn () => $a->updates()->newerChanges(), null, $denySettings),
            new Route('PATCH', '/admin/update', Cap::ManageSettings, function (Request $r) use ($a) {
                if ($r->has('auto')) {
                    $a->updates()->setAuto(Input::bool($r->input('auto')));
                }
                if ($r->has('channel')) {
                    $a->updates()->setChannel(is_string($r->input('channel')) ? $r->input('channel') : '');
                }
                if ($r->has('status_reports')) {
                    $on = Input::bool($r->input('status_reports'));
                    $a->settings->set(StatusReporter::SETTING, $on);
                    if (!$on) {
                        // Ohne Zustimmung auch keine Fehlerzähler mehr aufheben.
                        $a->telemetry()->forget();
                    }
                }
                $a->scheduleTasks();
                return $a->updates()->status();
            }, null, $denySettings),
            new Route('GET', '/admin/backup', Cap::ManageSettings, function () use ($a) {
                $backup = $a->backup ?? throw new ApiError(404, 'not_available', I18n::t('Die Datensicherung gibt es in dieser Installation nicht.'));
                $data = $backup->export();
                $a->settings->set(StatusService::BACKUP_SETTING, $a->time()->timestamp());
                $name = 'sicherung-' . $a->time()->format($a->time()->timestamp(), 'Y-m-d') . '.json';
                return Response::attachment($data, $name);
            }, null, $denySettings),
            new Route('POST', '/admin/backup', Cap::ManageSettings, function (Request $r) use ($a) {
                $backup = $a->backup ?? throw new ApiError(404, 'not_available', I18n::t('Die Datensicherung gibt es in dieser Installation nicht.'));
                if (!$backup->canImport()) {
                    throw new ApiError(404, 'not_available', I18n::t('Eine Sicherung lässt sich hier nicht wiederherstellen.'));
                }
                // Als Text (JSON wie bisher) oder als Base64 (verschlüsselte Sicherung, mit passphrase).
                $base64 = $r->input('backup_base64');
                $data = is_string($base64) ? $base64 : $r->input('backup');
                if (!Input::bool($r->input('confirm')) || !is_string($data)) {
                    throw ApiError::invalid(I18n::t('Bitte die Sicherung auswählen und das Ersetzen aller Daten bestätigen.'));
                }
                if (is_string($base64)) {
                    $data = $a->backupEncryption()->readUpload($base64, $r->input('passphrase'));
                } elseif (BackupCrypto::isEncrypted($data)) {
                    // Als Text gelesen ist eine verschlüsselte Datei nicht mehr lesbar (Zeichensatz); die App sendet sie als Base64.
                    throw ApiError::invalid(I18n::t('Verschlüsselte Sicherungen bitte als Datei hochladen (backup_base64).'));
                }
                // Hintergrundaufgaben (abhängig von den wiederhergestellten Einstellungen, z. B. Mail oder Updates) plant der
                // nächste Aufruf neu: Der Import löscht tasks_planned (App::upgrade). Nicht hier: Die Einstellungen dieser
                // Anfrage sind noch die alten. Die Aufbewahrungsfrist kommt nie aus einer Sicherung (Backup::LOCAL_SETTINGS).
                try {
                    $backup->import($data);
                } catch (\RuntimeException $e) {
                    throw $e instanceof ApiError ? $e : ApiError::invalid($e->getMessage());
                }
                // Die Einrichtung gehört zur Installation und kommt nicht aus der Sicherung (Backup::LOCAL_SETTINGS). Mit den
                // Daten sind aber Bereiche und ihre Verbindungen zurück: Der Hinweis „Einrichtung starten“ soll nicht bleiben.
                $a->settings->set(self::SETUP_SETTING, true);
                return ['restored' => true];
            }, null, $denySettings),
            // Passwort für Sicherungen (verschlüsselte Sicherungen, auch in Google Drive)
            new Route('GET', '/admin/backup/encryption', Cap::ManageSettings, fn () => $a->backupEncryption()->status(), null, $denySettings),
            new Route('PUT', '/admin/backup/encryption', Cap::ManageSettings, fn (Request $r) => $a->backupEncryption()->set($r->input('passphrase'), $r->input('passphrase_confirm')), null, $denySettings),
            new Route('DELETE', '/admin/backup/encryption', Cap::ManageSettings, fn () => $a->backupEncryption()->remove(), null, $denySettings),
            new Route('POST', '/admin/backup/encryption/verify', Cap::ManageSettings, fn (Request $r) => ['ok' => $a->backupEncryption()->verify($r->input('passphrase'))], null, $denySettings),
            // Aufbewahrungsfrist für Ehemalige (Standard aus): Stand mit Vorschau, einstellen
            // Zugang für KI-Assistenten (Plan „MCP-Server“): Schalter (Vorgabe aus), alle Zugänge mit Person, widerrufen
            new Route('GET', '/admin/ai-access', Cap::ManageSettings, fn () => $this->aiAccess(null), null, $denySettings),
            new Route('PUT', '/admin/ai-access', Cap::ManageSettings, fn (Request $r) => ['enabled' => $a->accessTokens()->setEnabled($r->input('enabled'))], null, $denySettings),
            new Route('DELETE', '/admin/ai-access/{id}', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->accessTokens()->revoke($r->id());
                return ['deleted' => true];
            }, null, $denySettings),
            new Route('GET', '/admin/former/retention', Cap::ManageSettings, fn () => $a->formerMembers()->retentionStatus(), null, $denySettings),
            new Route('PUT', '/admin/former/retention', Cap::ManageSettings, fn (Request $r) => $a->formerMembers()->setRetention($r->body, Input::bool($r->input('preview'))), null, $denySettings),
            new Route('GET', '/admin/backup/drive', Cap::ManageSettings, fn () => $a->backupUpload()->status(), null, $denySettings),
            new Route('PUT', '/admin/backup/drive', Cap::ManageSettings, function (Request $r) use ($a) {
                $status = $a->backupUpload()->setEnabled(Input::bool($r->input('enabled')));
                $a->scheduleTasks();
                return $status;
            }, null, $denySettings),
            new Route('POST', '/admin/backup/drive/upload', Cap::ManageSettings, function () use ($a) {
                try {
                    return $a->backupUpload()->upload();
                } catch (\RuntimeException $e) {
                    throw $e instanceof ApiError ? $e : new ApiError(502, 'upload_failed', $e->getMessage());
                }
            }, null, $denySettings),
            // Sicherungen auf dem eigenen Server: wöchentlich (Schalter), Liste mit Herunterladen (<App>/sicherung?datei=…),
            // Wiederherstellen und Löschen
            new Route('GET', '/admin/backup/server', Cap::ManageSettings, fn () => $a->serverBackup()->status(), null, $denySettings),
            new Route('PUT', '/admin/backup/server', Cap::ManageSettings, function (Request $r) use ($a) {
                $status = $a->serverBackup()->setEnabled(Input::bool($r->input('enabled')));
                $a->scheduleTasks();
                return $status;
            }, null, $denySettings),
            new Route('POST', '/admin/backup/server/create', Cap::ManageSettings, function () use ($a) {
                try {
                    return $a->serverBackup()->create();
                } catch (\RuntimeException $e) {
                    throw $e instanceof ApiError ? $e : new ApiError(500, 'backup_failed', $e->getMessage());
                }
            }, null, $denySettings),
            new Route('POST', '/admin/backup/server/restore', Cap::ManageSettings, function (Request $r) use ($a) {
                $a->serverBackup()->restore($r->input('id'), Input::bool($r->input('confirm')));
                // wie POST /admin/backup: Bereiche und Verbindungen kommen aus der Sicherung
                $a->settings->set(self::SETUP_SETTING, true);
                return ['restored' => true];
            }, null, $denySettings),
            new Route('POST', '/admin/backup/server/delete', Cap::ManageSettings, fn (Request $r) => $a->serverBackup()->delete($r->input('id')), null, $denySettings),
            new Route('POST', '/admin/setup/done', Cap::ManageSettings, function () use ($a) {
                $a->settings->set(self::SETUP_SETTING, true);
                return ['done' => true];
            }, null, $denySettings),

            // Punkte und Strafen
            new Route('POST', '/points', Cap::ManagePoints, function (Request $r) use ($a) {
                $body = $r->body;
                // Dieselbe Buchung noch einmal (Warteschlange der App, Antwort ging verloren): Einträge von damals, ohne
                // erneut zu buchen oder zu benachrichtigen.
                $again = $a->scores()->pointsForRequest($body, $this->user()->id);
                if ($again !== null) {
                    return Response::created($again);
                }
                // Aus dem Vorschlag einer Anwesenheitsliste: nur, wer für diese Liste noch keine Punkte hat.
                if (($body['attendance_id'] ?? null) !== null && $body['attendance_id'] !== '') {
                    [$body['attendance_id'], $body['user_ids']] = $a->attendance()->forBooking($body['attendance_id'], $body['user_ids'] ?? null);
                }
                $rows = $a->scores()->givePoints($body, $this->user()->id);
                $this->notify(static fn () => $a->pushTriggers()->pointsAdded($rows));
                return Response::created($rows);
            }, 'points', $denyManage),
            new Route('DELETE', '/points/{id}', Cap::ManagePoints, function (Request $r) use ($a) {
                $a->scores()->cancelPoints($r->id(), $this->user()->id);
                return ['deleted' => true];
            }, 'points', $denyManage),
            new Route('POST', '/penalties', Cap::ManagePenalties, function (Request $r) use ($a) {
                $again = $a->scores()->penaltiesForRequest($r->body, $this->user()->id);
                if ($again !== null) {
                    return Response::created($again);
                }
                $rows = $a->scores()->givePenalty($r->body, $this->user()->id);
                $this->notify(static fn () => $a->pushTriggers()->penaltiesAdded($rows));
                return Response::created($rows);
            }, 'penalties', $denyManage),
            // Alle offenen Strafen (Verwaltung → Strafen: Karte „Offen gesamt“), mit Namen
            new Route('GET', '/penalties/open', Cap::ViewPenalties, fn () => $a->scores()->openPenalties(), 'penalties', $denyManage),
            new Route('PATCH', '/penalties/{id}', Cap::ManagePenalties, fn (Request $r) => $a->scores()->setPenaltyStatus($r->id(), $r->input('status'), $this->user()->id), 'penalties', $denyManage),
            new Route('DELETE', '/penalties/{id}', Cap::ManagePenalties, function (Request $r) use ($a) {
                $a->scores()->cancelPenalty($r->id(), $this->user()->id);
                return ['deleted' => true];
            }, 'penalties', $denyManage),
        ];
    }
}
