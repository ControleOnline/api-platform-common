<?php

namespace ControleOnline\Tests\Library\Theme;

use ControleOnline\Entity\Theme;
use ControleOnline\Library\Theme\ScreenThemeKeys;
use PHPUnit\Framework\TestCase;

class ScreenThemeKeysTest extends TestCase
{
    private const LEGACY = [
        'cardBackground-light' => '#ffffff',
        'showLeftMenu' => 'false',
        'homeModulesLayout' => 'buttons',
        'screen_005b0022004d0041004e00410047004500520022005d__cardBackground-light' => '#000000',
        'q-screen_abc__summaryCardDangerText-dark' => '#ff0000',
    ];

    public function testStripKeepsGlobalTokensAndDropsScreenKeys(): void
    {
        self::assertSame(
            ['cardBackground-light' => '#ffffff', 'showLeftMenu' => 'false', 'homeModulesLayout' => 'buttons'],
            ScreenThemeKeys::strip(self::LEGACY)
        );
        self::assertSame(2, ScreenThemeKeys::count(self::LEGACY));
        self::assertFalse(ScreenThemeKeys::isScreenKey('screenBackground'));
        self::assertFalse(ScreenThemeKeys::isScreenKey(0));
    }

    public function testThemeEntityNeverStoresScreenKeys(): void
    {
        $theme = (new Theme())->setColors(self::LEGACY);
        $theme->addColors('screen_x__text-light', '#123456');
        $theme->addColors('primary-light', '#00aa00');

        $keys = array_keys($theme->getColors());
        self::assertSame(['cardBackground-light', 'showLeftMenu', 'homeModulesLayout', 'primary-light'], $keys);
    }

    public function testThemeEntityNeverExposesLegacyStoredScreenKeys(): void
    {
        $theme = new Theme();
        $property = new \ReflectionProperty(Theme::class, 'colors');
        $property->setValue($theme, self::LEGACY);

        self::assertSame(0, ScreenThemeKeys::count($theme->getColors()));
        self::assertSame(0, ScreenThemeKeys::count((array) $theme->getColors(true)));
    }
}
