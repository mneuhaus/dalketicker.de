<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\SportOffer;
use App\Repository\EventRepository;
use App\Repository\SportOfferRepository;
use App\Search\EventFilter;
use App\Service\RegionContext;
use App\Sport\SportCatalog;
use App\Sport\SportFilter;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The sport section: weekly training times and courses of clubs and other
 * providers, read as a timetable. One weekday at a time while the list is
 * long, the whole week once a filter has narrowed it down.
 */
final class SportController extends AbstractController
{
    /** Up to this many offers the whole week fits on one page. */
    private const WHOLE_WEEK_UP_TO = 120;

    public function __construct(
        private readonly SportOfferRepository $offers,
        private readonly EventRepository $events,
        private readonly RegionContext $regions,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/sport', name: 'sport_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $region = $this->regions->current();
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Berlin'));
        $filter = SportFilter::fromRequest($request);
        $week = $filter->withoutWeekday();

        $all = $this->offers->findListed($region, $week, $now);
        $byDay = array_fill_keys(array_keys(SportOffer::WEEKDAYS), []);
        foreach ($all as $offer) {
            $byDay[$offer->getWeekday()][] = $offer;
        }

        $wholeWeek = $request->query->get('tag') === 'woche' || ($filter->weekday === null && \count($all) <= self::WHOLE_WEEK_UP_TO);
        $day = $wholeWeek ? null : ($filter->weekday ?? $this->nextDayWithOffers($byDay, (int) $now->format('N')));

        $sportCounts = $this->offers->sportCounts($region, $week, $now);
        $groupCounts = [];
        foreach ($sportCounts as $sport => $count) {
            $groupCounts[SportCatalog::groupOf($sport)] = ($groupCounts[SportCatalog::groupOf($sport)] ?? 0) + $count;
        }

        return $this->render('sport/index.html.twig', [
            'view' => 'sport',
            'filter' => $filter,
            'days' => $day === null ? array_filter($byDay) : [$day => $byDay[$day]],
            'dayCounts' => array_map('count', $byDay),
            'activeDay' => $day,
            'today' => (int) $now->format('N'),
            'total' => \count($all),
            'totalListed' => $this->offers->countListed($region, $now),
            'groups' => SportCatalog::groups(),
            'groupCounts' => $groupCounts,
            'sports' => $filter->group !== null ? array_intersect_key(SportCatalog::sports(), array_flip(SportCatalog::sportsIn($filter->group))) : [],
            'sportCounts' => $sportCounts,
            'cities' => $this->offers->cities($region, $now),
            'providers' => $this->offers->providers($region, $now),
            'sportEvents' => $this->events->findUpcoming(new EventFilter(categorySlugs: ['sport']), 6, 0, $region),
        ]);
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
