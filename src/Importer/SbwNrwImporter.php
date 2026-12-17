<?php

declare(strict_types=1);

namespace App\Importer;

use App\Entity\Source;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Sport courses of a branch of the SportBildungswerk NRW (the education arm
 * of the sport federations; the Gütersloh branch belongs to the district
 * sport federation). Every course becomes one event at its first session.
 *
 * The site lists its courses ten to a page and fetches the further pages
 * through an interface its robots.txt closes (/api/). That interface is not
 * used. What is read instead are the category pages the branch's sitemap
 * names ("…/sportkurse/fitness/zumba"): each shows its first ten courses in
 * the page itself, and between them they reach most of the programme. A
 * category with more than ten courses is read in part only, so this source
 * does not carry the whole programme.
 *
 * Only facts are taken from a course page: name, sessions, hall, fee. The
 * course text and the name of the instructor are not.
 */
#[AutoconfigureTag('app.source_importer')]
final class SbwNrwImporter implements SourceImporter
{
    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const COURSE_LINK = '~/sportkurse/kurs/(\d+-\d+-\d+)~';
    private const MAX_COURSES = 400;
    private const WEEKDAYS = [1 => 'montags', 'dienstags', 'mittwochs', 'donnerstags', 'freitags', 'samstags', 'sonntags'];

    private bool $asked = false;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        /** Pause between two requests, so a run is a slow trickle and not a burst. */
        private readonly int $pauseMicroseconds = 700_000,
    ) {
    }

    public static function getKey(): string
    {
        return 'sbw_nrw';
    }

    public function import(Source $source): iterable
    {
        $listUrl = rtrim((string) $source->getUrl(), '/');
        $config = $source->getConfig();
        $sitemap = $config['sitemap'] ?? null;
        if ($listUrl === '' || !\is_string($sitemap) || $sitemap === '') {
            throw new \RuntimeException('sbw_nrw source needs a URL and a "sitemap" in its config.');
        }
        $origin = (string) preg_replace('~^(https?://[^/]+).*$~', '$1', $listUrl);

        $numbers = [];
        foreach ($this->categoryUrls($listUrl, $this->fetch($sitemap)) as $i => $categoryUrl) {
            // The list page itself must answer; a single category may be gone.
            $html = $i === 0 ? $this->fetch($categoryUrl) : $this->tryFetch($categoryUrl);
            if ($html !== null && preg_match_all(self::COURSE_LINK, $html, $m) > 0) {
                $numbers += array_fill_keys($m[1], true);
            }
        }
        if ($numbers === []) {
            throw new \RuntimeException(sprintf('No course found on %s: the site was probably rebuilt.', $listUrl));
        }

        $failed = 0;
        $organizer = \is_string($config['organizer'] ?? null) ? $config['organizer'] : $source->getName();
        foreach (\array_slice(array_keys($numbers), 0, self::MAX_COURSES) as $number) {
            $url = $origin.'/sportkurse/kurs/'.$number;
            $html = $this->tryFetch($url);
            $event = $html !== null ? $this->course($html, $url, (string) $number, $organizer) : null;
            if ($event === null) {
                ++$failed;
                continue;
            }
            yield $event;
        }
        if ($failed > 0) {
            $this->logger->warning(sprintf('sbw_nrw: %d of %d course pages could not be read and are left out of this run.', $failed, \count($numbers)));
        }
        if ($failed * 2 > \count($numbers)) {
            throw new \RuntimeException(sprintf('%d of %d course pages could not be read.', $failed, \count($numbers)));
        }
    }

    /**
     * The list page and the category pages below it, as the sitemap names them.
     *
     * @return list<string>
     */
    private function categoryUrls(string $listUrl, string $sitemapXml): array
    {
        $urls = [$listUrl => true];
        if (preg_match_all('~<loc>\s*([^<\s]+)\s*</loc>~', $sitemapXml, $m) > 0) {
            foreach ($m[1] as $loc) {
                $loc = rtrim(html_entity_decode($loc), '/');
                if (str_starts_with($loc, $listUrl.'/')) {
                    $urls[$loc] = true;
                }
            }
        }

        return array_keys($urls);
    }

    private function course(string $html, string $url, string $number, string $organizer): ?ImportedEvent
    {
        $crawler = new Crawler($html);
        $heading = $crawler->filter('h1');
        $title = $heading->count() > 0 ? self::clean($heading->first()->text('')) : '';
        $sessions = $this->sessions($crawler);
        if ($title === '' || $sessions === []) {
            return null;
        }
        $first = $sessions[0];

        return new ImportedEvent(
            title: $title,
            startsAt: $first['start'],
            endsAt: $first['end'],
            description: self::summary($sessions),
            venueName: $first['venue'],
            city: $first['city'],
            locationText: implode(', ', array_filter([$first['venue'], $first['street'], $first['cityLine']])) ?: null,
            categorySlug: 'sport',
            sourceUrl: $url,
            price: preg_match('~(\d+(?:[.,]\d{2})?)\s*€\s*Kursgebühr~u', $crawler->text('', true), $m) === 1 ? $m[1].' €' : null,
            organizer: $organizer,
            externalId: $number,
            raw: ['sessions' => \count($sessions), 'last' => $sessions[\count($sessions) - 1]['start']->format('Y-m-d')],
            isCourse: true,
        );
    }

    /**
     * The sessions of a course in order. The page lists them by month, each
     * month a group of dates with the hall they share.
     *
     * @return list<array{start: \DateTimeImmutable, end: ?\DateTimeImmutable, venue: ?string, street: ?string, cityLine: ?string, city: ?string}>
     */
    private function sessions(Crawler $crawler): array
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $sessions = [];
        $crawler->filter('.appointment-list__group')->each(function (Crawler $group) use (&$sessions, $tz): void {
            $text = static fn (string $selector): ?string => $group->filter($selector)->count() > 0 ? (self::clean($group->filter($selector)->first()->text('')) ?: null) : null;
            $cityLine = $text('.contact-address__postalCode-city');
            $place = [
                'venue' => $text('.appointment-list__name'),
                'street' => $text('.contact-address__street'),
                'cityLine' => $cityLine,
                'city' => $cityLine !== null ? (trim((string) preg_replace('~^\d{5}\s*~', '', $cityLine)) ?: null) : null,
            ];
            $group->filter('.appointment-list__date')->each(static function (Crawler $date) use (&$sessions, $tz, $place): void {
                // clean() first: the page puts no-break spaces around the dash.
                if (preg_match('~(\d{1,2})\.(\d{1,2})\.(\d{4}),\s*(\d{1,2}):(\d{2})(?:\s*[-–]\s*(\d{1,2}):(\d{2}))?~u', self::clean($date->text('')), $m) !== 1) {
                    return;
                }
                $start = SafeDate::create((int) $m[3], (int) $m[2], (int) $m[1], (int) $m[4], (int) $m[5], $tz);
                if ($start === null) {
                    return;
                }
                $end = isset($m[6]) ? SafeDate::create((int) $m[3], (int) $m[2], (int) $m[1], (int) $m[6], (int) $m[7], $tz) : null;
                $sessions[$start->format('Y-m-d H:i')] ??= ['start' => $start, 'end' => $end !== null && $end > $start ? $end : null] + $place;
            });
        });
        ksort($sessions);

        return array_values($sessions);
    }

    /**
     * What the course is in one line of facts: "11 Termine, montags
     * 17:00–18:00 Uhr, bis 05.07.2027."
     *
     * @param non-empty-list<array{start: \DateTimeImmutable, end: ?\DateTimeImmutable, venue: ?string, street: ?string, cityLine: ?string, city: ?string}> $sessions
     */
    private static function summary(array $sessions): string
    {
        $first = $sessions[0];
        $last = $sessions[\count($sessions) - 1];
        $days = array_unique(array_map(static fn (array $s): string => $s['start']->format('N'), $sessions));
        $time = $first['start']->format('H:i').($first['end'] !== null ? '–'.$first['end']->format('H:i') : '').' Uhr';
        if (\count($sessions) === 1) {
            return 'Einzeltermin, '.$time.'.';
        }

        return sprintf(
            'Kurs mit %d Terminen, %s%s, bis %s.',
            \count($sessions),
            \count($days) === 1 ? self::WEEKDAYS[(int) $days[0]].' ' : '',
            $time,
            $last['start']->format('d.m.Y'),
        );
    }

    private function fetch(string $url): string
    {
        $html = $this->tryFetch($url);
        if ($html === null) {
            throw new \RuntimeException(sprintf('%s could not be read.', $url));
        }

        return $html;
    }

    private function tryFetch(string $url): ?string
    {
        if ($this->asked && $this->pauseMicroseconds > 0) {
            usleep($this->pauseMicroseconds);
        }
        $this->asked = true;

        try {
            $response = $this->http->request('GET', $url, ['headers' => ['User-Agent' => self::USER_AGENT], 'timeout' => 30, 'max_duration' => 60]);

            return $response->getStatusCode() === 200 ? $response->getContent() : null;
        } catch (ExceptionInterface) {
            return null;
        }
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text)));
    }
}
