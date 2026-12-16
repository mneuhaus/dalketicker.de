<?php

declare(strict_types=1);

namespace App\Sport;

/**
 * Turns a club's web page into the plain text the sport check reads and
 * compares: navigation, scripts and form controls go, the block structure
 * stays (one line per paragraph or table row, headings marked with "## "),
 * so a training plan still reads like one. Nothing of this text is stored;
 * only its checksum is kept, to notice when a page changed.
 */
final class PageText
{
    private const DROP = [
        'script', 'style', 'noscript', 'svg', 'template', 'iframe', 'nav', 'footer',
        'input', 'select', 'option', 'button', 'textarea', 'img', 'picture', 'video',
        'audio', 'object', 'embed', 'canvas',
    ];

    private const BLOCK = [
        'p', 'div', 'li', 'section', 'article', 'table', 'tr', 'ul', 'ol', 'dl', 'dt', 'dd',
        'figure', 'figcaption', 'blockquote', 'address', 'aside', 'header', 'main',
        'details', 'summary', 'fieldset', 'form', 'pre',
    ];

    /** A page whose <main> holds less than this share of the text is read as a whole. */
    private const MAIN_MIN_SHARE = 0.3;

    private const TIME = '\d{1,2}\s?[:.]\s?\d{2}';
    private const TIME_RANGE = '/(?<![\d.:])(?:'.self::TIME.'\s*(?:Uhr\s*)?(?:-|–|—|bis)\s*'.self::TIME.'|\d{1,2}\s*(?:-|–|—|bis)\s*\d{1,2}\s*Uhr)/u';

    public static function fromHtml(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $doc = new \DOMDocument();
        // The XML declaration makes libxml read the bytes as UTF-8 whatever
        // the page's own (often missing) charset declaration says.
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$html, \LIBXML_NOERROR | \LIBXML_NOWARNING);
        $xpath = new \DOMXPath($doc);

        $drop = '//'.implode('|//', self::DROP);
        // The site header goes; a <header> inside a card or list item is that
        // card's title and stays.
        $drop .= '|//header[not(ancestor::main or ancestor::article or ancestor::section or ancestor::li)]';
        foreach (iterator_to_array($xpath->query($drop) ?: []) as $node) {
            $node->parentNode?->removeChild($node);
        }

        $body = $xpath->query('//body')->item(0) ?? $doc->documentElement;
        if ($body === null) {
            return '';
        }
        $whole = self::render($body);
        $main = $xpath->query('//main')->item(0);
        if ($main !== null) {
            $inner = self::render($main);
            if (mb_strlen($inner) >= self::MAIN_MIN_SHARE * mb_strlen($whole)) {
                return $inner;
            }
        }

        return $whole;
    }

    /** Mail addresses and phone numbers never leave the server, not even towards the model. */
    public static function redact(string $text): string
    {
        $text = preg_replace('/[A-Za-z0-9._%+-]+(?:@|\s?\(at\)\s?|\s?\[at\]\s?)[A-Za-z0-9.-]+\.[a-z]{2,}/u', '[E-Mail]', $text) ?? $text;

        // A number that starts like a German phone number and has at least
        // eight digits. Colons and dots are no separators here, so times
        // ("18.00-19.00") and dates ("01.03.2026") stay untouched.
        return preg_replace('/(?<![\d.:,])(?:\+49[\s\/-]?\(?0?\)?|\(?0)(?:[\s\/()-]{0,3}\d){7,}/u', '[Telefon]', $text) ?? $text;
    }

    public static function containsContactData(string $text): bool
    {
        return self::redact($text) !== $text;
    }

    /** How many "19:00–20:30"-style ranges the text holds: a floor for the number of training times on a page. */
    public static function timeRangeCount(string $text): int
    {
        return (int) preg_match_all(self::TIME_RANGE, $text);
    }

    public static function hasTime(string $text): bool
    {
        return preg_match('/(?<![\d.:])(?:'.self::TIME.'(?![\d.])|\d{1,2}\s*Uhr)/u', $text) === 1;
    }

    /** Whether the text names this time of day ("19:00", "19.00", "19 Uhr", "19-20 Uhr"). */
    public static function mentionsTime(string $text, int $minuteOfDay): bool
    {
        $hour = intdiv($minuteOfDay, 60);
        $minute = $minuteOfDay % 60;
        $patterns = [sprintf('(?<![\d.:])0?%d\s?[:.]\s?%02d(?!\d)', $hour, $minute)];
        if ($minute === 0) {
            $patterns[] = sprintf('(?<![\d.:])0?%d\s*(?:Uhr|h\b)', $hour);
            $patterns[] = sprintf('(?<![\d.:])0?%d\s*(?:-|–|—|bis)\s*\d{1,2}(?:\s?[:.]\s?\d{2})?\s*(?:Uhr|h\b)', $hour);
        }

        return preg_match('/'.implode('|', $patterns).'/u', $text) === 1;
    }

    /**
     * Cuts a long text into parts of at most $maxChars, at headings where
     * there are any, otherwise between paragraphs. Each later part is told
     * the heading it stands under.
     *
     * @return list<array{context: string, body: string}>
     */
    public static function parts(string $text, int $maxChars): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        if (mb_strlen($text) <= $maxChars) {
            return [['context' => '', 'body' => $text]];
        }

        $parts = [];
        $current = '';
        $heading = '';
        $context = '';
        foreach (preg_split('/\n{2,}/u', $text) ?: [] as $paragraph) {
            $isHeading = str_starts_with($paragraph, '## ');
            $tooLong = mb_strlen($current) + mb_strlen($paragraph) + 2 > $maxChars;
            // Break early at a heading once the part is half full: a section
            // read in one piece beats a part filled to the brim.
            if ($current !== '' && ($tooLong || ($isHeading && mb_strlen($current) > $maxChars / 2))) {
                $parts[] = ['context' => $context, 'body' => $current];
                $current = '';
                $context = $isHeading ? '' : $heading;
            }
            if ($isHeading) {
                $heading = $paragraph;
            }
            $current .= ($current === '' ? '' : "\n\n").$paragraph;
        }
        if ($current !== '') {
            $parts[] = ['context' => $context, 'body' => $current];
        }

        return $parts;
    }

    private static function render(\DOMNode $root): string
    {
        $out = '';
        self::walk($root, $out);

        $out = preg_replace('/[ \t\x{00A0}]+/u', ' ', $out) ?? $out;
        $out = preg_replace('/ ?\n ?/u', "\n", $out) ?? $out;
        $out = preg_replace('/\n{3,}/u', "\n\n", $out) ?? $out;

        return trim($out);
    }

    private static function walk(\DOMNode $node, string &$out): void
    {
        if ($node instanceof \DOMText) {
            $out .= preg_replace('/\s+/u', ' ', (string) $node->nodeValue);

            return;
        }
        if (!$node instanceof \DOMElement) {
            return;
        }

        $tag = strtolower($node->nodeName);
        $isHeading = preg_match('/^h[1-6]$/', $tag) === 1;
        if ($isHeading) {
            $out .= "\n\n## ";
        } elseif ($tag === 'td' || $tag === 'th') {
            $out .= ' | ';
        } elseif ($tag === 'br' || \in_array($tag, self::BLOCK, true)) {
            $out .= "\n";
        }

        foreach ($node->childNodes as $child) {
            self::walk($child, $out);
        }

        if ($isHeading) {
            $out .= "\n\n";
        } elseif (\in_array($tag, self::BLOCK, true)) {
            $out .= "\n";
        }
    }
}
