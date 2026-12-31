<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Infra\ReadOnlyHttpClient;
use KompanieApp\Core\Mail\BlockedMailer;
use KompanieApp\Core\Mail\Mail;
use KompanieApp\Core\Port\ExtendedHttpClient;
use KompanieApp\Core\Port\StreamingHttpClient;
use PHPUnit\Framework\TestCase;

/** Testkopie: liest mit den Zugangsdaten der echten App, ändert aber nichts außerhalb. */
final class TestCopyTest extends TestCase
{
    /** @var list<string> Anfragen, die wirklich hinausgingen */
    private array $sent = [];

    private function client(string ...$postUrls): ReadOnlyHttpClient
    {
        $note = function (string $request): void {
            $this->sent[] = $request;
        };
        return new ReadOnlyHttpClient(new class ($note) implements ExtendedHttpClient, StreamingHttpClient {
            public function __construct(private readonly \Closure $note)
            {
            }

            public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 15, bool $followRedirects = true): array
            {
                ($this->note)("$method $url");
                return ['status' => 200, 'headers' => [], 'body' => ''];
            }

            public function requestAll(array $requests, int $timeoutSeconds = 15): array
            {
                return array_map(fn (array $r): array => $this->request($r['method'], $r['url']), $requests);
            }

            public function download(string $url, string $file, array $headers = [], int $timeoutSeconds = 90): array
            {
                return ['status' => 200, 'headers' => []];
            }

            public function stream(string $url, array $headers, \Closure $onHead, \Closure $onData, int $timeoutSeconds = 120): bool
            {
                return true;
            }
        }, ...$postUrls);
    }

    public function testReadsAndRefreshesTheGoogleToken(): void
    {
        $http = $this->client();
        $http->request('GET', 'https://www.googleapis.com/drive/v3/files');
        $http->request('POST', 'https://oauth2.googleapis.com/token', [], 'grant_type=refresh_token');
        $this->assertCount(2, $this->sent);
    }

    public function testSendsStatusReportsToTheirAddressOnly(): void
    {
        $http = $this->client('https://status.example/');
        $http->request('POST', 'https://status.example/', [], '{}');
        foreach (['https://status.example/reports', 'https://status.example', ''] as $url) {
            try {
                $http->request('POST', $url);
                $this->fail("$url ging hinaus");
            } catch (\RuntimeException) {
            }
        }
        $this->assertSame(['POST https://status.example/'], $this->sent);
    }

    public function testBlocksEveryChange(): void
    {
        $http = $this->client();
        foreach ([['DELETE', 'https://www.googleapis.com/drive/v3/files/1'], ['PATCH', 'https://www.googleapis.com/drive/v3/files/1'], ['PUT', 'https://www.googleapis.com/upload'], ['POST', 'https://oauth2.googleapis.com/revoke'], ['post', 'https://fcm.googleapis.com/fcm/send/x']] as [$method, $url]) {
            try {
                $http->request($method, $url);
                $this->fail("$method $url ging hinaus");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Testsystem', $e->getMessage());
            }
        }
        $this->assertSame([], $this->sent);
    }

    /** Gemeinsames Paket: Auch ein Testsystem fragt mit dem Update-Schlüssel nach Versionen. */
    public function testAsksForUpdates(): void
    {
        $this->client('', 'https://status.example/updates/check')->request('POST', 'https://status.example/updates/check', [], '{}');
        $this->assertSame(['POST https://status.example/updates/check'], $this->sent);
    }

    public function testBlocksChangesAmongParallelRequests(): void
    {
        $out = $this->client()->requestAll(['lesen' => ['method' => 'GET', 'url' => 'https://a.example/'], 'push' => ['method' => 'POST', 'url' => 'https://fcm.googleapis.com/x']]);
        $this->assertSame(['lesen', 'push'], array_keys($out));
        $this->assertIsArray($out['lesen']);
        $this->assertInstanceOf(\RuntimeException::class, $out['push']);
        $this->assertSame(['GET https://a.example/'], $this->sent);
    }

    public function testMailerSendsNothing(): void
    {
        $mailer = new BlockedMailer();
        $this->assertFalse($mailer->check()['ok']);
        $mail = (new \ReflectionClass(Mail::class))->newInstanceWithoutConstructor();
        $result = $mailer->send($mail);
        $this->assertFalse($result->ok);
        $this->assertTrue($result->permanent, 'kein neuer Versuch');
    }
}
