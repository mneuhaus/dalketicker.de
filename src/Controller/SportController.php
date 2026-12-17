<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\SportOffer;
use App\Repository\EventRepository;
use App\Entity\SportProvider;
use App\Repository\SportOfferRepository;
use App\Repository\SportProviderRepository;
use App\Search\EventFilter;
use App\Service\RegionContext;
use App\Sport\SportCatalog;
use App\Sport\SportFilter;
use App\Sport\SportGoals;
use App\Sport\SportMap;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The sport section: weekly training times and courses of clubs and other
 * providers. Three ways to read it: as a timetable (one weekday at a time
 * while the list is long, the whole week once a filter has narrowed it down),
 * as an overview of who offers which sport, and as a map of the towns with
 * what each of them has.
 */
final class SportController extends AbstractController
{
    /** Up to this many offers the whole week fits on one page. */
    private const WHOLE_WEEK_UP_TO = 120;
    /** So many of a town's sports the map's list names; the rest is a number. */
    private const MAP_SPORTS_PER_TOWN = 5;

    public function __construct(
        private readonly SportOfferRepository $offers,
        private readonly SportProviderRepository $sportProviders,
        private readonly EventRepository $events,
        private readonly RegionContext $regions,
        private readonly SportMap $maps,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/sport', name: 'sport_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $region = $this->regions->current();
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Berlin'));
        $filter = SportFilter::fromRequest($request);
        // The preview of what still waits for a yes is for admins only;
        // anyone else adding the parameter sees the public listing.
        $preview = $filter->preview && $this->isGranted('ROLE_ADMIN');
        $week = $filter->withoutWeekday();

        $all = $this->offers->findListed($region, $week, $now, $preview);
        $byDay = array_fill_keys(array_keys(SportOffer::WEEKDAYS), []);
        foreach ($all as $offer) {
            $byDay[$offer->getWeekday()][] = $offer;
        }

        $wholeWeek = $request->query->get('tag') === 'woche' || ($filter->weekday === null && \count($all) <= self::WHOLE_WEEK_UP_TO);
        $day = $wholeWeek ? null : ($filter->weekday ?? $this->nextDayWithOffers($byDay, (int) $now->format('N')));

        $sportCounts = $this->offers->sportCounts($region, $week, $now, $preview);
        $groupCounts = [];
        foreach ($sportCounts as $sport => $count) {
            $groupCounts[SportCatalog::groupOf($sport)] = ($groupCounts[SportCatalog::groupOf($sport)] ?? 0) + $count;
        }
        $providers = $this->offers->providers($region, $now, $preview);

        // A ticker without a map of its towns has no map view, and one with
        // nothing to show yet has no views at all: both fall back to the
        // timetable, which then says the section is being set up.
        $shapes = $this->maps->forRegion($region);
        $mode = $providers === [] || ($filter->view === SportFilter::VIEW_MAP && $shapes === null) ? SportFilter::VIEW_TIMETABLE : $filter->view;

        return $this->render('sport/index.html.twig', [
            'view' => 'sport',
            'filter' => $filter,
            'preview' => $preview,
            'mode' => $mode,
            'hasMap' => $shapes !== null,
            'overview' => $mode === SportFilter::VIEW_OVERVIEW ? $this->overview($all, $this->sportProviders->findWithListedSports($region, $preview), $filter) : [],
            'map' => $mode === SportFilter::VIEW_MAP && $shapes !== null ? $this->map($shapes, $this->offers->townCounts($region, $week, $now, $preview)) : null,
            'days' => $day === null ? array_filter($byDay) : [$day => $byDay[$day]],
            'dayCounts' => array_map('count', $byDay),
            'activeDay' => $day,
            'today' => (int) $now->format('N'),
            'total' => \count($all),
            'totalListed' => array_sum(array_column($providers, 'n')),
            'groups' => SportCatalog::groups(),
            'groupCounts' => $groupCounts,
            'sports' => $filter->group !== null ? array_intersect_key(SportCatalog::sports(), array_flip(SportCatalog::sportsIn($filter->group))) : [],
            'sportCounts' => $sportCounts,
            'cities' => $this->offers->cities($region, $now, $preview),
            'providers' => $providers,
            'goals' => array_intersect_key(SportGoals::labels(), array_flip($this->offers->goals($region, $now, $preview))),
            // Next to the weekly times: dated sport events, or with a goal
            // chosen the courses and talks that serve it, whatever their category.
            'sportEvents' => $this->events->findUpcoming(
                $filter->goal !== null ? new EventFilter(titleWords: SportGoals::eventWords($filter->goal)) : new EventFilter(categorySlugs: ['sport']),
                6,
                0,
                $region,
            ),
        ]);
    }

    /**
     * Who offers which sport where, without the times: sport group, then
     * sport, then one line per provider with its towns and training days.
     *
     * A provider that names a sport without publishing times for it comes
     * last in the sport's row, as "Zeiten auf Anfrage".
     *
     * @param list<SportOffer>    $offers
     * @param list<SportProvider> $naming providers that name sports of theirs, with or without times
     *
     * @return array<string, array<string, array{sport: string, count: int, providers: array<string, array{name: string, slug: string, cities: list<string>, days: list<int>, count: int}>, onRequest: list<array{name: string, city: string, website: ?string}>}>>
     *                                                                                                                                                                                                                                                       group => sport name => entry
     */
    private function overview(array $offers, array $naming, SportFilter $filter): array
    {
        $found = [];
        foreach ($offers as $offer) {
            $group = $offer->getGroup();
            $name = $offer->getSportName();
            $slug = $offer->getProvider()->getSlug();

            $entry = $found[$group][$name] ?? ['sport' => $offer->getSport(), 'count' => 0, 'providers' => [], 'onRequest' => []];
            $provider = $entry['providers'][$slug] ?? ['name' => $offer->getProvider()->getName(), 'slug' => $slug, 'cities' => [], 'days' => [], 'count' => 0];
            ++$entry['count'];
            ++$provider['count'];
            if (!\in_array($offer->getCity(), $provider['cities'], true)) {
                $provider['cities'][] = $offer->getCity();
            }
            if (!\in_array($offer->getWeekday(), $provider['days'], true)) {
                $provider['days'][] = $offer->getWeekday();
                sort($provider['days']);
            }
            $entry['providers'][$slug] = $provider;
            $found[$group][$name] = $entry;
        }

        // A sport without times fits no day, hour or age: it shows only as
        // long as the selection asks for none of them.
        if ($filter->weekday === null && $filter->daypart === null && $filter->audience === null && $filter->gender === null && $filter->q === null && $filter->goal === null) {
            foreach ($naming as $provider) {
                if (($filter->city !== null && $provider->getCity() !== $filter->city) || ($filter->provider !== null && $provider->getSlug() !== $filter->provider)) {
                    continue;
                }
                foreach ($provider->getListedSports() as $sport) {
                    $group = SportCatalog::groupOf($sport);
                    if (($filter->sport !== null && $sport !== $filter->sport) || ($filter->group !== null && $group !== $filter->group)) {
                        continue;
                    }
                    $name = SportCatalog::label($sport);
                    $entry = $found[$group][$name] ?? ['sport' => $sport, 'count' => 0, 'providers' => [], 'onRequest' => []];
                    // With times of its own for the sport, the provider is in the row already.
                    if (!isset($entry['providers'][$provider->getSlug()])) {
                        $entry['onRequest'][] = ['name' => $provider->getName(), 'city' => $provider->getCity(), 'website' => $provider->getWebsite()];
                        $found[$group][$name] = $entry;
                    }
                }
            }
        }

        // Groups in the catalogue's order, the sports of each by name.
        $overview = [];
        foreach (array_keys(SportCatalog::groups()) as $group) {
            if (isset($found[$group])) {
                $sports = $found[$group];
                ksort($sports, \SORT_NATURAL | \SORT_FLAG_CASE);
                $overview[$group] = $sports;
            }
        }

        return $overview;
    }

    /**
     * The towns as shapes with what the selection has in each: the number of
     * weekly times, a shade from it, and the sports there are most of.
     *
     * @param array{width: int, height: int, source: string, towns: list<array{name: string, path: string, x: float, y: float}>} $shapes
     * @param array<string, array<string, int>>                                                                              $counts town => sport => count
     *
     * @return array{width: int, height: int, source: string, towns: list<array<string, mixed>>, ranking: list<array<string, mixed>>}
     */
    private function map(array $shapes, array $counts): array
    {
        $most = max([1, ...array_map('array_sum', $counts)]);

        $towns = [];
        foreach ($shapes['towns'] as $shape) {
            $sports = $counts[$shape['name']] ?? [];
            arsort($sports);
            $total = array_sum($sports);
            $named = [];
            foreach (\array_slice($sports, 0, self::MAP_SPORTS_PER_TOWN, true) as $sport => $count) {
                $named[] = ['slug' => $sport, 'label' => SportCatalog::label($sport), 'icon' => SportCatalog::icon($sport), 'count' => $count];
            }
            $towns[] = $shape + [
                'label' => self::mapLabel($shape['name']),
                'total' => $total,
                // Four shades of the brand colour by share of the busiest town; white for none.
                'shade' => $total === 0 ? 0 : (int) ceil(4 * $total / $most),
                'sports' => $named,
                'more' => max(0, \count($sports) - self::MAP_SPORTS_PER_TOWN),
            ];
        }

        $ranking = $towns;
        usort($ranking, static fn (array $a, array $b): int => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

        return ['width' => $shapes['width'], 'height' => $shapes['height'], 'source' => $shapes['source'], 'towns' => $towns, 'ranking' => $ranking];
    }

    /**
     * A town's name as it fits into its shape: without the "(Westf.)", and a
     * double name on two lines.
     *
     * @return list<string>
     */
    private static function mapLabel(string $name): array
    {
        $name = trim((string) preg_replace('/\s*\(.*\)$/u', '', $name));
        $cut = mb_strrpos($name, '-');

        return $cut !== false && mb_strlen($name) > 12
            ? [mb_substr($name, 0, $cut + 1), mb_substr($name, $cut + 1)]
            : [$name];
    }

    /**
     * Today if anything is on, otherwise the next weekday that has offers.
     *
     * @param array<int, list<SportOffer>> $byDay
     */
    private function nextDayWithOffers(array $byDay, int $today): int
    {
        for ($i = 0; $i < 7; ++$i) {
            $day = ($today - 1 + $i) % 7 + 1;
            if ($byDay[$day] !== []) {
                return $day;
            }
        }

        return $today;
    }
}
