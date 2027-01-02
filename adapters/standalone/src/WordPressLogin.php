<?php

declare(strict_types=1);

namespace KompanieApp\Standalone;

use KompanieApp\Core\App;
use KompanieApp\Core\Http\Request;

/**
 * Adressen der Verbindung mit WordPress (WordPressLink), aufgerufen vom Browser bzw. vom Plugin:
 *   wordpress/anmelden   zur Anmeldeseite der Webseite, mit einem Zufallswert (state) im Cookie dieses Browsers
 *   wordpress/zurueck    zurück mit Einmalcode; die App löst ihn direkt bei der Webseite ein
 *   wordpress/abmelden   Sitzung der App beenden, dann die der Webseite
 *   wordpress/nachricht  signierte Nachrichten des Plugins (verbinden, Konten, Passwörter, Sitzungen)
 */
final class WordPressLogin
{
    public const STATE_COOKIE = 'kompanie_login_state';
    /** Wie lange die Anmeldeseite der Webseite offen bleiben darf, z. B. während jemand sein Passwort sucht */
    private const STATE_LIFETIME = 86400;
    private const CODE = '/^[a-f0-9]{64}$/';
    private const MAX_BODY = 5_000_000;

    public function __construct(
        private readonly App $app,
        private readonly WordPressLink $link,
        private readonly WordPressSync $sync,
        private readonly SessionAuth $auth,
        private readonly Sessions $sessions,
        private readonly PdoUsers $users,
        private readonly HttpContext $http,
        private readonly WebsiteContent $content,
        private readonly LinkedNews $news,
        private readonly LinkedApi $api,
        private readonly PluginPackage $plugin,
    ) {
    }

    /** Adresse der Anmeldeseite. */
    public function begin(): string
    {
        if (!$this->link->active()) {
            return $this->app->env->appUrl();
        }
        $state = bin2hex(random_bytes(32));
        $this->http->setCookie(self::STATE_COOKIE, $state, time() + self::STATE_LIFETIME);
        return $this->link->loginUrl($state);
    }

    /**
     * @param array<mixed> $query
     * @return string Adresse, auf der es weitergeht: die App, bei einem alten oder fremden Einmalcode ohne Anmeldung und mit
     *         einem Hinweis darauf (loginRepair.ts)
     */
    public function finish(array $query): string
    {
        $home = $this->app->env->appUrl();
        $code = $query['code'] ?? null;
        $state = $query['state'] ?? null;
        $expected = $this->http->cookie(self::STATE_COOKIE);
        $this->http->setCookie(self::STATE_COOKIE, '', 1);
        // Der Zufallswert bindet die Anmeldung an den Browser, der sie begonnen hat: Sonst ließe sich jemand mit einem
        // fremden Einmalcode in ein fremdes Konto locken.
        if (!$this->link->active() || !is_string($code) || !is_string($state)) {
            return $home;
        }
        if ($expected === null || preg_match(self::CODE, $code) !== 1 || preg_match(self::CODE, $state) !== 1 || !hash_equals($expected, $state)) {
            return $this->failed($home);
        }
        $answer = $this->link->call('redeem', ['code' => $code, 'state' => $state]);
        $id = is_array($answer['account'] ?? null) ? $this->sync->store($answer['account']) : null;
        $session = $answer['session'] ?? null;
        if ($id === null || !is_string($session) || preg_match(self::CODE, $session) !== 1) {
            return $this->failed($home);
        }
        $this->auth->startLinked($id, ($answer['remember'] ?? false) === true, $session);
        // Fehlt danach die Anmeldung in der App, kam das Cookie auf dem Gerät nicht an (loginRepair.ts).
        return self::withResult($home, '1');
    }

    /** Ohne Anmeldung zurück: mit Hinweis, außer die Person ist in der App längst angemeldet (z. B. „Zurück“ im Browser). */
    private function failed(string $home): string
    {
        return $this->app->authContext->currentUser() !== null ? $home : self::withResult($home, 'fehlgeschlagen');
    }

    private static function withResult(string $home, string $result): string
    {
        return $home . (str_contains($home, '?') ? '&' : '?') . 'anmeldung=' . $result;
    }

    /** @param array<mixed> $query */
    public function logout(array $query): string
    {
        $home = $this->app->env->appUrl();
        $user = $this->app->authContext->currentUser();
        $token = $query['t'] ?? null;
        if ($user === null || !is_string($token) || !hash_equals($this->auth->logoutToken(), $token)) {
            return $home;
        }
        $external = $this->users->externalId($user->id);
        $this->auth->logout();
        return $external !== null && $this->link->active() ? $this->link->logoutUrl($external) : $home;
    }

    /**
     * Nachricht des Plugins beantworten.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function message(string $body, string $signature): array
    {
        $m = $this->http->method() === 'POST' && strlen($body) <= self::MAX_BODY ? $this->link->receive($body, $signature) : null;
        if ($m === null) {
            return ['status' => 403, 'body' => ['ok' => false, 'message' => 'Nachricht nicht angenommen.']];
        }
        try {
            $data = $this->handle($m['action'], $m['data']);
        } catch (\DomainException $e) {
            return ['status' => 200, 'body' => ['ok' => false, 'message' => $e->getMessage()]];
        }
        return $data === null
            ? ['status' => 200, 'body' => ['ok' => false, 'message' => 'Unbekannte Aktion.']]
            : ['status' => 200, 'body' => ['ok' => true, 'data' => $data]];
    }

    /**
     * @param array<mixed> $data
     * @return array<string, mixed>|null
     */
    private function handle(string $action, array $data): ?array
    {
        switch ($action) {
            case 'pair':
                $before = $this->app->newsService()->sourceType();
                $this->link->pair($data);
                if (LinkedNews::onPair($this->app->settings, $this->link->current()['site'] ?? '')) {
                    $this->app->newsService()->sourceChanged($before);
                }
                $roles = $this->app->roles();
                $labels = [];
                foreach (['member', 'organizer', 'manager'] as $role) {
                    if ($roles->exists($role)) {
                        $labels[$role] = $roles->label($role);
                    }
                }
                return ['name' => $this->app->config->name(), 'app' => $this->app->env->appUrl(), 'version' => $this->app->env->version(), 'roles' => $labels];
            case 'ping':
                return ['version' => $this->app->env->version()];
            case 'plugin':
                // Das Plugin fragt nach seiner aktuellen Version (signed) und holt sie mit zip ab.
                $file = ($data['zip'] ?? null) === true ? $this->plugin->file() : null;
                return ['signed' => $this->plugin->signed()] + ($file !== null ? ['zip' => base64_encode((string) file_get_contents($file))] : []);
            case 'accounts':
                $stored = 0;
                $skipped = [];
                foreach (is_array($data['accounts'] ?? null) ? $data['accounts'] : [] as $account) {
                    if (is_array($account) && $this->api->logged(self::actor($data, $account['id'] ?? null), is_int($account['id'] ?? null) ? $account['id'] : 0, fn (): ?int => $this->sync->store($account)) !== null) {
                        $stored++;
                    } else {
                        $skipped[] = is_array($account) && is_int($account['id'] ?? null) ? $account['id'] : 0;
                    }
                }
                return ['stored' => $stored, 'skipped' => $skipped];
            case 'api':
                return $this->api->call($data);
            case 'roles':
                return $this->api->roles($data);
            case 'news_changed':
                $this->news->changed();
                return [];
            case 'requests':
                $this->app->requestLog()->collect(StandaloneSiteLink::requests(is_string($data['lines'] ?? null) ? $data['lines'] : ''));
                return [];
            case 'well_known':
                $route = $this->app->oauth()->wellKnownRoute(is_string($data['path'] ?? null) ? $data['path'] : '');
                $res = $route !== null ? $this->app->api()->handle(new Request('GET', $route)) : null;
                return $res !== null ? ['status' => $res->status, 'data' => $res->data] : [];
            case 'content':
                $viewer = is_int($data['account'] ?? null) ? $this->sync->localId($data['account']) : null;
                return $this->content->block(
                    is_string($data['block'] ?? null) ? $data['block'] : '',
                    $viewer !== null ? $this->users->find($viewer) : null,
                    is_array($data['params'] ?? null) ? $data['params'] : [],
                );
            case 'passwords':
                foreach ($this->localIds($data) as $id) {
                    $this->app->passwordChanged($id);
                    $this->users->endSessions($id);
                }
                return [];
            case 'deleted':
                foreach ($this->localIds($data) as $external => $id) {
                    $this->api->logged(self::actor($data, $external), $external, function () use ($id): void {
                        // Bleibt etwas liegen, bleibt auch die Zeile: Das Plugin schickt die Nachricht dann noch einmal.
                        if (!$this->app->userDeleted($id)) {
                            throw new \DomainException('Daten nicht vollständig gelöscht.');
                        }
                        $this->sync->forget($id);
                    });
                }
                return [];
            case 'sessions':
                // Auf der Webseite wurde etwas abgemeldet: Sitzungen der App, deren Anmeldung dort nicht mehr gilt, enden.
                $id = is_int($data['id'] ?? null) ? $this->sync->localId($data['id']) : null;
                if ($id !== null && is_array($data['valid'] ?? null)) {
                    $this->sessions->keepExternal($id, array_values(array_filter($data['valid'], 'is_string')));
                }
                return [];
            case 'disconnect':
                $this->link->disconnect();
                return [];
            default:
                return null;
        }
    }

    /**
     * Benutzer der Webseite, der das Konto $external dort geändert hat; null, wenn es niemand war.
     *
     * @param array<mixed> $data
     */
    private static function actor(array $data, mixed $external): ?int
    {
        $actor = is_int($external) && is_array($data['actors'] ?? null) ? ($data['actors'][$external] ?? null) : null;
        return is_int($actor) && $actor > 0 ? $actor : null;
    }

    /**
     * @param array<mixed> $data ids: Konten der Webseite
     * @return array<int, int> ID auf der Webseite => ID in der App
     */
    private function localIds(array $data): array
    {
        $out = [];
        foreach (is_array($data['ids'] ?? null) ? $data['ids'] : [] as $external) {
            $id = is_int($external) ? $this->sync->localId($external) : null;
            if ($id !== null) {
                $out[$external] = $id;
            }
        }
        return $out;
    }
}
