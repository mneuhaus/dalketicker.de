<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Event;
use App\Entity\Region;
use App\Entity\Source;
use App\Entity\Venue;
use App\Enum\SourceType;
use PHPUnit\Framework\TestCase;

final class EventTest extends TestCase
{
    public function testThePlaceIsVenueAndTown(): void
    {
        self::assertSame('Rathaus · Verl', $this->eventAt('Rathaus', 'Verl')->getDisplayLocation());
    }

    public function testAPlaceKnownOnlyByItsTownNamesTheTownOnce(): void
    {
        self::assertSame('Verl', $this->eventAt('Verl', 'Verl')->getDisplayLocation());
    }

    public function testWithoutAVenueTheLocationTextIsThePlace(): void
    {
        $event = $this->event();
        $event->setLocationText('33415 Verl');

        self::assertSame('33415 Verl', $event->getDisplayLocation());
    }

    private function eventAt(string $venueName, string $city): Event
    {
        $event = $this->event();
        $event->setVenue(new Venue($venueName, $city, $event->getSource()->getRegion()));

        return $event;
    }

    private function event(): Event
    {
        $region = new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de');

        return new Event('Konzert', new \DateTimeImmutable('2031-06-14 20:00'), new Source('test', 'Test', SourceType::Manual, $region));
    }
}
