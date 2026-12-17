<?php

declare(strict_types=1);

namespace App\Sport;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\UriResolver;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches what a provider publishes about its training times and hands it
 * back as text: an HTML page, a PDF plan, or a page plus the documents it
 * links (a plan whose file name changes with every edition, a list spread
 * over several pages). It asks politely, under the ticker's own name, and
 * stops at the first refusal; a blocked page is reported, never worked around.
 */
final class SportPageFetcher
{
    public const FOLLOW_FIRST = 'first';
    public const FOLLOW_ALL = 'all';

    private const USER_AGENT = 'Dalketicker/1.0 (+https://dalketicker.de)';
    private const MAX_BYTES = 8_000_000;
    private const MAX_FOLLOWED = 12;
    private const PAUSE_MICROSECONDS = 500_000;

    /** The host asked last: a club with twenty pages gets them one at a time, not in a burst. */
    private ?string $lastHost = null;

    public function __construct(private readonly HttpClientInterface $http)
    {
    }

    /**
     * @param string|null $followPattern regular expression (without delimiters) for links to read
     *                                   along with the page; the first match replaces the page
     *                                   ({@see self::FOLLOW_FIRST}) or all matches are read after it
     *                                   ({@see self::FOLLOW_ALL})
     *
     * @return list<array{url: string, text: string, rawTimeRanges: int}> the documents in reading order
     *
     * @throws \RuntimeException when a document cannot be read or the link rule finds nothing
     */
    public function read(string $url, ?string $followPattern = null, string $followMode = self::FOLLOW_ALL): array
    {
        [$body, $isPdf] = $this->get($url);
        if ($followPattern === null || $followPattern === '') {
            return [$this->document($url, $body, $isPdf)];
        }
        if ($isPdf) {
            throw new \RuntimeException(sprintf('%s ist ein PDF, die Link-Regel braucht eine HTML-Seite.', $url));
        }

        $links = $this->links($url, $body, $followPattern);
        if ($links === []) {
            // The rule is all that leads to the plan. Nothing found means the
            // page was rebuilt, not that the provider offers nothing.
            throw new \RuntimeException(sprintf('Die Link-Regel "%s" findet auf %s nichts mehr.', $followPattern, $url));
        }

        $documents = [];
        if ($followMode === self::FOLLOW_FIRST) {
            $links = \array_slice($links, 0, 1);
        } else {
            $documents[] = $this->document($url, $body, false);
        }
        foreach ($links as $link) {
            [$linkedBody, $linkedIsPdf] = $this->get($link);
            $documents[] = $this->document($link, $linkedBody, $linkedIsPdf);
        }

        return $documents;
    }

    /**
     * One checksum over everything read, to notice a change without keeping
     * the text. It ignores the order of the lines: some sites hand out the
     * rows of the same plan in a different order on every request, and a list
     * spread over several pages shifts entries from one page to the next.
     *
     * @param list<array{url: string, text: string, rawTimeRanges: int}> $documents
     */
    public static function checksum(array $documents): string
    {
        $lines = [];
        foreach ($documents as $document) {
            foreach (explode("\n", $document['text']) as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }
        sort($lines, \SORT_STRING);

        return hash('sha256', implode("\n", $lines));
    }

    /** @return array{0: string, 1: bool} body and whether it is a PDF */
    private function get(string $url): array
    {
        $host = parse_url($url, \PHP_URL_HOST);
        $host = \is_string($host) ? $host : null;
        if ($host !== null && $host === $this->lastHost) {
            usleep(self::PAUSE_MICROSECONDS);
        }
        $this->lastHost = $host;

        try {
            $response = $this->http->request('GET', $url, [
                'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'text/html,application/pdf;q=0.9,*/*;q=0.5'],
                'timeout' => 30,
                'max_duration' => 90,
                'max_redirects' => 5,
            ]);
            $status = $response->getStatusCode();
            if ($status !== 200) {
                throw new \RuntimeException(sprintf('%s antwortet mit HTTP %d.', $url, $status));
            }
            $body = $response->getContent();
            $type = $response->getHeaders()['content-type'][0] ?? '';
        } catch (ExceptionInterface $e) {
            throw new \RuntimeException(sprintf('%s ist nicht erreichbar: %s', $url, $e->getMessage()), 0, $e);
        }

        if (\strlen($body) > self::MAX_BYTES) {
            throw new \RuntimeException(sprintf('%s ist zu groß (%d Bytes).', $url, \strlen($body)));
        }

        return [$body, str_contains(strtolower($type), 'pdf') || str_starts_with($body, '%PDF')];
    }

    /** @return array{url: string, text: string, rawTimeRanges: int} */
    private function document(string $url, string $body, bool $isPdf): array
    {
        if ($isPdf) {
            $text = $this->pdfText($url, $body);

            return ['url' => $url, 'text' => $text, 'rawTimeRanges' => PageText::timeRangeCount($text)];
        }

        return [
            'url' => $url,
            'text' => PageText::fromHtml($body),
            // What the untouched page holds: a far lower count in the cleaned
            // text means the cleaning cut training times away.
            'rawTimeRanges' => PageText::timeRangeCount(html_entity_decode(strip_tags($body))),
        ];
    }

    /** @return list<string> absolute URLs on the page's own host that match the rule, in page order */
    private function links(string $url, string $html, string $pattern): array
    {
        $regex = '~'.str_replace('~', '\~', $pattern).'~iu';
        if (@preg_match($regex, '') === false) {
            throw new \RuntimeException(sprintf('Die Link-Regel "%s" ist kein gültiger Ausdruck.', $pattern));
        }

        $host = parse_url($url, \PHP_URL_HOST);
        $crawler = new Crawler($html);
        // A page may set its own base for relative links (<base href>).
        $base = $crawler->filter('base[href]');
        $baseUrl = $base->count() > 0 ? UriResolver::resolve(trim((string) $base->first()->attr('href')), $url) : $url;

        $links = [];
        foreach ($crawler->filter('a[href]') as $anchor) {
            $href = $anchor instanceof \DOMElement ? trim($anchor->getAttribute('href')) : '';
            if ($href === '' || str_starts_with($href, '#')) {
                continue;
            }
            $absolute = preg_replace('/#.*$/', '', UriResolver::resolve($href, $baseUrl)) ?? '';
            if ($absolute === $url || parse_url($absolute, \PHP_URL_HOST) !== $host || preg_match($regex, $absolute) !== 1) {
                continue;
            }
            $links[$absolute] = true;
        }

        return \array_slice(array_keys($links), 0, self::MAX_FOLLOWED);
    }

    private function pdfText(string $url, string $pdf): string
    {
        $file = tempnam(sys_get_temp_dir(), 'sportpdf');
        if ($file === false) {
            throw new \RuntimeException('Keine temporäre Datei für das PDF.');
        }
        try {
            file_put_contents($file, $pdf);
            // -layout keeps the columns of a plan next to each other.
            $pages = explode("\f", $this->poppler($url, ['pdftotext', '-layout', '-enc', 'UTF-8', $file, '-']));
            foreach ($pages as $i => $page) {
                // A page with the weekdays in a row may be a hall plan drawn
                // as a table: that is read from its ruling, not from its text.
                if (preg_match_all('/\b(?:Montag|Dienstag|Mittwoch|Donnerstag|Freitag)\b/u', $page) >= 5) {
                    $pages[$i] = $this->hallPlan($url, $file, $i + 1) ?? $page;
                }
            }

            return trim(preg_replace('/\n{3,}/', "\n\n", implode("\n\n", $pages)) ?? '');
        } finally {
            @unlink($file);
        }
    }

    /** One page of a PDF as a hall plan ({@see RuledTable}); null when it is none. */
    private function hallPlan(string $url, string $file, int $page): ?string
    {
        $drawing = $file.'.svg';
        try {
            $boxes = $this->poppler($url, ['pdftotext', '-bbox', '-enc', 'UTF-8', '-f', (string) $page, '-l', (string) $page, $file, '-']);
            $this->poppler($url, ['pdftocairo', '-svg', '-f', (string) $page, '-l', (string) $page, $file, $drawing]);
            preg_match_all('~<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">(.*?)</word>~s', $boxes, $found, \PREG_SET_ORDER);
            $words = array_map(static fn (array $w): array => [
                'x1' => (float) $w[1], 'y1' => (float) $w[2], 'x2' => (float) $w[3], 'y2' => (float) $w[4],
                'text' => html_entity_decode($w[5], \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
            ], $found);

            $svg = (string) @file_get_contents($drawing);

            // Drawn as a grid of days and hours, or written as a list of time slots.
            return RuledTable::hallPlan($svg, $words) ?? SlotList::hallPlan($words, RuledTable::columnEdges($svg));
        } catch (\RuntimeException) {
            // The page stays what it was: plain text.
            return null;
        } finally {
            @unlink($drawing);
        }
    }

    /** @param list<string> $command */
    private function poppler(string $url, array $command): string
    {
        $process = new Process($command);
        $process->setTimeout(60);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf('PDF %s lässt sich nicht lesen (%s: %s).', $url, $command[0], trim($process->getErrorOutput()) ?: 'nicht installiert?'));
        }

        return $process->getOutput();
    }
}
