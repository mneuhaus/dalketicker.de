<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\SportCatalog;
use PHPUnit\Framework\TestCase;

final class SportCatalogTest extends TestCase
{
    public function testEverySportBelongsToExactlyOneGroup(): void
    {
        $seen = [];
        foreach (array_keys(SportCatalog::groups()) as $group) {
            foreach (SportCatalog::sportsIn($group) as $sport) {
                self::assertArrayNotHasKey($sport, $seen, "$sport is listed twice");
                $seen[$sport] = true;
                self::assertSame($group, SportCatalog::groupOf($sport));
            }
        }
        self::assertSame(array_keys(SportCatalog::sports()), array_keys($seen));
    }

    public function testEverySportAndGroupHasAnIconThatExists(): void
    {
        $dir = \dirname(__DIR__, 2).'/assets/sport-icons/';

        $icons = [SportCatalog::ALL_ICON];
        foreach (array_keys(SportCatalog::groups()) as $group) {
            $icons[] = SportCatalog::groupIcon($group);
        }
        foreach (array_keys(SportCatalog::sports()) as $sport) {
            $icons[] = SportCatalog::icon($sport);
        }
        foreach (array_unique($icons) as $icon) {
            self::assertFileExists($dir.$icon.'.svg');
        }

        self::assertSame(SportCatalog::icon(SportCatalog::OTHER), SportCatalog::icon('quidditch'));
        self::assertSame(SportCatalog::groupIcon(SportCatalog::OTHER_GROUP), SportCatalog::groupIcon('keine-gruppe'));
        // No icon lies around unused.
        self::assertEqualsCanonicalizing(array_values(array_unique($icons)), array_map(static fn (string $file): string => basename($file, '.svg'), glob($dir.'*.svg') ?: []));
    }

    public function testAClubsOwnWordForASportFindsTheSport(): void
    {
        self::assertSame('ruecken', SportCatalog::match('Wirbelsäulengymnastik'));
        self::assertSame('walking', SportCatalog::match('Nordic Walking'));
        self::assertSame('tischfussball', SportCatalog::match('Kicker'));
        self::assertSame('schiessen', SportCatalog::match('Schießsport'));
        self::assertSame('bogenschiessen', SportCatalog::match('Bogensport'));
        self::assertSame('kampfkunst', SportCatalog::match('Hap Ki Do'));
    }

    public function testASportsOtherNamesComeWithoutItsLabel(): void
    {
        self::assertContains('Bogensport', SportCatalog::otherNames('bogenschiessen'));
        self::assertNotContains('Bogenschießen', SportCatalog::otherNames('bogenschiessen'));
        self::assertSame([], SportCatalog::otherNames('schach'));
        self::assertSame([], SportCatalog::otherNames('gibt-es-nicht'));
    }

    public function testTheLongestKnownNameInALabelWins(): void
    {
        self::assertSame('walking', SportCatalog::match('Nordic Walking Treff am Dienstag'));
        self::assertSame('fussball', SportCatalog::match('Fußball Bambini'));
        // "Tischtennis" must not be read as "Tennis".
        self::assertSame('tischtennis', SportCatalog::match('Tischtennis Jugend'));
    }

    public function testAnUnknownLabelMatchesNothing(): void
    {
        self::assertNull(SportCatalog::match('Quidditch'));
        self::assertNull(SportCatalog::match(''));
    }

    public function testAnUnknownSlugFallsBackToTheCatchAll(): void
    {
        self::assertFalse(SportCatalog::isSport('quidditch'));
        self::assertSame(SportCatalog::OTHER_GROUP, SportCatalog::groupOf('quidditch'));
        self::assertSame('Sonstiges', SportCatalog::label('quidditch'));
        self::assertSame([], SportCatalog::sportsIn('keine-gruppe'));
    }
}
