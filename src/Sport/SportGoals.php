<?php

declare(strict_types=1);

namespace App\Sport;

/**
 * What an offer is good for: losing weight, a stronger back, winding down.
 * People look for sport that way as often as by its name, and clubs rarely say
 * it in so many words ("Bodyforming", "Step Aerobic", "Fit ab 60").
 *
 * A goal is the ticker's own reading and is worked out from what is on file,
 * never stored: an offer serves it because of its sport ("everything filed
 * under rehabilitation sport") or because of a word in its name, its sport as
 * the club calls it, or its note. Changing a list below changes the listing
 * with the next page view, with nothing to migrate or to read again.
 */
final class SportGoals
{
    /**
     * goal => label, the sports that serve it whatever the group is called
     * ("sports"), the words that say so ("words", lower case, matched anywhere
     * in the text), words that say so in most sports but not in the ones listed
     * with them ("wordsUnless": the "Senioren" of a football or table tennis
     * club are its adult teams), and the words that find a matching dated event
     * by its title ("events").
     *
     * @var array<string, array{label: string, sports: list<string>, words: list<string>, wordsUnless?: array<string, list<string>>, events: list<string>}>
     */
    private const GOALS = [
        // Not "everything filed under fitness", and not every water gymnastics
        // or walking group either: most of those are for seniors or patients.
        // What counts is the name a club gives a group that is meant for this.
        'abnehmen' => [
            'label' => 'Abnehmen & Figur',
            'sports' => ['zumba'],
            'words' => [
                'abnehm', 'fatburn', 'fettverbr', 'kalorie', 'figur', 'schlank', 'bodyform', 'bodystyl', 'bodyshap', 'bodyfit', 'body-fit', 'body fit',
                'bodypump', 'bodycombat', 'bodyattack', 'full-body', 'bauch', 'problemzone', 'hiit', 'intervall', 'tabata', 'workout', 'zirkel',
                'bootcamp', 'cardio', 'aerobic', 'am step', 'step-', 'cycling', 'spinning', 'jumping', 'dance fitness', 'dance-fitness',
                'aquafit', 'aqua-fit', 'aqua fit', 'aquajog', 'aqua-jog', 'aqua jog', 'aquapower', 'aqua-power', 'aqua zumba', 'aquazumba',
            ],
            'events' => [
                'abnehm', 'diät', 'schlank', 'fasten', 'kalorien', 'fatburn', 'stoffwechsel', 'übergewicht', 'wunschgewicht', 'ernährung',
                'bauch', 'workout', 'bodystyling', 'hiit', 'zumba', 'aerobic', 'fit-mix', 'intervall',
            ],
        ],
        'ausdauer' => [
            'label' => 'Ausdauer & Kondition',
            // Not every swimming lane of a children's group: endurance is what running, walking and cycling groups are for.
            'sports' => ['laufen', 'walking', 'radsport', 'triathlon'],
            'words' => ['ausdauer', 'kondition', 'cardio', 'herz-kreislauf', 'herzkreislauf', 'cycling', 'spinning', 'aerobic', 'hiit', 'zirkel'],
            'events' => ['lauftreff', 'volkslauf', 'ausdauer', 'nordic walking', 'halbmarathon', 'cardio'],
        ],
        'kraft' => [
            'label' => 'Kraft & Muskeln',
            'sports' => ['kraftsport'],
            'words' => [
                'kraft', 'muskel', 'gerätetraining', 'hantel', 'kettlebell', 'functional', 'crossfit', 'bodyweight', 'body weight',
                'bodyform', 'bodystyl', 'bauch', 'zirkel', 'bootcamp', 'tabata', 'workout',
            ],
            'events' => ['krafttraining', 'muskel', 'functional'],
        ],
        'ruecken' => [
            'label' => 'Rücken & Haltung',
            'sports' => ['ruecken', 'pilates'],
            'words' => ['rücken', 'ruecken', 'wirbelsäule', 'haltung', 'nacken', 'schulter', 'bandscheibe', 'faszien'],
            'events' => ['rücken', 'wirbelsäule', 'nacken', 'pilates', 'faszien'],
        ],
        'beweglichkeit' => [
            'label' => 'Beweglichkeit & Balance',
            'sports' => ['yoga', 'pilates', 'gymnastik'],
            'words' => ['beweglich', 'mobil', 'dehn', 'stretch', 'faszien', 'balance', 'gleichgewicht', 'koordination', 'sturz'],
            'events' => ['beweglich', 'stretch', 'faszien', 'gleichgewicht', 'sturzpräv', 'yoga'],
        ],
        'entspannung' => [
            'label' => 'Entspannung & Stressabbau',
            'sports' => ['yoga', 'entspannung'],
            'words' => ['entspann', 'stress', 'qigong', 'qi gong', 'tai chi', 'taiji', 'meditation', 'achtsam', 'autogen', 'atem'],
            'events' => ['entspann', 'yoga', 'qigong', 'qi gong', 'tai chi', 'meditation', 'achtsamkeit', 'autogenes', 'stressbew', 'klangschale'],
        ],
        'reha' => [
            'label' => 'Reha & nach Krankheit',
            'sports' => ['rehasport'],
            'words' => [
                'reha', 'herzsport', 'koronar', 'lungensport', 'krebs', 'diabet', 'rheuma', 'osteoporose', 'parkinson', 'schlaganfall',
                'funktionstraining', 'orthopäd',
            ],
            'events' => ['rehasport', 'herzsport', 'lungensport', 'osteoporose', 'rheuma'],
        ],
        'alter' => [
            'label' => 'Fit im Alter',
            'sports' => ['seniorensport', 'gehtreff'],
            'words' => [
                '50+', '50 plus', '50plus', '55+', '60+', '60 plus', '60plus', '65+', '70+', 'ü50', 'ü 50', 'ü55', 'ü60', 'ü 60', 'ü65', 'ü70',
                'ab 50', 'ab 60', 'ältere', 'hocker', 'sitzgym', 'rollator', 'sturz',
            ],
            'wordsUnless' => ['senior' => [
                'fussball', 'handball', 'basketball', 'volleyball', 'hockey', 'football', 'frisbee', 'tennis', 'tischtennis', 'badminton', 'squash',
                'leichtathletik', 'rettungsschwimmen', 'darts',
            ]],
            'events' => ['seniorensport', 'seniorengymnastik', 'sitzgymnastik', 'sturzpräv', 'rollator', 'fit im alter', 'für ältere', '50+', '60+'],
        ],
        'familie' => [
            'label' => 'Eltern & Kind',
            'sports' => [],
            'words' => [
                'eltern-kind', 'eltern kind', 'eltern und kind', 'eltern & kind', 'elki', 'mutter-kind', 'mutter und kind', 'vater-kind', 'vater und kind',
                'krabbel', 'baby', 'rückbildung', 'schwanger', 'familiensport', 'familienturnen',
            ],
            'events' => ['eltern-kind', 'babyschwimmen', 'krabbel', 'rückbildung', 'schwanger', 'geburtsvorbereitung', 'pekip'],
        ],
    ];

    /** @return array<string, string> goal => label, in display order */
    public static function labels(): array
    {
        return array_map(static fn (array $goal): string => $goal['label'], self::GOALS);
    }

    public static function isGoal(string $goal): bool
    {
        return isset(self::GOALS[$goal]);
    }

    /**
     * Whether an offer of this sport with these words (its name, the club's
     * word for the sport, its note) serves the goal.
     */
    public static function serves(string $goal, string $sport, string $text): bool
    {
        $definition = self::GOALS[$goal] ?? null;
        if ($definition === null) {
            return false;
        }
        if (\in_array($sport, $definition['sports'], true)) {
            return true;
        }

        $text = mb_strtolower($text);
        foreach ($definition['words'] as $word) {
            if (str_contains($text, $word)) {
                return true;
            }
        }
        foreach ($definition['wordsUnless'] ?? [] as $word => $otherMeaningIn) {
            if (str_contains($text, $word) && !\in_array($sport, $otherMeaningIn, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the words that find a dated event for the goal by its title */
    public static function eventWords(string $goal): array
    {
        return self::GOALS[$goal]['events'] ?? [];
    }
}
