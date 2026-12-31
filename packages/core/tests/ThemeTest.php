<?php

declare(strict_types=1);

namespace KompanieApp\Core\Tests;

use KompanieApp\Core\Config\Theme;
use PHPUnit\Framework\TestCase;

final class ThemeTest extends TestCase
{
    /** Dieselben Farben wie beim Bauen (packages/branding/theme.mjs), an gemeinsamen Beispielen */
    public function testSameColorsAsTheBuild(): void
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/branding/test/theme-fixtures.json'), true);
        $this->assertGreaterThan(10, count($cases));
        foreach ($cases as $case) {
            $id = json_encode($case['colors']);
            $theme = Theme::derive($case['colors']);
            $this->assertEquals($case['light'], $theme['light'], "$id hell");
            $this->assertEquals($case['dark'], $theme['dark'], "$id dunkel");
            $this->assertCount($case['errors'], $theme['errors'], "$id Fehler");
        }
    }

    public function testCssOverridesBothModes(): void
    {
        $css = Theme::css(Theme::derive(['primary' => '#2e6b3f']));
        $this->assertStringStartsWith('html:root{--primary:#2e6b3f;', $css);
        $this->assertStringContainsString("@media (prefers-color-scheme:dark){html:root:where(:not([data-theme='light'])){", $css);
        $this->assertStringContainsString("html:root:where([data-theme='dark']){", $css);
        $this->assertSame(substr_count($css, '{'), substr_count($css, '}'));
    }

    public function testColorFormat(): void
    {
        $this->assertTrue(Theme::isColor('#2E6b3f'));
        foreach (['2e6b3f', '#2e6b3', '#2e6b3f;', "#2e6b3f\n", 'red', null, 5] as $bad) {
            $this->assertFalse(Theme::isColor($bad));
        }
    }
}
