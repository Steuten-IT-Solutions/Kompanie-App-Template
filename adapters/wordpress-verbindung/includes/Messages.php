<?php

declare(strict_types=1);

namespace KompanieVerbindung;

/** Nimmt die signierten Nachrichten der App an (REST-Route) und führt sie aus. */
final class Messages
{
    private const NAMESPACE = 'kompanie-verbindung/v1';
    public const ROUTE = self::NAMESPACE . '/nachricht';

    public static function init(): void
    {
        add_action('rest_api_init', static function (): void {
            // Ohne Anmeldung erreichbar: Gültig ist nur, was mit dem gemeinsamen Schlüssel signiert ist (Link::receive).
            register_rest_route(self::NAMESPACE, '/nachricht', ['methods' => 'POST', 'callback' => [self::class, 'handle'], 'permission_callback' => '__return_true']);
        });
    }

    public static function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        $message = Link::receive($request->get_body(), (string) $request->get_header('X-Kompanie-Signature'));
        if ($message === null) {
            return new \WP_REST_Response(['ok' => false, 'message' => 'Nachricht nicht angenommen.'], 403);
        }
        try {
            $data = Queue::quietly(static fn (): ?array => self::run($message['action'], $message['data']));
        } catch (\RuntimeException $e) {
            return new \WP_REST_Response(['ok' => false, 'message' => $e->getMessage()]);
        }
        return new \WP_REST_Response($data === null ? ['ok' => false, 'message' => 'Unbekannte Aktion. Bitte das Plugin „Kompanie-Verbindung“ aktualisieren.'] : ['ok' => true, 'data' => $data]);
    }

    /**
     * @param array<mixed> $d
     * @return array<string, mixed>|null
     */
    private static function run(string $action, array $d): ?array
    {
        switch ($action) {
            case 'redeem':
                return Login::redeem(is_string($d['code'] ?? null) ? $d['code'] : '', is_string($d['state'] ?? null) ? $d['state'] : '')
                    ?? throw new \RuntimeException('Die Anmeldung ist abgelaufen. Bitte noch einmal anmelden.');
            case 'account_create':
                return Accounts::create($d);
            case 'password_verify':
                return ['valid' => Accounts::verifyPassword($d)];
            case 'account_update':
                Accounts::update($d);
                return [];
            case 'account_password':
                Accounts::password($d);
                return [];
            case 'account_role':
                Accounts::role($d);
                return [];
            case 'account_leave':
                Accounts::leave($d);
                return [];
            case 'account_return':
                Accounts::comeBack($d);
                return [];
            case 'sessions_end':
                Accounts::endSessionsOf($d);
                return [];
            case 'versions':
                return SiteInfo::versions();
            case 'requests':
                // Mit until: aufzeichnen bis dahin; sonst abholen.
                if (is_int($d['until'] ?? null)) {
                    RequestLog::set($d['until']);
                    return [];
                }
                return ['lines' => RequestLog::take()];
            case 'news_page':
                return News::page($d);
            case 'news_item':
                return News::item($d);
            default:
                return null;
        }
    }
}
