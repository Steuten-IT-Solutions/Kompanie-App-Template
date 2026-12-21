<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Http\ShareTarget;
use PHPUnit\Framework\TestCase;

/** Eintrag share_target im Manifest: Adresse im Bereich der App, Dateien als multipart/form-data. */
final class ShareTargetTest extends TestCase
{
    public function testActionLiegtImBereichDerApp(): void
    {
        $pretty = ShareTarget::entry('https://example.org/app/');
        self::assertSame('https://example.org/app/?kompanie-teilen=1', $pretty['action']);
        // WordPress ohne schöne Permalinks: Der Bereich ist die Adresse mit ?kompanie_app=index, also anhängen.
        $plain = ShareTarget::entry('https://example.org/?kompanie_app=index');
        self::assertSame('https://example.org/?kompanie_app=index&kompanie-teilen=1', $plain['action']);
        self::assertStringStartsWith('https://example.org/?kompanie_app=index', $plain['action']);
    }

    public function testDateienPerPost(): void
    {
        $entry = ShareTarget::entry('https://example.org/');
        self::assertSame('POST', $entry['method']);
        self::assertSame('multipart/form-data', $entry['enctype']);
        self::assertSame('media', $entry['params']['files'][0]['name']);
        foreach (['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm', '.jpg', '.mp4'] as $type) {
            self::assertContains($type, $entry['params']['files'][0]['accept']);
        }
    }
}
