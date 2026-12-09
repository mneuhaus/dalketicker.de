<?php

declare(strict_types=1);

namespace App\Tests\Importer;

use App\Entity\Region;
use App\Entity\Source;
use App\Enum\SourceType;
use App\Importer\ImportedEvent;
use App\Importer\WpEventManagerImporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class WpEventManagerImporterTest extends TestCase
{
    /** @return list<ImportedEvent> */
    private function import(string $body): array
    {
        $source = new Source('jazz', 'Jazzclub', SourceType::Rss, new Region('guetersloh', 'Dalketicker', 'Kreis Gütersloh', 'dalketicker.de'));
        $source->setUrl('https://example.org/?feed=event_feed');
        $source->setConfig(['city' => 'Harsewinkel', 'venue' => 'Jazzclub', 'category' => 'musik']);

        return iterator_to_array((new WpEventManagerImporter(new MockHttpClient([new MockResponse($body)])))->import($source), false);
    }

    private function feed(string $items): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"'
            .' xmlns:content="http://purl.org/rss/1.0/modules/content/"'
            .' xmlns:event_listing="https://example.org"><channel>'.$items.'</channel></rss>';
    }

    private function item(string $title, string $start, string $extra = ''): string
    {
        return '<item><title>'.$title.'</title><link>https://example.org/veranstaltung/'.md5($title.$start).'/</link>'
            .'<guid isPermaLink="false">https://example.org/?p='.crc32($title.$start).'</guid>'
            .'<content:encoded><![CDATA[<p>Ein Abend mit <em>Swing</em>.</p><img src="https://example.org/band.jpg">]]></content:encoded>'
            .'<event_listing:location>Jazzclub Musterstadt</event_listing:location>'
            .'<event_listing:start_date>'.$start.'</event_listing:start_date>'.$extra.'</item>';
    }

    public function testReadsTheStartFromTheNamespacedElement(): void
    {
        $start = (new \DateTimeImmutable('+30 days', new \DateTimeZone('Europe/Berlin')))->setTime(19, 0);

        $events = $this->import($this->feed($this->item('Trio Blau &amp; Gäste', $start->format('Y-m-d H:i:s'))));

        self::assertCount(1, $events);
        self::assertSame('Trio Blau & Gäste', $events[0]->title);
        self::assertSame($start->format('Y-m-d H:i e'), $events[0]->startsAt->format('Y-m-d H:i e'));
        self::assertFalse($events[0]->allDay);
        self::assertSame('Jazzclub', $events[0]->venueName);
        self::assertSame('Harsewinkel', $events[0]->city);
        self::assertSame('musik', $events[0]->categorySlug);
        self::assertSame('https://example.org/band.jpg', $events[0]->imageUrl);
        self::assertStringContainsString('<em>Swing</em>', (string) $events[0]->description);
        self::assertNull($events[0]->price);
    }

    public function testPastItemsAreDropped(): void
    {
        $future = (new \DateTimeImmutable('+3 days'))->format('Y-m-d 19:00:00');

        $events = $this->import($this->feed($this->item('Vorbei', '2020-01-01 19:00:00').$this->item('Kommt noch', $future)));

        self::assertSame(['Kommt noch'], array_map(static fn (ImportedEvent $e) => $e->title, $events));
    }

    public function testTwoDatesOfOneBandStayTwoEvents(): void
    {
        $day = new \DateTimeImmutable('+10 days');

        $events = $this->import($this->feed(
            $this->item('Quintett', $day->format('Y-m-d 19:00:00')).$this->item('Quintett', $day->modify('+1 day')->format('Y-m-d 12:00:00')),
        ));

        self::assertCount(2, $events);
        self::assertNotSame($events[0]->externalId, $events[1]->externalId);
    }

    public function testFreeEntryIsTheOnlyPriceShown(): void
    {
        $future = (new \DateTimeImmutable('+3 days'))->format('Y-m-d 11:00:00');

        $events = $this->import($this->feed(
            $this->item('Jam', $future, '<event_listing:ticket_price>Kostenlos</event_listing:ticket_price>')
            .$this->item('Konzert', $future, '<event_listing:ticket_price>Kostenpflichtig</event_listing:ticket_price>'),
        ));

        self::assertSame('Eintritt frei', $events[0]->price);
        self::assertNull($events[1]->price);
    }

    public function testAPlainBlogFeedThrowsInsteadOfYieldingNothing(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->import('<?xml version="1.0"?><rss version="2.0"><channel><item><title>Blogpost</title></item></channel></rss>');
    }
}
