<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Region;
use App\Entity\SportProvider;
use App\Sport\ListedProviders;
use App\Sport\SportCatalog;
use PHPUnit\Framework\TestCase;

final class SportProviderTest extends TestCase
{
    public function testTheSportsAProviderNamesAreKeptOnceEachAndOnlyIfTheCatalogueKnowsThem(): void
    {
        $provider = new SportProvider(new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'), 'tc-muster', 'TC Muster', 'Verl');
        self::assertSame([], $provider->getListedSports());
        self::assertFalse($provider->isListedSportsShown(), 'nothing shows before an admin lets it');

        $provider->setListedSports(['tennis', 'quidditch', 'tennis', 'squash']);
        self::assertSame(['tennis', 'squash'], $provider->getListedSports());

        $provider->setListedSports([]);
        self::assertSame([], $provider->getListedSports());
    }

    public function testEveryListedProviderHasAUsableEntry(): void
    {
        $towns = ['Gütersloh', 'Verl', 'Rheda-Wiedenbrück', 'Rietberg', 'Harsewinkel', 'Halle (Westf.)', 'Werther (Westf.)', 'Borgholzhausen', 'Versmold', 'Steinhagen', 'Schloß Holte-Stukenbrock', 'Langenberg', 'Herzebrock-Clarholz'];
        foreach (ListedProviders::guetersloh() as $slug => [$name, $kind, $town, $website, $sports]) {
            self::assertMatchesRegularExpression('/^[a-z0-9-]{3,}$/', $slug);
            self::assertNotSame('', $name);
            self::assertArrayHasKey($kind, SportProvider::KINDS, $slug);
            self::assertContains($town, $towns, $slug);
            self::assertTrue($website === null || preg_match('~^https?://[^/]+/$~', $website) === 1, $slug);
            self::assertNotSame([], $sports, $slug);
            foreach ($sports as $sport) {
                self::assertTrue(SportCatalog::isSport($sport), $slug.': '.$sport);
            }
        }
    }
}
