<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Entity\Region;
use App\Service\CityNormalizer;
use App\Sport\SportMap;
use PHPUnit\Framework\TestCase;

final class SportMapTest extends TestCase
{
    public function testTheKreisGueterslohMapHasItsThirteenTownsUnderTheNamesTheListingUses(): void
    {
        $region = new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de');
        $map = (new SportMap(\dirname(__DIR__, 2).'/config/sport_maps'))->forRegion($region);

        self::assertNotNull($map);
        self::assertCount(13, $map['towns']);
        $cities = new CityNormalizer();
        foreach ($map['towns'] as $town) {
            self::assertTrue($cities->isMunicipality($town['name'], $region), $town['name']);
            self::assertStringStartsWith('M', $town['path']);
            self::assertGreaterThan(0, $town['x']);
            self::assertLessThan($map['width'], $town['x']);
            self::assertLessThan($map['height'], $town['y']);
        }
        // Borgholzhausen lies in the north of the district, Langenberg in the south.
        $y = array_column($map['towns'], 'y', 'name');
        self::assertLessThan($y['Langenberg'], $y['Borgholzhausen']);
        self::assertNotSame('', $map['source']);
        self::assertNotSame('', $map['license']);
    }

    public function testATickerWithoutAMapHasNone(): void
    {
        $maps = new SportMap(\dirname(__DIR__, 2).'/config/sport_maps');

        self::assertNull($maps->forRegion(new Region('nirgendwo', 'Testticker', 'Kreis Nirgendwo', 'ticker.example')));
    }
}
