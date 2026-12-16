<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\SportFilter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class SportFilterTest extends TestCase
{
    public function testReadsTheKnownValuesAndIgnoresTheRest(): void
    {
        $filter = SportFilter::fromRequest(new Request([
            'sportart' => 'tischtennis', 'ort' => ' Verl ', 'tag' => '3', 'zeit' => 'abends', 'alter' => 'jugend',
            'geschlecht' => 'weiblich', 'anbieter' => 'tv-muster', 'q' => 'Halle',
        ]));

        self::assertSame(['rueckschlag', 'tischtennis', 'Verl', 3, 'abends', 'jugend', 'weiblich', 'tv-muster', 'Halle'],
            [$filter->group, $filter->sport, $filter->city, $filter->weekday, $filter->daypart, $filter->audience, $filter->gender, $filter->provider, $filter->q]);

        $junk = SportFilter::fromRequest(new Request(['sportart' => 'quidditch', 'gruppe' => '../etc', 'tag' => '9', 'zeit' => 'nachts', 'alter' => ['x'], 'geschlecht' => 'gemischt', 'anbieter' => 'A B', 'q' => '  ']));
        self::assertTrue($junk->isEmpty());
    }

    public function testASportBringsItsGroupAndWinsOverAStaleOne(): void
    {
        $filter = SportFilter::fromRequest(new Request(['gruppe' => 'ball', 'sportart' => 'yoga']));

        self::assertSame('gesundheit', $filter->group);
        self::assertSame(['sportart' => 'yoga'], $filter->toQueryParams());
    }

    public function testAChipLinksToTheSameSelectionWithOneThingChanged(): void
    {
        $filter = SportFilter::fromRequest(new Request(['sportart' => 'tischtennis', 'ort' => 'Verl']));

        self::assertSame(['sportart' => 'tischtennis', 'ort' => 'Verl', 'tag' => 2], $filter->with('tag', 2));
        self::assertSame(['sportart' => 'tischtennis'], $filter->with('ort', null));
        self::assertSame(['ort' => 'Verl', 'gruppe' => 'rueckschlag'], $filter->with('sportart', null), 'dropping the sport falls back to its group');
        self::assertSame(['ort' => 'Verl', 'gruppe' => 'wasser'], $filter->with('gruppe', 'wasser'), 'another group drops the sport');
    }

    public function testHowTheListingIsLookedAtTravelsAlongButIsNoSelection(): void
    {
        $filter = SportFilter::fromRequest(new Request(['ansicht' => 'uebersicht', 'vorschau' => '1']));

        self::assertSame(SportFilter::VIEW_OVERVIEW, $filter->view);
        self::assertTrue($filter->preview);
        self::assertTrue($filter->isEmpty(), 'nothing is narrowed down');
        self::assertEquals(['ort' => 'Verl', 'ansicht' => 'uebersicht', 'vorschau' => '1'], $filter->with('ort', 'Verl'), 'every chip keeps the view');
        self::assertSame(['vorschau' => '1'], $filter->with('ansicht', null));
        self::assertSame(SportFilter::VIEW_OVERVIEW, $filter->withoutWeekday()->view);
        self::assertSame(SportFilter::VIEW_OVERVIEW, $filter->withoutCity()->view);

        self::assertSame(SportFilter::VIEW_MAP, SportFilter::fromRequest(new Request(['ansicht' => 'karte']))->view);
        $junk = SportFilter::fromRequest(new Request(['ansicht' => 'satellit', 'vorschau' => 'ja']));
        self::assertSame(SportFilter::VIEW_TIMETABLE, $junk->view);
        self::assertFalse($junk->preview);
        self::assertSame([], $junk->toQueryParams());
    }

    public function testTheWholeWeekIsTheSameSelectionWithoutTheDay(): void
    {
        $filter = SportFilter::fromRequest(new Request(['ort' => 'Verl', 'tag' => '2']));

        self::assertNull($filter->withoutWeekday()->weekday);
        self::assertSame('Verl', $filter->withoutWeekday()->city);
        self::assertNull($filter->withoutCity()->city);
        self::assertSame(2, $filter->withoutCity()->weekday);
    }

    public function testAGoalIsASelectionThatStaysWhenDayOrTownAreDropped(): void
    {
        $filter = SportFilter::fromRequest(new Request(['ziel' => 'abnehmen', 'ort' => 'Verl', 'tag' => '2']));

        self::assertSame('abnehmen', $filter->goal);
        self::assertFalse($filter->isEmpty());
        self::assertSame(['ziel' => 'abnehmen', 'ort' => 'Verl', 'tag' => 2], $filter->toQueryParams());
        self::assertSame('abnehmen', $filter->withoutWeekday()->goal);
        self::assertSame('abnehmen', $filter->withoutCity()->goal);
        self::assertSame(['ort' => 'Verl', 'tag' => 2], $filter->with('ziel', null));

        self::assertNull(SportFilter::fromRequest(new Request(['ziel' => 'reich-werden']))->goal);
    }
}
