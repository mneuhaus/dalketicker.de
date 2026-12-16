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

    public function testAClubsOwnWordForASportFindsTheSport(): void
    {
        self::assertSame('ruecken', SportCatalog::match('Wirbelsäulengymnastik'));
        self::assertSame('walking', SportCatalog::match('Nordic Walking'));
        self::assertSame('tischfussball', SportCatalog::match('Kicker'));
        self::assertSame('schiessen', SportCatalog::match('Schießsport'));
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
