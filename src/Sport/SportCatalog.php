<?php

declare(strict_types=1);

namespace App\Sport;

/**
 * The sports the sport section knows, sorted into groups. Clubs name the same
 * thing in dozens of ways ("Wirbelsäulengymnastik", "Rückenfit", "Rücken"), so
 * every offer is filed under one sport from this list; whatever fits nowhere
 * goes to {@see self::OTHER} and keeps its own wording as a label. The list
 * lives in code on purpose: it is small, changes with a release and needs no
 * seeding. Each group has an icon in templates/sport/_group_icon.html.twig.
 */
final class SportCatalog
{
    public const OTHER = 'sonstiges';
    public const OTHER_GROUP = 'weitere';

    /**
     * group slug => [label, [sport slug => [label, other names…]]]
     *
     * @var array<string, array{0: string, 1: array<string, list<string>>}>
     */
    private const GROUPS = [
        'ball' => ['Ballsport', [
            'fussball' => ['Fußball', 'Walking Football', 'Futsal', 'Minikicker', 'Bambini'],
            'handball' => ['Handball'],
            'basketball' => ['Basketball'],
            'volleyball' => ['Volleyball', 'Beachvolleyball', 'Mixed-Volleyball'],
            'hockey' => ['Hockey', 'Floorball', 'Unihockey', 'Einradhockey', 'Skaterhockey'],
            'football' => ['American Football', 'Flag Football', 'Rugby', 'Baseball'],
            'frisbee' => ['Ultimate Frisbee', 'Frisbee', 'Ultimate'],
            'ballspiele' => ['Ballspiele', 'Ballschule', 'Ballspielgruppe', 'Völkerball', 'Faustball', 'Prellball'],
        ]],
        'rueckschlag' => ['Tennis & Rückschlag', [
            'tennis' => ['Tennis'],
            'tischtennis' => ['Tischtennis'],
            'badminton' => ['Badminton', 'Federball'],
            'squash' => ['Squash', 'Padel'],
            'pickleball' => ['Pickleball'],
        ]],
        'turnen' => ['Turnen & Gymnastik', [
            'kinderturnen' => ['Kinderturnen', 'Eltern-Kind-Turnen', 'Mutter-Kind-Turnen', 'Kleinkinderturnen', 'Purzelturnen', 'Turnzwerge', 'Krabbelgruppe', 'Psychomotorik'],
            'turnen' => ['Turnen', 'Gerätturnen', 'Geräteturnen', 'Kunstturnen', 'Leistungsturnen'],
            'gymnastik' => ['Gymnastik', 'Damengymnastik', 'Herrengymnastik', 'Funktionsgymnastik', 'Rhythmische Sportgymnastik'],
            'trampolin' => ['Trampolin'],
            'akrobatik' => ['Akrobatik & Cheerleading', 'Akrobatik', 'Cheerleading', 'Rhönrad', 'Rope Skipping', 'Seilspringen', 'Parkour'],
        ]],
        'fitness' => ['Fitness & Kraft', [
            'fitness' => ['Fitness', 'Fitnessgymnastik', 'Fitness-Gymnastik', 'Bodyforming', 'Bodyworkout', 'Bauch Beine Po', 'Zirkeltraining', 'Functional Training', 'Bootcamp', 'Crossfit', 'HIIT', 'Tabata', 'Ganzkörpertraining', 'Konditionstraining', 'Workout', 'Aerobic', 'Step-Aerobic'],
            'zumba' => ['Zumba', 'Dance Fitness'],
            'kraftsport' => ['Kraftsport', 'Krafttraining', 'Gewichtheben', 'Gerätetraining'],
        ]],
        'gesundheit' => ['Gesundheit & Entspannung', [
            'yoga' => ['Yoga'],
            'pilates' => ['Pilates'],
            'entspannung' => ['Entspannung', 'Qigong', 'Qi Gong', 'Tai Chi', 'Taiji', 'Autogenes Training', 'Progressive Muskelentspannung', 'Meditation', 'Faszientraining'],
            'ruecken' => ['Rückenfit', 'Wirbelsäulengymnastik', 'Rückenschule', 'Rückengymnastik', 'Rückentraining'],
            'rehasport' => ['Rehasport', 'Reha-Sport', 'Herzsport', 'Koronarsport', 'Lungensport', 'Sport in der Krebsnachsorge', 'Sport fürs Herz'],
            'seniorensport' => ['Seniorensport', 'Fit ab 50', 'Fit ab 60', '50plus', 'Sitzgymnastik', 'Hockergymnastik', 'Sturzprävention', 'Seniorengymnastik'],
        ]],
        'laufen' => ['Laufen & Leichtathletik', [
            'laufen' => ['Laufen', 'Lauftreff', 'Jogging', 'Laufgruppe', 'Lauftraining'],
            'walking' => ['Walking', 'Nordic Walking'],
            'gehtreff' => ['Gehtreff', 'Geh-Treff', 'Spaziertreff'],
            'wandern' => ['Wandern', 'Wandergruppe'],
            'leichtathletik' => ['Leichtathletik'],
            'triathlon' => ['Triathlon'],
            'sportabzeichen' => ['Sportabzeichen'],
        ]],
        'wasser' => ['Schwimmen & Wasser', [
            'schwimmen' => ['Schwimmen', 'Schwimmtraining', 'Schwimmgruppe', 'Frauenschwimmen'],
            'schwimmkurs' => ['Schwimmen lernen', 'Schwimmkurs', 'Anfängerschwimmen', 'Seepferdchen', 'Wassergewöhnung', 'Babyschwimmen'],
            'aquafitness' => ['Aquafitness', 'Wassergymnastik', 'Aquajogging', 'Aqua-Fitness'],
            'rettungsschwimmen' => ['Rettungsschwimmen'],
            'wassersport' => ['Wassersport', 'Kanu', 'Kajak', 'Rudern', 'Segeln', 'Tauchen', 'Wasserball', 'Stand Up Paddling'],
        ]],
        'kampfsport' => ['Kampfsport', [
            'judo' => ['Judo'],
            'karate' => ['Karate'],
            'taekwondo' => ['Taekwondo'],
            'boxen' => ['Boxen', 'Kickboxen', 'Thaiboxen'],
            'jujutsu' => ['Ju-Jutsu', 'Jiu-Jitsu', 'Jujutsu'],
            'aikido' => ['Aikido'],
            'ringen' => ['Ringen'],
            'fechten' => ['Fechten'],
            'kampfkunst' => ['Kampfkunst', 'Kung Fu', 'Wing Tsun', 'Iaido', 'Bujinkan', 'Capoeira', 'Kendo', 'Krav Maga'],
            'selbstverteidigung' => ['Selbstverteidigung', 'Selbstbehauptung'],
        ]],
        'tanz' => ['Tanzen', [
            'tanzen' => ['Tanzen', 'Tanzsport', 'Paartanz', 'Gesellschaftstanz', 'Tanzkreis', 'Tanztreff', 'Discofox', 'Seniorentanz'],
            'kindertanz' => ['Kindertanz & Ballett', 'Kindertanz', 'Kindertanzen', 'Ballett', 'Tänzerische Früherziehung'],
            'showtanz' => ['Show- & Gardetanz', 'Showtanz', 'Gardetanz', 'Tanzgarde', 'Hip-Hop', 'Hip Hop', 'Streetdance', 'Jazzdance', 'Jazz Dance', 'Modern Dance'],
            'linedance' => ['Line Dance', 'Linedance', 'Square Dance'],
        ]],
        'rad' => ['Rad & Rollen', [
            'radsport' => ['Radsport', 'Radfahren', 'Rennrad', 'Radtouristik', 'Radwandern', 'Radtour', 'Mountainbike', 'BMX', 'Kunstrad', 'Radball'],
            'einrad' => ['Einrad'],
            'rollsport' => ['Inline & Skaten', 'Inline', 'Inlineskaten', 'Skaten', 'Skateboard', 'Rollschuh', 'Rollsport'],
        ]],
        'reiten' => ['Reiten', [
            'reiten' => ['Reiten', 'Reitunterricht', 'Dressur', 'Springreiten'],
            'voltigieren' => ['Voltigieren'],
        ]],
        'zielsport' => ['Zielsport & Spiel', [
            'schiessen' => ['Sportschießen', 'Schießsport', 'Schießen', 'Luftgewehr'],
            'bogenschiessen' => ['Bogenschießen'],
            'darts' => ['Darts', 'Dart'],
            'boule' => ['Boule', 'Pétanque', 'Petanque', 'Boccia'],
            'billard' => ['Billard', 'Karambolage', 'Snooker'],
            'kegeln' => ['Kegeln & Bowling', 'Kegeln', 'Bowling'],
            'golf' => ['Golf', 'Minigolf', 'Discgolf'],
            'schach' => ['Schach'],
            'tischfussball' => ['Tischfußball', 'Kicker', 'Tischkicker'],
        ]],
        self::OTHER_GROUP => ['Weitere', [
            'klettern' => ['Klettern', 'Bouldern'],
            'breitensport' => ['Breitensport', 'Freizeitsport', 'Spiel und Sport', 'Sportspiele', 'Jedermannsport', 'Hobbygruppe'],
            'inklusionssport' => ['Inklusionssport', 'Behindertensport'],
            self::OTHER => ['Sonstiges'],
        ]],
    ];

    /** @var array<string, string>|null normalized name => sport slug */
    private static ?array $names = null;

    /** @return array<string, string> group slug => label, in display order */
    public static function groups(): array
    {
        return array_map(static fn (array $group): string => $group[0], self::GROUPS);
    }

    /** @return array<string, string> sport slug => label */
    public static function sports(): array
    {
        $sports = [];
        foreach (self::GROUPS as [, $members]) {
            foreach ($members as $slug => $names) {
                $sports[$slug] = $names[0];
            }
        }

        return $sports;
    }

    /** @return list<string> the sport slugs of one group; empty for an unknown group */
    public static function sportsIn(string $group): array
    {
        return array_keys(self::GROUPS[$group][1] ?? []);
    }

    public static function isSport(string $slug): bool
    {
        return isset(self::sports()[$slug]);
    }

    public static function label(string $sport): string
    {
        return self::sports()[$sport] ?? self::sports()[self::OTHER];
    }

    public static function groupOf(string $sport): string
    {
        foreach (self::GROUPS as $group => [, $members]) {
            if (isset($members[$sport])) {
                return $group;
            }
        }

        return self::OTHER_GROUP;
    }

    public static function groupLabel(string $group): string
    {
        return self::GROUPS[$group][0] ?? self::GROUPS[self::OTHER_GROUP][0];
    }

    /**
     * The sport a free-text name stands for: an exact name first, otherwise
     * the longest known name found in it as a whole word ("Fußball Bambini"
     * is football, "Nordic Walking Treff" is walking). Null when nothing fits.
     */
    public static function match(string $label): ?string
    {
        $needle = self::normalize($label);
        if ($needle === '') {
            return null;
        }

        $names = self::names();
        if (isset($names[$needle])) {
            return $names[$needle];
        }

        $best = null;
        $bestLength = 0;
        foreach ($names as $name => $slug) {
            if ($slug === self::OTHER || \strlen($name) <= $bestLength) {
                continue;
            }
            if (preg_match('/(?:^| )'.preg_quote($name, '/').'(?: |$)/', $needle) === 1) {
                $best = $slug;
                $bestLength = \strlen($name);
            }
        }

        return $best;
    }

    /** @return array<string, string> */
    private static function names(): array
    {
        if (self::$names !== null) {
            return self::$names;
        }

        $names = [];
        foreach (self::GROUPS as [, $members]) {
            foreach ($members as $slug => $labels) {
                foreach ($labels as $label) {
                    $names[self::normalize($label)] ??= $slug;
                }
            }
        }

        return self::$names = $names;
    }

    /** Lower case, umlauts spelled out, everything but letters and digits as one space. */
    private static function normalize(string $value): string
    {
        $value = mb_strtolower($value);
        $value = strtr($value, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e']);

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '');
    }
}
