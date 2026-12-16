<?php

declare(strict_types=1);

namespace App\Sport;

use App\Entity\SportOffer;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a visitor narrowed the sport listing down to. Built from the query
 * string; anything that is not a known value is ignored, never an error.
 */
final class SportFilter
{
    /** key => [label, first minute, minute after the last] */
    public const DAYPARTS = [
        'morgens' => ['Vormittags', 0, 720],
        'nachmittags' => ['Nachmittags', 720, 1020],
        'abends' => ['Abends', 1020, 1440],
    ];

    public const AUDIENCES = ['kinder' => 'Kinder', 'jugend' => 'Jugendliche', 'erwachsene' => 'Erwachsene', 'senioren' => 'Ältere'];

    /** The weekly timetable: the view without a parameter. */
    public const VIEW_TIMETABLE = 'woche';
    public const VIEW_OVERVIEW = 'uebersicht';
    public const VIEW_MAP = 'karte';

    /** The other views by their ?ansicht= value: who offers what, and where on the map. */
    public const VIEWS = [self::VIEW_OVERVIEW => 'Übersicht', self::VIEW_MAP => 'Karte'];

    /** Groups meant for one gender only; "gemischt" needs no filter. */
    public const GENDERS = ['weiblich' => 'Mädchen & Frauen', 'maennlich' => 'Jungen & Männer'];

    public function __construct(
        public readonly ?string $group = null,
        public readonly ?string $sport = null,
        public readonly ?string $city = null,
        public readonly ?int $weekday = null,
        public readonly ?string $daypart = null,
        public readonly ?string $audience = null,
        public readonly ?string $gender = null,
        public readonly ?string $provider = null,
        public readonly ?string $q = null,
        /** What the sport should be good for: a key of {@see SportGoals}. */
        public readonly ?string $goal = null,
        /** How the selection is shown: {@see self::VIEW_TIMETABLE} or a key of {@see self::VIEWS}. */
        public readonly string $view = self::VIEW_TIMETABLE,
        /** An admin looking at offers that still wait for a yes. */
        public readonly bool $preview = false,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        // Not ->get(): that answers a hand-made ?alter[]=x with a 400.
        $query = $request->query->all();
        $value = static fn (string $key): string => \is_scalar($query[$key] ?? null) ? (string) $query[$key] : '';

        $sport = self::word($value('sportart'));
        $sport = $sport !== null && SportCatalog::isSport($sport) ? $sport : null;
        $group = self::word($value('gruppe'));
        $weekday = (int) $value('tag');

        return new self(
            // A sport brings its group and wins over a group that does not fit it.
            group: $sport !== null ? SportCatalog::groupOf($sport) : (isset(SportCatalog::groups()[$group ?? '']) ? $group : null),
            sport: $sport,
            city: self::text($value('ort'), 120),
            weekday: isset(SportOffer::WEEKDAYS[$weekday]) ? $weekday : null,
            daypart: isset(self::DAYPARTS[$value('zeit')]) ? $value('zeit') : null,
            audience: isset(self::AUDIENCES[$value('alter')]) ? $value('alter') : null,
            gender: isset(self::GENDERS[$value('geschlecht')]) ? $value('geschlecht') : null,
            provider: self::word($value('anbieter')),
            q: self::text($value('q'), 80),
            goal: SportGoals::isGoal($value('ziel')) ? $value('ziel') : null,
            view: isset(self::VIEWS[$value('ansicht')]) ? $value('ansicht') : self::VIEW_TIMETABLE,
            preview: $value('vorschau') === '1',
        );
    }

    /** The same filter for every town: what the map counts. */
    public function withoutCity(): self
    {
        return new self($this->group, $this->sport, null, $this->weekday, $this->daypart, $this->audience, $this->gender, $this->provider, $this->q, $this->goal, $this->view, $this->preview);
    }

    /** The same filter for the whole week: what the day tabs count. */
    public function withoutWeekday(): self
    {
        return new self($this->group, $this->sport, $this->city, null, $this->daypart, $this->audience, $this->gender, $this->provider, $this->q, $this->goal, $this->view, $this->preview);
    }

    /** Whether nothing narrows the listing down; how it is looked at does not count. */
    public function isEmpty(): bool
    {
        return array_diff_key($this->toQueryParams(), ['ansicht' => 1, 'vorschau' => 1]) === [];
    }

    /** @return array<string, string|int> */
    public function toQueryParams(): array
    {
        return array_filter([
            'ziel' => $this->goal,
            'gruppe' => $this->sport === null ? $this->group : null,
            'sportart' => $this->sport,
            'ort' => $this->city,
            'tag' => $this->weekday,
            'zeit' => $this->daypart,
            'alter' => $this->audience,
            'geschlecht' => $this->gender,
            'anbieter' => $this->provider,
            'q' => $this->q,
            'ansicht' => $this->view !== self::VIEW_TIMETABLE ? $this->view : null,
            'vorschau' => $this->preview ? '1' : null,
        ], static fn ($value): bool => $value !== null);
    }

    /**
     * The same filter with one setting changed or (null) dropped, as query
     * parameters: what a chip links to.
     *
     * @return array<string, string|int>
     */
    public function with(string $key, string|int|null $value): array
    {
        $params = $this->toQueryParams();
        if ($key === 'gruppe') {
            unset($params['sportart']);
        }
        if ($key === 'sportart') {
            unset($params['gruppe']);
        }
        if ($value === null || $value === '') {
            unset($params[$key]);
            if ($key === 'sportart' && $this->group !== null) {
                $params['gruppe'] = $this->group;
            }
        } else {
            $params[$key] = $value;
        }

        return $params;
    }

    private static function word(string $value): ?string
    {
        return preg_match('/^[a-z0-9-]{1,80}$/', $value) === 1 ? $value : null;
    }

    private static function text(string $value, int $max): ?string
    {
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
