<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Api\EventNormalizer;
use App\Entity\Category;
use App\Entity\Event;
use App\Entity\Region;
use App\Entity\Source;
use App\Entity\Venue;
use App\Enum\BookingStatus;
use App\Enum\SourceType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class EventNormalizerTest extends TestCase
{
    private EventNormalizer $normalizer;
    private Region $region;

    protected function setUp(): void
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []) => $route === 'image_proxy'
                ? '/img/'.$params['id']
                : '/event/'.$params['id'].'-'.$params['slug'],
        );
        $this->normalizer = new EventNormalizer($urls);
        $this->region = new Region('guetersloh', 'dalketicker', 'Kreis Gütersloh', 'dalketicker.de');
    }

    private function event(string $startsAt = '2026-07-01 19:30', bool $factsOnly = false, bool $approved = true): Event
    {
        $source = new Source('test', 'Testquelle', SourceType::Ics, $this->region);
        $source->setFactsOnly($factsOnly);
        $source->setApprovedAt($approved ? new \DateTimeImmutable('2026-01-01') : null);

        $event = new Event('Jazz im Park', $this->berlin($startsAt), $source);
        $event->setSlug('jazz-im-park');
        $event->setDescription('<p>Erster Absatz &amp; mehr.</p><p>Zweiter<br>Absatz.</p>');
        $event->setSummary('Kurzer Teaser.');
        $event->setImageUrl('https://example.org/flyer.jpg');
        $event->setSourceUrl('https://example.org/jazz');
        (new \ReflectionProperty(Event::class, 'id'))->setValue($event, 4711);

        return $event;
    }

    private function berlin(string $when): \DateTimeImmutable
    {
        return new \DateTimeImmutable($when, new \DateTimeZone('Europe/Berlin'));
    }

    public function testExposesExactlyTheDocumentedFields(): void
    {
        $event = $this->event();
        // Internals that must never show up, whatever they contain.
        $event->setRaw(['secret' => 'upstream payload']);
        $event->setDedupKey('jazz-im-park|2026-07-01|guetersloh');
        $event->setExternalId('uid-123');

        $data = $this->normalizer->normalize($event);

        self::assertSame(
            ['id', 'title', 'url', 'start', 'end', 'allDay', 'location', 'categories', 'isCourse', 'bookingStatus',
                'price', 'organizer', 'summary', 'description', 'image', 'imageCredit', 'imageLicenseUrl', 'source'],
            array_keys($data),
        );
        self::assertSame(['name', 'url'], array_keys($data['source']));
    }

    public function testBuildsAbsoluteUrlsOnTheCanonicalHost(): void
    {
        $data = $this->normalizer->normalize($this->event());

        self::assertSame('https://dalketicker.de/event/4711-jazz-im-park', $data['url']);
        self::assertSame('https://dalketicker.de/img/4711', $data['image']);
        self::assertSame(['name' => 'Testquelle', 'url' => 'https://example.org/jazz'], $data['source']);
    }

    public function testImageCreditNamesTheSourceUnlessTheImageCarriesItsOwn(): void
    {
        $event = $this->event();
        $plain = $this->normalizer->normalize($event);
        self::assertSame('Testquelle', $plain['imageCredit']);
        self::assertNull($plain['imageLicenseUrl']);

        $event->setImageCredit('© Erika Beispiel (CC BY-NC-ND 4.0)');
        $licensed = $this->normalizer->normalize($event);
        self::assertSame('© Erika Beispiel (CC BY-NC-ND 4.0)', $licensed['imageCredit']);
        self::assertSame('https://creativecommons.org/licenses/by-nc-nd/4.0/deed.de', $licensed['imageLicenseUrl']);
        self::assertSame('© Erika Beispiel', $event->getImageCreditParts()['author']);
    }

    public function testTimedEventCarriesTheBerlinOffsetAlsoWhenStoredInUtc(): void
    {
        $event = $this->event();
        $event->setStartsAt(new \DateTimeImmutable('2026-07-01 17:30', new \DateTimeZone('UTC')));
        $event->setEndsAt($this->berlin('2026-12-01 22:00'));

        $data = $this->normalizer->normalize($event);

        self::assertSame('2026-07-01T19:30:00+02:00', $data['start']);
        self::assertSame('2026-12-01T22:00:00+01:00', $data['end']);
        self::assertFalse($data['allDay']);
    }

    public function testAllDayEventGetsDateOnlyValuesWithInclusiveEnd(): void
    {
        $event = $this->event('2026-07-03 00:00')->setAllDay(true)->setEndsAt($this->berlin('2026-07-05 00:00'));

        $data = $this->normalizer->normalize($event);

        self::assertSame('2026-07-03', $data['start']);
        self::assertSame('2026-07-05', $data['end']);
        self::assertTrue($data['allDay']);
    }

    public function testMissingEndIsNull(): void
    {
        self::assertNull($this->normalizer->normalize($this->event())['end']);
    }

    public function testDescriptionIsPlainTextWithParagraphBreaks(): void
    {
        $data = $this->normalizer->normalize($this->event());

        self::assertSame("Erster Absatz & mehr.\nZweiter\nAbsatz.", $data['description']);
        self::assertSame('Kurzer Teaser.', $data['summary']);
    }

    public function testFactsOnlySourceExposesNoCreativeContent(): void
    {
        $data = $this->normalizer->normalize($this->event(factsOnly: true));

        self::assertNull($data['description']);
        self::assertNull($data['summary']);
        self::assertNull($data['image']);
        // The facts and the link to the original stay.
        self::assertSame('Jazz im Park', $data['title']);
        self::assertSame('https://example.org/jazz', $data['source']['url']);
    }

    public function testImageNeedsARecordedPublishingPermission(): void
    {
        $data = $this->normalizer->normalize($this->event(approved: false));

        self::assertNull($data['image']);
        // Text of an own (non-facts-only) source is unaffected by the image clearance.
        self::assertNotNull($data['description']);
    }

    public function testVenueBecomesAStructuredLocation(): void
    {
        $venue = (new Venue('Stadtpark', 'Gütersloh', $this->region))
            ->setStreet('Parkstraße 1')
            ->setPostalCode('33330')
            ->setCoordinates(51.9, 8.38);
        $event = $this->event()->setVenue($venue)->setLocationText('ignoriert, sobald ein Ort aufgelöst ist');

        self::assertSame(
            ['name' => 'Stadtpark', 'street' => 'Parkstraße 1', 'postalCode' => '33330', 'city' => 'Gütersloh', 'latitude' => 51.9, 'longitude' => 8.38],
            $this->normalizer->normalize($event)['location'],
        );
    }

    public function testFreeTextLocationKeepsTheSameShape(): void
    {
        $location = $this->normalizer->normalize($this->event()->setLocationText('Irgendwo am Dalkeufer'))['location'];

        self::assertSame('Irgendwo am Dalkeufer', $location['name']);
        self::assertNull($location['city']);
        self::assertSame(['name', 'street', 'postalCode', 'city', 'latitude', 'longitude'], array_keys($location));
    }

    public function testNoLocationAtAllIsNull(): void
    {
        self::assertNull($this->normalizer->normalize($this->event())['location']);
    }

    public function testCategoriesCourseFlagAndBookingStatus(): void
    {
        $event = $this->event()
            ->addCategory((new Category('Musik', 'musik'))->setColor('#7c3aed'))
            ->setIsCourse(true)
            ->setBookingStatus(BookingStatus::FewLeft);

        $data = $this->normalizer->normalize($event);

        self::assertSame([['slug' => 'musik', 'name' => 'Musik', 'color' => '#7c3aed']], $data['categories']);
        self::assertTrue($data['isCourse']);
        self::assertSame('few_left', $data['bookingStatus']);
    }

    public function testNonHttpSourceUrlIsDropped(): void
    {
        $event = $this->event()->setSourceUrl('javascript:alert(1)');

        self::assertNull($this->normalizer->normalize($event)['source']['url']);
    }
}
