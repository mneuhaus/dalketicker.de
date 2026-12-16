<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\ImportedEvent;
use App\Importer\KulturigImporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class KulturigImporterTest extends TestCase
{
    public function testTakesTheWidestRenditionOfTheListImage(): void
    {
        $event = $this->import($this->item(<<<'HTML'
            <picture>
              <source srcset="/fileadmin/x/abend_small.jpg" media="(max-width: 349px)">
              <source srcset="/fileadmin/x/abend_wide.jpg" media="(min-width: 1400px)">
              <source srcset="/fileadmin/x/abend_mid.jpg" media="(min-width: 768px)">
              <img src="/fileadmin/x/abend_img.jpg" alt="">
            </picture>
            HTML))[0];

        self::assertSame('Ein Abend im Park', $event->title);
        self::assertSame('2027-03-12 20:00', $event->startsAt->format('Y-m-d H:i'));
        self::assertSame('https://www.kulturig.de/fileadmin/x/abend_wide.jpg', $event->imageUrl);
        self::assertNull($event->imageCredit);
    }

    public function testFallsBackToThePlainImageAndReadsACaption(): void
    {
        $event = $this->import($this->item('<img src="/fileadmin/x/abend_img.jpg" alt=""><figcaption>Foto: Erika Beispiel</figcaption>'))[0];

        self::assertSame('https://www.kulturig.de/fileadmin/x/abend_img.jpg', $event->imageUrl);
        self::assertSame('Erika Beispiel', $event->imageCredit);
    }

    public function testAnItemWithoutImageHasNone(): void
    {
        self::assertNull($this->import($this->item(''))[0]->imageUrl);
    }

    private function item(string $image): string
    {
        return <<<HTML
            <ul><li class="cyt-eventcalendar-list-item">
              <a href="/events-tickets/eventkalender/event/ein-abend-im-park-1.html" class="cyt-eventcalendar-list-item-image">{$image}</a>
              <div class="cyt-eventcalendar-list-item-content">
                <div class="date">Fr. 12.03.27</div>
                <div class="cyt-eventcalendar-list-general-item-artist">Musterband</div>
                <div class="cyt-eventcalendar-list-general-item-title">Ein Abend im Park</div>
                <div class="wrapper-times">Beginn: 20:00 Uhr</div>
              </div>
            </li></ul>
            HTML;
    }

    /** @return list<ImportedEvent> */
    private function import(string $html): array
    {
        $source = new Source('kulturig', 'kulturig e.V.', SourceType::Html, new Region('gt', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));

        return iterator_to_array((new KulturigImporter(new MockHttpClient([new MockResponse($html)])))->import($source), false);
    }
}
