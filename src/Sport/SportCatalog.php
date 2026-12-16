<?php

declare(strict_types=1);

namespace App\Sport;

/**
 * The sports the sport section knows, sorted into groups. Clubs name the same
 * thing in dozens of ways ("Wirbelsäulengymnastik", "Rückenfit", "Rücken"), so
 * every offer is filed under one sport from this list; whatever fits nowhere
 * goes to {@see self::OTHER} and keeps its own wording as a label. The list
 * lives in code on purpose: it is small, changes with a release and needs no
 * seeding. Every group and every sport has an icon in assets/sport-icons.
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
            'fussball' => ['Fußball', 'Walking Football', 'Geh-Fußball', 'Futsal', 'Minikicker', 'Bambini', 'Fußballtennis'],
            'handball' => ['Handball'],
            'basketball' => ['Basketball', 'Rollstuhlbasketball'],
            'volleyball' => ['Volleyball', 'Beachvolleyball', 'Mixed-Volleyball'],
            'hockey' => ['Hockey', 'Floorball', 'Unihockey', 'Einradhockey', 'Skaterhockey'],
            'football' => ['American Football', 'Flag Football', 'Rugby', 'Baseball', 'Cricket'],
            'frisbee' => ['Ultimate Frisbee', 'Frisbee', 'Ultimate'],
            'ballspiele' => ['Ballspiele', 'Ballschule', 'Ballspielgruppe', 'Völkerball', 'Faustball', 'Prellball', 'Kin-Ball', 'Kinball'],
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
            'fitness' => ['Fitness', 'Fitnessgymnastik', 'Fitness-Gymnastik', 'Bodyforming', 'Bodyworkout', 'Bauch Beine Po', 'Zirkeltraining', 'Functional Training', 'Bootcamp', 'Crossfit', 'HIIT', 'Tabata', 'Ganzkörpertraining', 'Konditionstraining', 'Workout', 'Aerobic', 'Step-Aerobic', 'Fatburner', 'Bodystyling', 'Problemzonengymnastik', 'Indoor Cycling', 'Spinning', 'Jumping Fitness', 'Drums Alive'],
            'zumba' => ['Zumba', 'Dance Fitness'],
            'kraftsport' => ['Kraftsport', 'Krafttraining', 'Gewichtheben', 'Gerätetraining'],
        ]],
        'gesundheit' => ['Gesundheit & Entspannung', [
            'yoga' => ['Yoga'],
            'pilates' => ['Pilates'],
            'entspannung' => ['Entspannung', 'Qigong', 'Qi Gong', 'Tai Chi', 'Taiji', 'Autogenes Training', 'Progressive Muskelentspannung', 'Meditation', 'Faszientraining'],
            'ruecken' => ['Rückenfit', 'Wirbelsäulengymnastik', 'Rückenschule', 'Rückengymnastik', 'Rückentraining'],
            'rehasport' => ['Rehasport', 'Reha-Sport', 'Herzsport', 'Koronarsport', 'Lungensport', 'Sport in der Krebsnachsorge', 'Sport fürs Herz', 'Funktionstraining', 'Diabetessport'],
            'seniorensport' => ['Seniorensport', 'Fit ab 50', 'Fit ab 60', '50plus', 'Sitzgymnastik', 'Hockergymnastik', 'Sturzprävention', 'Seniorengymnastik', 'Rollatorsport'],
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
            'boxen' => ['Boxen', 'Kickboxen', 'Thaiboxen', 'Fitnessboxen'],
            'jujutsu' => ['Ju-Jutsu', 'Jiu-Jitsu', 'Jujutsu'],
            'aikido' => ['Aikido'],
            'ringen' => ['Ringen'],
            'fechten' => ['Fechten'],
            'kampfkunst' => ['Kampfkunst', 'Kung Fu', 'Wing Tsun', 'Ving Tsun', 'Wing Chun', 'Hapkido', 'Hap Ki Do', 'Kempo', 'Shaolin Kempo', 'Arnis', 'Modern Arnis', 'Budo', 'Iaido', 'Bujinkan', 'Capoeira', 'Kendo', 'Krav Maga'],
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
            'schiessen' => ['Sportschießen', 'Schießsport', 'Schießen', 'Luftgewehr', 'Luftpistole', 'Kleinkaliber', 'Sportschützen', 'Sommerbiathlon'],
            'bogenschiessen' => ['Bogenschießen', 'Bogensport', 'Feldbogen', '3D-Bogen'],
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

    /** The icon that stands for all sports together. */
    public const ALL_ICON = 'stadium';

    /**
     * group slug => icon: a file name (without .svg) in assets/sport-icons, the
     * flat Fluent Emoji set (MIT, see the LICENSE there).
     *
     * @var array<string, string>
     */
    private const GROUP_ICONS = [
        'ball' => 'soccer-ball', 'rueckschlag' => 'tennis', 'turnen' => 'person-cartwheeling',
        'fitness' => 'person-lifting-weights', 'gesundheit' => 'person-in-lotus-position', 'laufen' => 'person-running',
        'wasser' => 'person-swimming', 'kampfsport' => 'martial-arts-uniform', 'tanz' => 'woman-dancing',
        'rad' => 'person-biking', 'reiten' => 'horse-racing', 'zielsport' => 'bullseye',
        'weitere' => 'sports-medal',
    ];

    /**
     * sport slug => icon. Where no emoji shows the sport itself, one that
     * brings it to mind does (a kangaroo for trampoline, a duck for learning
     * to swim), and closely related sports share one.
     *
     * @var array<string, string>
     */
    private const ICONS = [
        'fussball' => 'soccer-ball', 'handball' => 'person-playing-handball', 'basketball' => 'basketball',
        'volleyball' => 'volleyball', 'hockey' => 'field-hockey', 'football' => 'american-football',
        'frisbee' => 'flying-disc', 'ballspiele' => 'person-bouncing-ball', 'tennis' => 'tennis',
        'tischtennis' => 'ping-pong', 'badminton' => 'badminton', 'squash' => 'softball',
        'pickleball' => 'lacrosse', 'kinderturnen' => 'teddy-bear', 'turnen' => 'person-cartwheeling',
        'gymnastik' => 'person-gesturing-ok', 'trampolin' => 'kangaroo', 'akrobatik' => 'person-juggling',
        'fitness' => 'flexed-biceps', 'zumba' => 'musical-notes', 'kraftsport' => 'person-lifting-weights',
        'yoga' => 'person-in-lotus-position', 'pilates' => 'person-kneeling', 'entspannung' => 'lotus',
        'ruecken' => 'bone', 'rehasport' => 'red-heart', 'seniorensport' => 'older-person',
        'laufen' => 'person-running', 'walking' => 'person-walking', 'gehtreff' => 'footprints',
        'wandern' => 'hiking-boot', 'leichtathletik' => 'running-shoe', 'triathlon' => 'stopwatch',
        'sportabzeichen' => 'sports-medal', 'schwimmen' => 'person-swimming', 'schwimmkurs' => 'duck',
        'aquafitness' => 'water-wave', 'rettungsschwimmen' => 'ring-buoy', 'wassersport' => 'canoe',
        'judo' => 'martial-arts-uniform', 'karate' => 'oncoming-fist', 'taekwondo' => 'leg',
        'boxen' => 'boxing-glove', 'jujutsu' => 'martial-arts-uniform', 'aikido' => 'yin-yang',
        'ringen' => 'person-wrestling', 'fechten' => 'person-fencing', 'kampfkunst' => 'dragon',
        'selbstverteidigung' => 'shield', 'tanzen' => 'woman-dancing', 'kindertanz' => 'ballet-shoes',
        'showtanz' => 'man-dancing', 'linedance' => 'cowboy-hat-face', 'radsport' => 'person-biking',
        'einrad' => 'bicycle', 'rollsport' => 'roller-skate', 'reiten' => 'horse-racing',
        'voltigieren' => 'horse', 'schiessen' => 'bullseye', 'bogenschiessen' => 'bow-and-arrow',
        'darts' => 'bullseye', 'boule' => 'curling-stone', 'billard' => 'pool-8-ball',
        'kegeln' => 'bowling', 'golf' => 'flag-in-hole', 'schach' => 'chess-pawn',
        'tischfussball' => 'goal-net', 'klettern' => 'person-climbing', 'breitensport' => 'people-hugging',
        'inklusionssport' => 'person-in-manual-wheelchair', 'sonstiges' => 'trophy',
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

    /** @return list<string> what else a sport goes by, besides its label */
    public static function otherNames(string $sport): array
    {
        foreach (self::GROUPS as [, $members]) {
            if (isset($members[$sport])) {
                return \array_slice($members[$sport], 1);
            }
        }

        return [];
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

    public static function icon(string $sport): string
    {
        return self::ICONS[$sport] ?? self::ICONS[self::OTHER];
    }

    public static function groupIcon(string $group): string
    {
        return self::GROUP_ICONS[$group] ?? self::GROUP_ICONS[self::OTHER_GROUP];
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
