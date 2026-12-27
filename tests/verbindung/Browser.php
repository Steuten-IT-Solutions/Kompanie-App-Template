<?php

declare(strict_types=1);

namespace KompanieApp\Verbindung;

/** Einfacher Browser: Cookies je Host und Port, Weiterleitungen, JSON-Anfragen an die App. */
final class Browser
{
    /** @var array<string, array<string, string>> Herkunft => Cookies */
    public array $cookies = [];
    public string $url = '';
    /** @var list<string> Adressen der letzten Anfrage samt Weiterleitungen */
    public array $trail = [];

    /**
     * @param array<string, mixed>|string|null $body Formular (array) oder fertiger Inhalt
     * @param list<string> $headers
     * @return array{0: int, 1: string}
     */
    public function open(string $method, string $url, array|string|null $body = null, array $headers = [], bool $follow = true): array
    {
        $this->trail = [];
        for ($i = 0; $i < 12; $i++) {
            $this->trail[] = $url;
            $this->url = $url;
            $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $url);
            $cookie = implode('; ', array_map(static fn (string $k, string $v): string => "$k=$v", array_keys($this->cookies[$origin] ?? []), $this->cookies[$origin] ?? []));
            $ch = curl_init($url);
            $location = null;
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_COOKIE => $cookie,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_PROXY => '',
                CURLOPT_HEADERFUNCTION => function (mixed $ch, string $line) use (&$location, $origin): int {
                    if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)(.*)$/i', trim($line), $m)) {
                        if (preg_match('/expires=([^;]+)/i', $m[3], $e) && (int) strtotime($e[1]) < time()) {
                            unset($this->cookies[$origin][$m[1]]);
                        } else {
                            $this->cookies[$origin][$m[1]] = $m[2];
                        }
                    } elseif (preg_match('/^Location: (.+)$/i', trim($line), $m)) {
                        $location = $m[1];
                    }
                    return strlen($line);
                },
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
            }
            $text = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($text === false) {
                return [0, curl_error($ch)];
            }
            if (!$follow || $location === null) {
                return [$status, (string) $text];
            }
            $url = str_starts_with($location, '/') ? $origin . $location : $location;
            [$method, $body, $headers] = ['GET', null, []];
        }
        return [0, 'Zu viele Weiterleitungen'];
    }

    /** Anmeldeseite von WordPress ausfüllen; $loginUrl leitet dorthin weiter. */
    public function signIn(string $loginUrl, string $login, string $password, bool $remember = true): void
    {
        [, $html] = $this->open('GET', $loginUrl);
        if (!str_contains($html, 'name="log"')) {
            return;
        }
        preg_match('/name="redirect_to" value="([^"]*)"/', $html, $m);
        $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $this->url);
        $this->open('POST', $origin . '/wp-login.php', ['log' => $login, 'pwd' => $password, 'redirect_to' => html_entity_decode($m[1] ?? ''), 'testcookie' => '1'] + ($remember ? ['rememberme' => 'forever'] : []));
    }

    /**
     * Ein Formular der gerade geladenen Seite abschicken, wie es dort steht, mit geänderten Feldern.
     *
     * @param string $xpath welches Formular
     * @param array<string, mixed> $change Feld => Wert; null lässt es weg (leerer Haken, anderer Knopf)
     * @return array{0: int, 1: string}
     */
    public function submit(string $html, string $xpath, array $change): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $x = new \DOMXPath($doc);
        $form = ($x->query($xpath) ?: null)?->item(0);
        if (!$form instanceof \DOMElement) {
            return [0, "Formular fehlt: $xpath"];
        }
        $pairs = [];
        foreach ($x->query('.//input[@name]|.//textarea[@name]|.//select[@name]', $form) ?: [] as $el) {
            if (!$el instanceof \DOMElement || in_array($el->getAttribute('type'), ['submit', 'button'], true)
                || (in_array($el->getAttribute('type'), ['checkbox', 'radio'], true) && !$el->hasAttribute('checked'))) {
                continue;
            }
            $value = $el->nodeName === 'textarea' ? $el->textContent : $el->getAttribute('value');
            if ($el->nodeName === 'select') {
                $option = ($x->query('.//option[@selected]', $el) ?: null)?->item(0) ?? ($x->query('.//option', $el) ?: null)?->item(0);
                $value = $option instanceof \DOMElement ? $option->getAttribute('value') : '';
            }
            $pairs[] = [$el->getAttribute('name'), $value];
        }
        $pairs = array_filter($pairs, static fn (array $p): bool => !array_key_exists($p[0], $change));
        foreach ($change as $name => $value) {
            foreach ($value === null ? [] : (array) $value as $v) {
                $pairs[] = [$name, $v];
            }
        }
        $url = $form->getAttribute('action');
        $url = str_starts_with($url, 'http') ? $url : (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $this->url) . $url;
        return $this->open('POST', $url, implode('&', array_map(static fn (array $p): string => urlencode($p[0]) . '=' . urlencode((string) $p[1]), $pairs)), ['Content-Type: application/x-www-form-urlencoded']);
    }

    /**
     * API der App, bei Änderungen mit CSRF-Token.
     *
     * @param array<string, mixed>|null $body
     * @return array{0: int, 1: mixed}
     */
    public function api(string $method, string $path, ?array $body = null): array
    {
        $base = getenv('APP_URL') . 'index.php?r=/api/v1';
        $headers = ['Content-Type: application/json'];
        if ($method !== 'GET') {
            $headers[] = 'X-CSRF-Token: ' . (json_decode($this->open('GET', $base . '/auth/csrf')[1], true)['token'] ?? '');
        }
        [$status, $text] = $this->open($method, $base . $path, $body !== null ? (string) json_encode($body) : null, $headers);
        return [$status, json_decode($text, true)];
    }
}
