<?php

declare(strict_types=1);

namespace App\Tests\Sport;

use App\Sport\SportCatalog;
use App\Sport\SportGoals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SportGoalsTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: bool}> */
    public static function offers(): iterable
    {
        yield 'a sport serves its goal whatever the group is called' => ['reha', 'rehasport', 'Gruppe 4', true];
        yield 'a word in the name does, in any sport' => ['abnehmen', 'gymnastik', 'Bodyforming für Frauen', true];
        yield 'upper case and umlauts' => ['ruecken', 'gymnastik', 'RÜCKENFIT', true];
        yield 'the club\'s word for the sport or the note counts too' => ['entspannung', 'sonstiges', 'Dienstagsgruppe Qigong im Sitzen', true];
        yield 'one offer can serve several goals' => ['kraft', 'fitness', 'Bauch Beine Po', true];
        yield 'nothing points to the goal' => ['abnehmen', 'schach', 'Schach Jugend', false];
        yield 'the senior team of a football club is not sport for the elderly' => ['alter', 'fussball', 'Senioren 1. Mannschaft', false];
        yield 'but senior gymnastics is' => ['alter', 'gymnastik', 'Gymnastik Senioren', true];
        yield 'and an age in the name counts in every sport' => ['alter', 'fussball', 'Walking Football Ü60', true];
        yield 'an unknown goal is served by nothing' => ['gibt-es-nicht', 'fitness', 'Fitness', false];
    }

    #[DataProvider('offers')]
    public function testAnOfferServesAGoalByItsSportOrByAWordInItsText(string $goal, string $sport, string $text, bool $serves): void
    {
        self::assertSame($serves, SportGoals::serves($goal, $sport, $text));
    }

    public function testEveryGoalRefersToKnownSportsAndFindsEventsByLowerCaseWords(): void
    {
        foreach (array_keys(SportGoals::labels()) as $goal) {
            $definition = (new \ReflectionClassConstant(SportGoals::class, 'GOALS'))->getValue()[$goal];
            foreach ([...$definition['sports'], ...array_merge(...array_values($definition['wordsUnless'] ?? []))] as $sport) {
                self::assertTrue(SportCatalog::isSport($sport), sprintf('%s names the unknown sport "%s".', $goal, $sport));
            }
            foreach ([...$definition['words'], ...array_keys($definition['wordsUnless'] ?? []), ...SportGoals::eventWords($goal)] as $word) {
                self::assertSame(mb_strtolower($word), $word, sprintf('%s: "%s" would never match, the text is compared in lower case.', $goal, $word));
            }
            self::assertNotSame([], SportGoals::eventWords($goal));
        }
    }
}
