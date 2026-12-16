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
        'script', 'style', 'noscript', 'svg', 'template', 'iframe', 'nav',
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

    /** Words a page puts in front of a person: "Übungsleiterin", "Trainer", "Kursleitung" … */
    private const CONTACT_LABEL = '(?:Übungsleiter|Trainer|Ansprechpartner|Organisator|Kursleiter|Abteilungsleiter|Gruppenleiter|Leiter)(?:[\/*:_]?in(?:nen)?)?|Ansprechperson|(?:Kurs|Abteilungs|Übungs|Gruppen)?leitung|Kontakt';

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
        // The footer goes too, unless the club keeps its training times there:
        // some site builders leave no other place for a block that is meant to
        // show on every page.
        foreach (iterator_to_array($xpath->query('//footer') ?: []) as $footer) {
            if (!self::carriesTrainingTimes($footer->textContent)) {
                $footer->parentNode?->removeChild($footer);
            }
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

    /**
     * Mail addresses, phone numbers and the people a page names as contacts
     * never leave the server, not even towards the model.
     */
    public static function redact(string $text): string
    {
        $text = preg_replace('/[A-Za-z0-9._%+-]+(?:@|\s?\(at\)\s?|\s?\[at\]\s?)[A-Za-z0-9.-]+\.[a-z]{2,}/u', '[E-Mail]', $text) ?? $text;

        // A number that starts like a German phone number and has at least
        // eight digits. Colons and dots are no separators here, so times
        // ("18.00-19.00") and dates ("01.03.2026") stay untouched.
        $text = preg_replace('/(?<![\d.:,])(?:\+49[\s\/-]?\(?0?\)?|\(?0)(?:[\s\/()-]{0,3}\d){7,}/u', '[Telefon]', $text) ?? $text;

        return self::redactNames($text);
    }

    /**
     * Whether a short text read from a page still carries something personal:
     * a phone number, a mail address, a redaction mark or a "Frau Beispiel".
     */
    public static function containsContactData(string $text): bool
    {
        return preg_match('/\[(?:Telefon|E-Mail|Name|Kontakt)\]|\b(?:Frau|Herrn?)\s+\p{Lu}\p{Ll}+/u', $text) === 1 || self::redact($text) !== $text;
    }

    /**
     * Whether a remark reads as if it named someone ("Kurse von Erika
     * Beispiel ausgebucht"). A guess that errs on the careful side: good
     * enough to drop a remark, not to drop an offer.
     */
    public static function seemsToNameAPerson(string $text): bool
    {
        return preg_match('/\b(?:von|bei|mit|durch|über)\s+\p{Lu}\p{Ll}+\s+\p{Lu}\p{Ll}{2,}(?![\p{Ll}-])/u', $text) === 1;
    }

    /**
     * Takes out the people a training page names where it says so itself: the
     * line under "Übungsleiter", the text after "Trainer:", the cells of a
     * table column headed "Ansprechpartner". Whoever was named there is then
     * taken out of the rest of the text as well.
     */
    private static function redactNames(string $text): string
    {
        $label = self::CONTACT_LABEL;
        $names = [];
        $columns = [];
        $afterLabel = false;
        $lines = explode("\n", $text);
        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (str_starts_with($trimmed, '|')) {
                $cells = explode('|', $line);
                $heads = [];
                foreach ($cells as $index => $cell) {
                    if (preg_match('/^\s*(?:'.$label.'|Telefon|Tel\.?|Mobil|Handy|E-?Mail)\s*:?\s*$/iu', $cell) === 1) {
                        $heads[] = $index;
                    }
                }
                if ($heads !== []) {
                    $columns = $heads; // a head row: these columns hold people or how to reach them

                    continue;
                }
                foreach ($columns as $index) {
                    if (isset($cells[$index]) && trim($cells[$index]) !== '') {
                        $names[] = $cells[$index];
                        $cells[$index] = ' [Name] ';
                    }
                }
                $lines[$i] = implode('|', $cells);
                $afterLabel = false;

                continue;
            }
            $columns = [];

            // The line under a bare "Übungsleiter" is that person, unless it is
            // plainly part of the schedule.
            if ($afterLabel && mb_strlen($trimmed) <= 120 && !str_starts_with($trimmed, '## ') && !self::hasTime($trimmed)) {
                $names[] = $trimmed;
                $lines[$i] = '[Kontakt]';
                $afterLabel = false;

                continue;
            }
            $afterLabel = preg_match('/^(?:'.$label.')\s*:?$/iu', $trimmed) === 1;
            if (!$afterLabel && preg_match('/^((?:'.$label.')\s*:\s*)(.+)$/iu', $trimmed, $m) === 1) {
                $names[] = $m[2];
                $lines[$i] = $m[1].'[Name]';
            }
        }
        $text = implode("\n", $lines);

        // "Vorname Nachname" as found above, wherever else the page uses it.
        $people = [];
        foreach ($names as $found) {
            if (preg_match_all('/\p{Lu}[\p{L}\'’]+(?:-\p{Lu}[\p{L}\'’]+)?(?:\s+(?:von|van|de|zu)\b)?(?:\s+\p{Lu}[\p{L}\'’]+(?:-\p{Lu}[\p{L}\'’]+)?){1,2}/u', $found, $m) > 0) {
                foreach ($m[0] as $person) {
                    $people[$person] = true;
                }
            }
        }
        foreach (array_keys($people) as $person) {
            $text = str_replace($person, '[Name]', $text);
        }

        return $text;
    }

    /** A time range next to a weekday: a plan, not an address or a copyright line. */
    private static function carriesTrainingTimes(string $text): bool
    {
        return self::timeRangeCount($text) > 0
            && preg_match('/\b(?:montag|dienstag|mittwoch|donnerstag|freitag|samstag|sonnabend|sonntag|mo|di|mi|do|fr|sa|so)s?\b/iu', $text) === 1;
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
