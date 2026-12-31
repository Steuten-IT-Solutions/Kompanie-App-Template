<?php

declare(strict_types=1);

namespace KompanieApp\Core\Infra;

use KompanieApp\Core\I18n\I18n;
use KompanieApp\Core\Port\ExtendedHttpClient;
use KompanieApp\Core\Port\StreamingHttpClient;

/**
 * HTTP für eine Testkopie (App::$testCopy): Lesen geht, Ändern nicht. Eine Testkopie arbeitet mit den Zugangsdaten der
 * echten App; ohne diese Sperre änderte sie z. B. deren Ordner in Google Drive oder widerriefe deren Google-Zugang.
 *
 * Erlaubt sind GET und HEAD, dazu POST an wenige Adressen: über die eine stellt Google einen Zugriffsschlüssel zum Lesen aus,
 * an die anderen ($postUrls) gehen Statusmeldungen und die Frage nach Updates, mit eigener Kennung und als Testsystem
 * gekennzeichnet.
 */
final class ReadOnlyHttpClient implements ExtendedHttpClient, StreamingHttpClient
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** @var list<string> */
    private readonly array $postUrls;

    public function __construct(private readonly ExtendedHttpClient&StreamingHttpClient $http, string ...$postUrls)
    {
        $this->postUrls = array_values(array_filter($postUrls));
    }

    private function allows(string $method, string $url): bool
    {
        $method = strtoupper($method);
        return $method === 'GET' || $method === 'HEAD' || ($method === 'POST' && ($url === self::TOKEN_URL || in_array($url, $this->postUrls, true)));
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 15, bool $followRedirects = true): array
    {
        if (!$this->allows($method, $url)) {
            throw self::blocked();
        }
        return $this->http->request($method, $url, $headers, $body, $timeoutSeconds, $followRedirects);
    }

    public function requestAll(array $requests, int $timeoutSeconds = 15): array
    {
        $allowed = array_filter($requests, fn (array $r): bool => $this->allows($r['method'], $r['url']));
        $responses = $allowed !== [] ? $this->http->requestAll($allowed, $timeoutSeconds) : [];
        $out = [];
        foreach (array_keys($requests) as $key) {
            $out[$key] = $responses[$key] ?? self::blocked();
        }
        return $out;
    }

    public function download(string $url, string $file, array $headers = [], int $timeoutSeconds = 90): array
    {
        return $this->http->download($url, $file, $headers, $timeoutSeconds);
    }

    public function stream(string $url, array $headers, \Closure $onHead, \Closure $onData, int $timeoutSeconds = 120): bool
    {
        return $this->http->stream($url, $headers, $onHead, $onData, $timeoutSeconds);
    }

    private static function blocked(): \RuntimeException
    {
        return new \RuntimeException(I18n::t('Diese App ist ein Testsystem und ändert nichts außerhalb der App.'));
    }
}
