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
        /** The list by sport and provider instead of the weekly timetable. */
        public readonly bool $overview = false,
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
            overview: $value('ansicht') === 'uebersicht',
            preview: $value('vorschau') === '1',
        );
    }

    /** The same filter for the whole week: what the day tabs count. */
    public function withoutWeekday(): self
    {
        return new self($this->group, $this->sport, $this->city, null, $this->daypart, $this->audience, $this->gender, $this->provider, $this->q, $this->overview, $this->preview);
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
            'gruppe' => $this->sport === null ? $this->group : null,
            'sportart' => $this->sport,
            'ort' => $this->city,
            'tag' => $this->weekday,
            'zeit' => $this->daypart,
            'alter' => $this->audience,
            'geschlecht' => $this->gender,
            'anbieter' => $this->provider,
            'q' => $this->q,
            'ansicht' => $this->overview ? 'uebersicht' : null,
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
